<?php

declare(strict_types=1);

namespace Station0\Plugin\Analytics;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Station0\Service\ContentRepository;
use Station0\Service\Languages;
use Station0\Service\Page;
use Station0\Support\BotCheck;
use Station0\Support\ClientIp;
use Station0\Support\SqliteOnHold;

/**
 * Counts page views from the request the browser sends anyway — no
 * cookie, no script, nothing stored on the device (server mode). Also the
 * beacon endpoint (beacon / both modes).
 *
 * A request counts when it is a GET of a live public page answered with
 * HTML 200 / 304, and it is not: a bot, a prefetch, GPC / DNT (respectGpc),
 * a signed-in editor (countStaff), an excluded path, the admin, /media,
 * /thumb, a site action, the sign-in path or a plugin's reserved path.
 * The write happens after the response (Support\AfterResponse), and a failing write is logged, never shown.
 */
final class Collector implements MiddlewareInterface
{
    public const BEACON_PATH = '/_s0/a';

    /** Random id of the page view rendered in this request (the beacon refers to it). */
    private ?string $pv = null;

    /** @var list<array> hits to write after the response */
    private array $queue = [];
    private bool $deferred = false;

    /**
     * @param array{collect: string, countStaff: bool, respectGpc: bool, exclude: list<string>, countryHeader: string, ipHeader: string} $options
     * @param \Closure(string): bool $skipPath  paths never counted (admin, media, actions, reserved …)
     * @param \Closure(): bool       $isStaff   a signed-in admin / editor
     * @param \Closure(callable): void $defer  runs a job after the response (Support\AfterResponse::defer())
     * @param ?\Closure(): mixed      $onIpHeader called per counted hit while the deprecated `ipHeader` is set
     */
    public function __construct(
        private readonly \Closure $store,
        private readonly ContentRepository $pages,
        private readonly ?Languages $languages,
        private readonly array $options,
        private readonly \Closure $skipPath,
        private readonly \Closure $isStaff,
        private readonly \Closure $defer,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?\Closure $geo = null,
        private readonly ?\Closure $onIpHeader = null,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);
        if ($this->options['collect'] !== 'beacon') {
            try {
                $hit = $this->pageView($request, $response);
                if ($hit !== null) {
                    $this->enqueue($hit);
                }
            } catch (\Throwable $e) {
                $this->logger?->warning('analytics: hit skipped: ' . $e->getMessage());
            }
        }
        return $response;
    }

    /** The id the beacon script of this page view carries (created on first use, in head()). */
    public function pv(): string
    {
        return $this->pv ??= bin2hex(random_bytes(8));
    }

    /**
     * The hit a server-counted request makes, or null when it does not
     * count. Public for tests.
     */
    public function pageView(ServerRequestInterface $request, ResponseInterface $response): ?array
    {
        if ($request->getMethod() !== 'GET' || !in_array($response->getStatusCode(), [200, 304], true)) {
            return null;
        }
        $type = $response->getHeaderLine('Content-Type');
        if ($type !== '' && stripos($type, 'text/html') === false) {
            return null;
        }
        $path = '/' . trim(rawurldecode($request->getUri()->getPath()), '/');
        if (($this->skipPath)($path)) {
            return null;   // admin, media, actions … (cheap, before any page lookup)
        }
        $page = $this->page($path);
        // Not live = 404 / 410, or an editor's preview: never counted.
        if ($page === null || !$page->isLive()) {
            return null;
        }
        if (!$this->counts($request, $page->urlPath)) {
            return null;
        }
        return $this->hit($request, $page, (string) ($request->getHeaderLine('Referer')), [
            'pv'    => $this->pv ?? '',
            'via'   => 's',
            'human' => 0,
        ]);
    }

    /**
     * GET /_s0/a — the beacon. `t=p` (page view: count it in beacon mode,
     * confirm the server hit in both), `t=e` (engagement ms). Always 204.
     */
    public function beacon(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $response = $response->withStatus(204)->withHeader('Cache-Control', 'no-store');
        try {
            $this->handleBeacon($request);
        } catch (\Throwable $e) {
            $this->logger?->warning('analytics: beacon skipped: ' . $e->getMessage());
        }
        return $response;
    }

    private function handleBeacon(ServerRequestInterface $request): void
    {
        if ($this->options['collect'] === 'server' || !self::sameOrigin($request)) {
            return;
        }
        $q  = $request->getQueryParams();
        $pv = is_string($q['v'] ?? null) && preg_match('/^[a-f0-9]{16}$/', $q['v']) ? $q['v'] : null;
        if ($pv === null) {
            return;
        }
        $type = (string) ($q['t'] ?? '');
        $network = Detect::truncateIp(ClientIp::fromRequest($request));
        if ($type === 'e') {
            $ms = (int) ($q['e'] ?? 0);
            if ($ms > 0) {
                $this->enqueueJob(fn (Store $s) => $this->underLimit($s, $network, false) && $s->engage($pv, $ms));
            }
            return;
        }
        if ($type !== 'p') {
            return;
        }
        if ($this->options['collect'] === 'both') {
            // The server counted this view already (its pv); mark it human.
            $this->enqueueJob(fn (Store $s) => $this->underLimit($s, $network, false) && $s->confirm($pv));
            return;
        }
        $path = '/' . trim((string) ($q['p'] ?? ''), '/');
        $lang = (string) ($q['l'] ?? '');
        $page = $this->page($path, $lang);
        if ($page === null || !$page->isLive() || !$this->counts($request, $page->urlPath)) {
            return;
        }
        $hit = $this->hit($request, $page, is_string($q['r'] ?? null) ? $q['r'] : '', ['pv' => $pv, 'via' => 'b', 'human' => 1]);
        // The page's own query string, as the script saw it: only utm_* is read.
        parse_str(ltrim(is_string($q['q'] ?? null) ? $q['q'] : '', '?'), $pageQuery);
        $utm = Detect::utm($pageQuery);
        $hit['utm_source'] = $utm['source'];
        $hit['utm_medium'] = $utm['medium'];
        $hit['utm_campaign'] = $utm['campaign'];
        $device = Detect::deviceFromWidth((int) ($q['w'] ?? 0));
        if ($device !== null) {
            $hit['device'] = $device;
        }
        $this->enqueueJob(function (Store $s) use ($hit, $pv, $network): void {
            if (!$s->hasPv($pv) && $this->underLimit($s, $network, true)) {
                $s->record($hit);
            }
        });
    }

    /**
     * The beacon's flood guard (after the response, in the analytics DB):
     * Store::beaconAllowed() for the sender's network. Over the limit the
     * write is dropped — the answer is a 204 either way — and logged once
     * per network and window.
     */
    private function underLimit(Store $s, string $network, bool $view): bool
    {
        $state = $s->beaconAllowed($network, $view);
        if ($state === 2) {
            $this->logger?->notice('analytics: beacon limit reached for one network, further requests dropped' . ($view ? ' (views per day)' : ''));
        }
        return $state === 0;
    }

    /** Whether the sender is one we count (bots, prefetch, GPC / DNT, staff, excluded paths). */
    private function counts(ServerRequestInterface $request, string $folderPath): bool
    {
        if (BotCheck::isAutomated($request)) {
            return false;
        }
        if ($this->options['respectGpc'] && Detect::optedOut($request->getHeaderLine('Sec-GPC'), $request->getHeaderLine('DNT'))) {
            return false;
        }
        $public = '/' . trim(rawurldecode((string) ($request->getAttribute('station0.publicPath') ?? $folderPath)), '/');
        foreach ([$folderPath, $public] as $p) {
            if (($this->skipPath)($p)) {
                return false;
            }
            foreach ($this->options['exclude'] as $glob) {
                if (fnmatch($glob, $p, FNM_CASEFOLD)) {
                    return false;
                }
            }
        }
        if (!$this->options['countStaff'] && ($this->isStaff)()) {
            return false;
        }
        return true;
    }

    private function hit(ServerRequestInterface $request, Page $page, string $referrer, array $extra): array
    {
        if ($this->onIpHeader !== null) {
            ($this->onIpHeader)();
        }
        $server = $request->getServerParams();
        $host   = $request->getUri()->getHost() ?: (string) ($request->getHeaderLine('Host'));
        $ua     = $request->getHeaderLine('User-Agent');
        $peer   = (string) ($server['REMOTE_ADDR'] ?? '');
        // Behind a trusted proxy (core `proxy` config) the attribute holds the client.
        $ip     = ClientIp::fromRequest($request);
        $legacy = ($this->options['ipHeader'] ?? '') !== '' && $ip === $peer;
        if ($legacy) {
            // Deprecated `ipHeader`: the first value of the header, trusted blindly.
            $forwarded = ClientIp::normalize(trim(explode(',', $request->getHeaderLine($this->options['ipHeader']))[0]));
            $ip = $forwarded ?? $ip;
        }
        $country = '';
        if ($this->options['countryHeader'] !== '') {
            $country = Detect::country($request->getHeaderLine($this->options['countryHeader']));
        }
        if ($country === '' && $this->geo !== null && $ip !== '') {
            $country = Detect::country((string) ($this->geo)($ip));
        }
        [$ref, $source, $channel] = Detect::referrer($referrer, $host);
        // Query string of the page itself: only utm_* is read.
        $utm = Detect::utm($request->getQueryParams());
        return $extra + [
            'path'        => $page->urlPath,
            'lang'        => $this->languages !== null && $this->languages->enabled() ? (string) $page->lang : '',
            'fingerprint' => Detect::truncateIp($ip) . '|' . $ua . '|' . strtolower($host),
            'ref'         => $ref,
            'source'      => $source,
            'channel'     => $channel,
            'utm_source'  => $utm['source'],
            'utm_medium'  => $utm['medium'],
            'utm_campaign' => $utm['campaign'],
            'device'      => Detect::device($ua),
            'browser'     => Detect::browser($ua),
            'os'          => Detect::os($ua),
            'country'     => $country,
            'proxy'       => self::proxySignal($request, $peer, $ip),
        ];
    }

    /**
     * '' when the address looks like the visitor's own; else the name of the
     * forwarding header the request carries while its address is still the
     * connecting one (an unconfigured proxy: every visitor would share the
     * proxy's address). `!` prefix = the connecting address is private /
     * loopback, a strong sign. A header whose nearest address equals the
     * connecting one is not counted (0.38.1).
     */
    public static function proxySignal(ServerRequestInterface $request, string $peer, string $ip): string
    {
        if ($ip !== $peer) {
            return '';   // resolved through a trusted proxy (or ipHeader)
        }
        // A header whose nearest address is the peer itself only repeats
        // REMOTE_ADDR: the host already put the visitor there (Forpsi's
        // X-Real-IP, mod_remoteip). Not a proxy, and `'*'` would let a
        // client pick its address — so no notice.
        foreach (ClientIp::FORWARD_HEADERS as $name) {
            $value = trim($request->getHeaderLine($name));
            if ($value === '') {
                continue;
            }
            $hops = ClientIp::addresses($value, $name === 'Forwarded');
            if ($hops !== [] && end($hops) !== null && end($hops) === ClientIp::normalize($peer)) {
                continue;
            }
            return ($peer !== '' && ClientIp::isPrivate($peer) ? '!' : '') . $name;
        }
        return '';
    }

    private function page(string $path, ?string $lang = null): ?Page
    {
        $repo = $this->pages;
        if ($lang !== null && $this->languages !== null && $this->languages->enabled()) {
            if (!$this->languages->has($lang)) {
                return null;
            }
            $repo = $repo->in($lang);
        }
        return $repo->find($path === '' ? '/' : $path);
    }

    /**
     * The beacon is fetched by the page's own script: `Sec-Fetch-Site:
     * same-origin`, or (older browsers) a Referer on this host.
     */
    public static function sameOrigin(ServerRequestInterface $request): bool
    {
        $site = strtolower($request->getHeaderLine('Sec-Fetch-Site'));
        if ($site !== '') {
            return $site === 'same-origin';
        }
        $host = strtolower($request->getUri()->getHost());
        $ref  = strtolower((string) parse_url($request->getHeaderLine('Referer'), PHP_URL_HOST));
        return $host !== '' && $ref === $host;
    }

    // ── After the response ───────────────────────────────────────────────

    private function enqueue(array $hit): void
    {
        $this->enqueueJob(fn (Store $s) => $s->record($hit));
    }

    private function enqueueJob(\Closure $job): void
    {
        $this->queue[] = $job;
        if ($this->deferred) {
            return;
        }
        $this->deferred = true;
        ($this->defer)(fn () => $this->flush());
    }

    /** Write what is queued (called after the response; tests call it directly). */
    public function flush(): int
    {
        $jobs = $this->queue;
        $this->queue = [];
        $this->deferred = false;
        $n = 0;
        foreach ($jobs as $job) {
            try {
                $store = ($this->store)();
                // A damaged file is repaired here and the job done once more.
                $store->guard(static fn (): mixed => $job($store));
                $n++;
            } catch (SqliteOnHold) {
                // Being repaired, or given up: said once in the log, not per page view.
            } catch (\Throwable $e) {
                $this->logger?->warning('analytics: write dropped: ' . $e->getMessage());
                unset($e);   // its trace may keep the connection open, which a repair must close
            }
        }
        if (isset($store)) {
            try {
                $store->checkDaily();
            } catch (\Throwable $e) {
                $this->logger?->warning('analytics: daily check failed: ' . $e->getMessage());
            }
        }
        return $n;
    }

    /** @return int jobs waiting for the response to finish */
    public function pending(): int
    {
        return count($this->queue);
    }
}
