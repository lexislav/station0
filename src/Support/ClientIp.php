<?php

declare(strict_types=1);

namespace Station0\Support;

use Psr\Http\Message\ServerRequestInterface;

/**
 * The visitor's address and scheme behind a trusted proxy (config `proxy`,
 * docs/routing.md "Behind a proxy").
 *
 *   'proxy' => [
 *       'trusted'     => 'auto',              // private / loopback ranges | '*' | list of IPs / CIDRs
 *       'ipHeader'    => 'X-Forwarded-For',   // or X-Real-IP, CF-Connecting-IP, Forwarded
 *       'protoHeader' => 'X-Forwarded-Proto', // '' = ignore
 *   ],
 *
 * Without `trusted` nothing is trusted: the address is `REMOTE_ADDR`, as
 * before. With it, and only when `REMOTE_ADDR` is a trusted proxy, the
 * header is read from the right: the first address that is not a trusted
 * proxy is the client (a client can prepend anything; only what our own
 * proxies appended counts). `'*'` trusts the connecting address alone (one
 * hop: the right-most header value), for a site reachable only through
 * its proxy.
 *
 * The outermost step of Bootstrap::app() puts the result on the
 * request (`ATTRIBUTE`, the connecting address in `PEER_ATTRIBUTE`) and
 * turns the URI scheme to https when the trusted proxy says so; read it
 * with `fromRequest()`.
 */
final class ClientIp
{
    public const ATTRIBUTE = 'station0.clientIp';
    public const PEER_ATTRIBUTE = 'station0.peerIp';

    /** Ranges `trusted: auto` means: loopback, private, CGNAT, link-local, IPv6 unique-local. */
    public const PRIVATE_RANGES = [
        '127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10', '169.254.0.0/16',
        '::1/128', 'fc00::/7', 'fe80::/10',
    ];

    /** Headers a proxy puts the client address in (detection of an unconfigured proxy). */
    public const FORWARD_HEADERS = ['X-Forwarded-For', 'X-Real-IP', 'Forwarded', 'CF-Connecting-IP', 'True-Client-IP'];

    /**
     * @param list<string> $trusted IPs / CIDRs of our proxies
     * @param bool $anyPeer          `'*'`: the connecting address is a proxy, whatever it is (one hop)
     */
    public function __construct(
        private readonly array $trusted = [],
        private readonly string $ipHeader = 'X-Forwarded-For',
        private readonly string $protoHeader = 'X-Forwarded-Proto',
        private readonly bool $anyPeer = false,
    ) {}

    /** From config `proxy`; invalid entries are left out (an empty list trusts nothing). */
    public static function fromConfig(array $config): self
    {
        $proxy = $config['proxy'] ?? [];
        if (!is_array($proxy)) {
            return new self();
        }
        $trusted = $proxy['trusted'] ?? [];
        $anyPeer = $trusted === '*' || $trusted === ['*'];
        $list = [];
        if ($trusted === 'auto') {
            $list = self::PRIVATE_RANGES;
        } elseif (!$anyPeer) {
            foreach (is_array($trusted) ? $trusted : preg_split('/[\s,]+/', (string) $trusted) as $entry) {
                $entry = strtolower(trim((string) $entry));
                if ($entry === 'auto') {
                    array_push($list, ...self::PRIVATE_RANGES);
                } elseif ($entry !== '' && self::validRange($entry)) {
                    $list[] = $entry;
                }
            }
        }
        $header = static fn (mixed $v, string $default): string =>
            is_string($v) && preg_match('/^[A-Za-z0-9-]*$/', trim($v)) ? trim($v) : $default;
        return new self(
            array_values(array_unique($list)),
            $header($proxy['ipHeader'] ?? null, 'X-Forwarded-For') ?: 'X-Forwarded-For',
            $header($proxy['protoHeader'] ?? null, 'X-Forwarded-Proto'),
            $anyPeer,
        );
    }

    /** Whether any proxy is trusted at all. */
    public function configured(): bool
    {
        return $this->anyPeer || $this->trusted !== [];
    }

    public function ipHeader(): string
    {
        return $this->ipHeader;
    }

    /** The client address of a request (attribute set in Bootstrap, else resolved here). */
    public function of(ServerRequestInterface $request): string
    {
        $peer = (string) ($request->getServerParams()['REMOTE_ADDR'] ?? '');
        return $this->resolve($peer, $request->getHeaderLine($this->ipHeader));
    }

