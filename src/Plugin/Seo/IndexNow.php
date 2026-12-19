<?php

declare(strict_types=1);

namespace Station0\Plugin\Seo;

use Psr\Log\LoggerInterface;
use Station0\Service\AccessPolicy;
use Station0\Service\ContentRepository;
use Station0\Service\Languages;
use Station0\Service\Page;
use Station0\Service\ThumbService;

/**
 * IndexNow (docs/seo.md): tells Bing, Yandex, Seznam, Naver … right away
 * that a URL changed. Google does not take part; its signal stays the
 * sitemap's `lastmod`.
 *
 * Content events put absolute URLs into a queue (deduplicated); the queue is
 * sent once, at the end of the request, after the response
 * (`fastcgi_finish_request` where available), in POSTs of up to `batchSize`
 * URLs. Nothing here throws: failures go to `writable/logs/indexnow.log`.
 *
 * Which URLs: Resolver::indexable() is the only rule. A page that is not
 * indexable is never submitted; old URLs after a rename or move are
 * submitted for a page that is indexable now, and a deleted page's URLs
 * when they were indexable just before the delete (snapshot()).
 */
final class IndexNow
{
    public const ENDPOINT = 'https://api.indexnow.org/indexnow';

    /** Hosts never pinged from (judged by canonicalBase). */
    private const LOCAL_SUFFIXES = ['.local', '.test', '.localhost', '.internal', '.invalid', '.example'];

    /** @var array<string, true> */
    private array $queue = [];

    private bool $deferred = false;

    /** @var array<string, list<string>> URLs of a page about to be deleted, by folder path */
    private array $snapshots = [];

    /**
     * @param array{endpoint: string, batchSize: int, timeout: float, logLimit: int, parents: bool} $options
     * @param ?\Closure(callable): void $defer  runs a job after the response (default: register_shutdown_function)
     */
    public function __construct(
        private readonly array $options,
        private readonly Resolver $seo,
        private readonly ContentRepository $pages,
        private readonly Languages $languages,
        private readonly AccessPolicy $access,
        private readonly HttpClient $http,
        private readonly ?string $key,
        private readonly string $logFile,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?\Closure $defer = null,
    ) {}

    /**
     * The key: env `INDEXNOW_KEY`, else `writable/indexnow.key` (generated
     * once, like `thumbs.key`). Null when the env value is not a valid key
     * (8–128 characters a-z, A-Z, 0-9, `-`).
     */
    public static function keyFor(array $config): ?string
    {
        static $memo = [];
        $env = getenv('INDEXNOW_KEY');
        $env = $env !== false && $env !== '' ? $env : (string) ($_ENV['INDEXNOW_KEY'] ?? '');
        if ($env !== '') {
            return self::validKey(trim($env)) ? trim($env) : null;
        }
        $file = dirname((string) $config['paths']['cache']) . '/indexnow.key';
        if (!isset($memo[$file]) || !is_file($file)) {
            $memo[$file] = ThumbService::loadOrCreateKey($file);
        }
        return self::validKey($memo[$file]) ? $memo[$file] : null;
    }