    /** The same from a `$_SERVER`-like array (Auth, Visitor: built before a request object exists). */
    public function fromServer(array $server): string
    {
        $peer = (string) ($server['REMOTE_ADDR'] ?? '');
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $this->ipHeader));
        return $this->resolve($peer, (string) ($server[$key] ?? ''));
    }

    /** Whether a trusted proxy says the browser used https. */
    public function forwardedHttps(ServerRequestInterface $request): bool
    {
        if ($this->protoHeader === '' || !$this->isProxy((string) ($request->getServerParams()['REMOTE_ADDR'] ?? ''))) {
            return false;
        }
        $line = $request->getHeaderLine($this->protoHeader);
        if (strcasecmp($this->protoHeader, 'Forwarded') === 0) {
            return (bool) preg_match('/(?:^|[;,\s])proto="?https"?/i', $line);
        }
        return strtolower(trim(explode(',', $line)[0])) === 'https';
    }

    /**
     * The request as the rest of the app should see it: the client address
     * in ATTRIBUTE, the connecting one in PEER_ATTRIBUTE, https when the
     * trusted proxy terminated TLS.
     */
    public function apply(ServerRequestInterface $request): ServerRequestInterface
    {
        $peer = (string) ($request->getServerParams()['REMOTE_ADDR'] ?? '');
        $request = $request
            ->withAttribute(self::PEER_ATTRIBUTE, $peer)
            ->withAttribute(self::ATTRIBUTE, $this->of($request));
        $uri = $request->getUri();
        if ($uri->getScheme() !== 'https' && $this->forwardedHttps($request)) {
            $uri = $uri->withScheme('https');
            if ($uri->getPort() === 80) {
                $uri = $uri->withPort(null);
            }
            $request = $request->withUri($uri, true);
        }
        return $request;
    }

    /** The client address of a request: the attribute from apply(), else REMOTE_ADDR. */
    public static function fromRequest(ServerRequestInterface $request): string
    {
        $ip = $request->getAttribute(self::ATTRIBUTE);
        return is_string($ip) && $ip !== '' ? $ip : (string) ($request->getServerParams()['REMOTE_ADDR'] ?? '');
    }

    /** The first proxy header carrying a client address, or null (analytics' unconfigured-proxy check). */
    public static function forwardHeaderOf(ServerRequestInterface $request): ?string
    {
        foreach (self::FORWARD_HEADERS as $name) {
            if (trim($request->getHeaderLine($name)) !== '') {
                return $name;
            }
        }
        return null;
    }

    private function resolve(string $peer, string $header): string
    {
        if (!$this->isProxy($peer) || trim($header) === '') {
            return $peer;
        }
        $hops = self::addresses($header, strcasecmp($this->ipHeader, 'Forwarded') === 0);
        if ($hops === []) {
            return $peer;
        }
        if ($this->anyPeer) {
            // One hop: what our proxy appended last.
            return $hops[count($hops) - 1] ?? $peer;
        }
        $client = $peer;
        for ($i = count($hops) - 1; $i >= 0; $i--) {
            $hop = $hops[$i];
            if ($hop === null) {
                break;   // garbage: don't believe anything left of it
            }
            $client = $hop;
            if (!$this->isTrusted($hop)) {
                return $hop;
            }
        }
        // Every hop is ours (or we stopped at garbage): the left-most good one.
        return $client;
    }

    private function isProxy(string $peer): bool
    {
        if ($peer === '' || filter_var($peer, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        return $this->anyPeer || $this->isTrusted($peer);
    }

    private function isTrusted(string $ip): bool
    {
        foreach ($this->trusted as $range) {
            if (self::inRange($ip, $range)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Addresses of a forwarding header, left to right; null for an entry that
     * is not an IP (unknown, obfuscated, garbage).
     *
     * @return list<?string>
     */
    public static function addresses(string $header, bool $forwarded = false): array
    {
        $out = [];
        foreach (explode(',', $header) as $part) {
            $part = trim($part);
            if ($forwarded) {
                if (!preg_match('/(?:^|;)\s*for=("?)([^";]+)\1/i', $part, $m)) {
                    continue;   // an element without for= says nothing about the client
                }
                $part = $m[2];
            }
            if ($part === '') {
                continue;
            }
            $out[] = self::normalize($part);
        }
        return $out;
    }

    /** `1.2.3.4:80`, `[2001:db8::1]:443`, `"[::1]"` → the bare address, or null. */
    public static function normalize(string $value): ?string
    {
        $value = trim($value, " \t\"");
        if (preg_match('/^\[([^\]]+)\](?::\d+)?$/', $value, $m)) {
            $value = $m[1];
        } elseif (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\d+$/', $value, $m)) {
            $value = $m[1];
        }
        return filter_var($value, FILTER_VALIDATE_IP) !== false ? strtolower($value) : null;
    }

    public static function isPrivate(string $ip): bool
    {
        foreach (self::PRIVATE_RANGES as $range) {
            if (self::inRange($ip, $range)) {
                return true;
            }
        }
        return false;
    }

    /** `$ip` in `$range` (an address or a CIDR), same family only. */
    public static function inRange(string $ip, string $range): bool
    {
        [$net, $bits] = str_contains($range, '/') ? explode('/', $range, 2) : [$range, null];
        $a = @inet_pton($ip);
        $b = @inet_pton($net);
        if ($a === false || $b === false || strlen($a) !== strlen($b)) {
            return false;
        }
        $bits = $bits === null ? strlen($a) * 8 : (int) $bits;
        $bytes = intdiv($bits, 8);
        if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($a[$bytes]) & $mask) === (ord($b[$bytes]) & $mask);
    }

    private static function validRange(string $entry): bool
    {
        [$net, $bits] = str_contains($entry, '/') ? explode('/', $entry, 2) : [$entry, null];
        $bin = @inet_pton($net);
        if ($bin === false) {
            return false;
        }
        return $bits === null || (ctype_digit($bits) && (int) $bits <= strlen($bin) * 8);
    }
}