    public static function validKey(string $key): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9-]{8,128}$/', $key);
    }

    public function key(): ?string
    {
        return $this->key;
    }

    /** `https://example.com/{key}.txt` */
    public function keyLocation(): string
    {
        return $this->seo->absolute('/' . $this->key . '.txt');
    }

    /**
     * Why nothing may be sent from here, or null: indexing off (`indexing:
     * false`, STATION0_NOINDEX), no / local canonicalBase, no valid key.
     */
    public function blocked(): ?string
    {
        if (!$this->seo->indexingEnabled()) {
            return 'indexing is off';
        }
        $host = $this->host();
        if ($host === '') {
            return 'no canonicalBase';
        }
        if (self::isLocalHost($host)) {
            return "local host '{$host}'";
        }
        if ($this->key === null) {
            return 'no valid key (INDEXNOW_KEY)';
        }
        return null;
    }

    public static function isLocalHost(string $host): bool
    {
        $host = strtolower(trim($host, '[]. '));
        if (in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0'], true) || str_starts_with($host, '127.')) {
            return true;
        }
        foreach (self::LOCAL_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }
        // Private and reserved IP ranges are not public sites either.
        return filter_var($host, FILTER_VALIDATE_IP) !== false
            && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    private function host(): string
    {
        return strtolower((string) parse_url($this->seo->base(), PHP_URL_HOST));
    }

    // ── Events ───────────────────────────────────────────────────────────

    /** Listener for the content events (Plugin::register()). Never throws. */
    public function onEvent(array $payload, string $event): void
    {
        try {
            if ($this->blocked() !== null) {
                return;
            }
            match ($event) {
                'page.saved', 'page.moved'                   => $this->changed($payload),
                'page.deleted', 'page.translation.deleted'   => $this->deleted((string) ($payload['path'] ?? '')),
                'visibility.changed'                         => $this->scheduled((array) ($payload['pages'] ?? [])),
                default                                      => null,
            };
        } catch (\Throwable $e) {
            $this->log('error', "{$event}: " . $e->getMessage());
        }
    }

    /**
     * Before a delete runs (admin POST, Plugin's middleware): the URLs the
     * page has now — in $lang only, or in every language.
     */
    public function snapshot(string $path, ?string $lang = null): void
    {
        try {
            if ($this->blocked() !== null) {
                return;
            }
            $urls = [];
            // A page delete takes its sub-pages too (a translation: that file only).
            $paths = $lang === null ? [$path, ...$this->pages->subtreePaths($path)] : [$path];
            foreach ($this->codes() as $code) {
                if ($lang === null || $code === $lang || ($code === '' && $lang === $this->languages->default())) {
                    foreach ($paths as $one) {
                        $page = $this->pages->in($code)->find($one);
                        if ($page !== null && $this->seo->indexable($page)) {
                            $urls[] = $this->seo->url($page);
                        }
                    }
                }
            }
            $this->snapshots[$this->norm($path)] = $urls;
        } catch (\Throwable $e) {
            $this->log('error', 'snapshot ' . $path . ': ' . $e->getMessage());
        }
    }

    /** page.saved / page.moved: the page (+ subpages after a rename / move), old URLs, parents. */
    private function changed(array $payload): void
    {
        $path     = $this->norm((string) ($payload['path'] ?? '/'));
        $previous = isset($payload['previous_path']) ? $this->norm((string) $payload['previous_path']) : null;
        $previous = $previous === $path ? null : $previous;

        $this->queuePage($path, $previous);
        if ($previous !== null) {
            foreach ($this->pages->in('')->all() as $sub) {
                if (str_starts_with($sub->urlPath, rtrim($path, '/') . '/')) {
                    $this->queuePage($sub->urlPath, $previous . substr($sub->urlPath, strlen($path)), $path, $previous);
                }
            }
            $this->queueParent($previous);
        }
        // A translation's own slug changed: its old URL.
        $lang = (string) ($payload['lang'] ?? '');
        if (isset($payload['previous_public_path']) && $lang !== '') {
            $page = $this->pages->in($lang)->find($path);
            if ($page !== null && $this->seo->indexable($page)) {
                $this->queue([$this->seo->absolute($this->languages->url((string) $payload['previous_public_path'], $lang))]);
            }
        }
        $this->queueParent($path);
    }

    /** page.deleted / page.translation.deleted: what snapshot() saw, and the parent listing. */
    private function deleted(string $path): void
    {
        $path = $this->norm($path);
        $this->queue($this->snapshots[$path] ?? []);
        unset($this->snapshots[$path]);
        $this->queueParent($path);
    }

    /** visibility.changed: pages published (now indexable) or expired (indexable just before). */
    private function scheduled(array $pages): void
    {
        foreach ($pages as $entry) {
            if (!is_array($entry) || !isset($entry['path'])) {
                continue;
            }
            $page = $this->pages->in((string) ($entry['lang'] ?? ''))->find((string) $entry['path']);
            if ($page === null) {
                continue;
            }
            $at = ($entry['transition'] ?? '') === 'expire' ? (int) ($entry['at'] ?? 0) - 1 : null;
            if ($this->seo->indexable($page, $at)) {
                $this->queue([$this->seo->url($page)]);
                $this->queueParent($page->urlPath);
            }
        }
    }

    /**
     * Every indexable translation of the page at $path; with $previous (the
     * folder path before a rename / move) also its old URLs. For a subpage
     * of the renamed page, $root / $rootPrevious are that page's new and old
     * folder paths.
     */
    private function queuePage(string $path, ?string $previous = null, ?string $root = null, ?string $rootPrevious = null): void
    {
        $root ??= $path;
        $rootPrevious ??= $previous;
        foreach ($this->codes() as $code) {
            $repo = $this->pages->in($code);
            $page = $repo->find($path);
            if ($page === null || !$this->seo->indexable($page)) {
                continue;
            }
            $urls = [$this->seo->url($page)];
            if ($previous !== null && !$this->access->pageRequiresMember($previous)) {
                $public = $page->publicPath !== '' ? $page->publicPath : $page->urlPath;
                $rootPage = $root === $path ? $page : $repo->find($root);
                $rootPublic = $rootPage === null ? $root : ($rootPage->publicPath !== '' ? $rootPage->publicPath : $rootPage->urlPath);
                if ($public === $rootPublic || str_starts_with($public, rtrim($rootPublic, '/') . '/')) {
                    $old = $this->oldPublic($repo, $rootPage, $rootPrevious, $code) . substr($public, strlen($rootPublic));
                    $urls[] = $this->seo->absolute($this->languages->url($old, $code === '' ? null : $code));
                }
            }
            $this->queue($urls);
        }
    }

    /** Public path the renamed / moved page had in $code: old parent's public path + its slug. */
    private function oldPublic(ContentRepository $repo, ?Page $page, string $previous, string $code): string
    {
        if ($code === '' || $this->languages->isDefault($code)) {
            return $previous;
        }
        $parent = dirname($previous);
        $parent = $parent === '/' || $parent === '\\' || $parent === '.' ? '' : $repo->publicPathOf($parent);
        return rtrim($parent, '/') . '/' . ($page?->translatedSlug ?? basename($previous));
    }

    /** The listing page above $path (the home page for a top-level page), when indexable. */
    private function queueParent(string $path): void
    {
        if (!$this->options['parents'] || $path === '/') {
            return;
        }
        $parent = dirname($path);
        $parent = $parent === '\\' || $parent === '.' ? '/' : $parent;
        foreach ($this->codes() as $code) {
            $page = $this->pages->in($code)->find($parent);
            if ($page !== null && $this->seo->indexable($page)) {
                $this->queue([$this->seo->url($page)]);
            }
        }
    }

    /** @return list<string> site language codes ('' on a single-language site) */
    private function codes(): array
    {
        return $this->languages->enabled() ? $this->languages->codes() : [''];
    }

    private function norm(string $path): string
    {
        return '/' . trim($path, '/');
    }

    // ── Queue ────────────────────────────────────────────────────────────

    /**
     * Add URLs to the queue, which is sent after the response. Only URLs on
     * the canonical host are kept.
     *
     * @param list<string> $urls
     */
    public function queue(array $urls): void
    {
        $host = $this->host();
        foreach ($urls as $url) {
            if (strtolower((string) parse_url($url, PHP_URL_HOST)) === $host) {
                $this->queue[$url] = true;
            }
        }
        if ($this->queue !== [] && !$this->deferred) {
            $this->deferred = true;
            $job = fn () => $this->flush();
            if ($this->defer !== null) {
                ($this->defer)($job);
            } else {
                register_shutdown_function(static function () use ($job): void {
                    ignore_user_abort(true);
                    if (session_status() === PHP_SESSION_ACTIVE) {
                        session_write_close();   // don't block the editor's next request
                    }
                    if (function_exists('fastcgi_finish_request')) {
                        fastcgi_finish_request();
                    }
                    $job();
                });
            }
        }
    }

    /** @return list<string> */
    public function queued(): array
    {
        return array_keys($this->queue);
    }

    /**
     * Send the queue. Never throws.
     *
     * @return array{sent: int, failed: int, skipped: ?string}
     */
    public function flush(): array
    {
        $urls = array_keys($this->queue);
        $this->queue    = [];
        $this->deferred = false;
        return $this->submit($urls);
    }

    /**
     * Send $urls now, in batches. Never throws; every batch is logged.
     *
     * @param list<string> $urls
     * @return array{sent: int, failed: int, skipped: ?string}
     */
    public function submit(array $urls): array
    {
        $result = ['sent' => 0, 'failed' => 0, 'skipped' => null];
        $urls   = array_values(array_unique($urls));
        if ($urls === []) {
            return $result;
        }
        try {
            if (($reason = $this->blocked()) !== null) {
                $result['skipped'] = $reason;
                return $result;
            }
            foreach (array_chunk($urls, $this->options['batchSize']) as $batch) {
                $body = json_encode([
                    'host'        => $this->host(),
                    'key'         => $this->key,
                    'keyLocation' => $this->keyLocation(),
                    'urlList'     => $batch,
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                try {
                    $status = $this->http->post($this->options['endpoint'], $body,
                        ['Content-Type' => 'application/json; charset=utf-8'], $this->options['timeout']);
                } catch (\Throwable $e) {
                    $status = 0;
                    $error  = $e->getMessage();
                }
                $summary = count($batch) . ' URL' . (count($batch) === 1 ? '' : 's') . ': ' . implode(' ', array_slice($batch, 0, 20))
                    . (count($batch) > 20 ? ' …' : '');
                if ($status === 200 || $status === 202) {
                    $result['sent'] += count($batch);
                    $this->log('ok', "{$status} {$summary}");
                } else {
                    $result['failed'] += count($batch);
                    $why = $status === 0 ? ($error ?? 'request failed') : "HTTP {$status}" . self::meaning($status);
                    $this->log('error', "{$why} — {$summary}");
                    $this->logger?->warning("IndexNow submit failed: {$why}");
                }
                unset($error);
            }
        } catch (\Throwable $e) {
            $result['failed'] = count($urls) - $result['sent'];
            $this->log('error', $e->getMessage());
        }
        return $result;
    }

    private static function meaning(int $status): string
    {
        return match ($status) {
            400 => ' (bad request)',
            403 => ' (key not valid — is /{key}.txt reachable?)',
            422 => ' (URLs do not belong to the host)',
            429 => ' (too many requests)',
            default => '',
        };
    }

    // ── Log ──────────────────────────────────────────────────────────────

    /** One line in indexnow.log; the file is cut to its newer half above `logLimit` bytes. */
    private function log(string $level, string $message): void
    {
        try {
            $dir = dirname($this->logFile);
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            $line = sprintf("[%s] %s %s\n", date('c'), $level, str_replace(["\r", "\n"], ' ', $message));
            @file_put_contents($this->logFile, $line, FILE_APPEND | LOCK_EX);
            clearstatcache(true, $this->logFile);
            $limit = $this->options['logLimit'];
            if ($limit > 0 && (int) @filesize($this->logFile) > $limit) {
                $fh = @fopen($this->logFile, 'c+');
                if ($fh !== false && flock($fh, LOCK_EX)) {
                    $content = (string) stream_get_contents($fh);
                    $keep    = substr($content, -intdiv($limit, 2));
                    $cut     = strpos($keep, "\n");
                    $keep    = $cut === false ? '' : substr($keep, $cut + 1);
                    ftruncate($fh, 0);
                    rewind($fh);
                    fwrite($fh, $keep);
                    flock($fh, LOCK_UN);
                }
                if ($fh !== false) {
                    fclose($fh);
                }
            }
        } catch (\Throwable) {
        }
    }
}
