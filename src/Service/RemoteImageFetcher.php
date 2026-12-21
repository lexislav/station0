<?php

declare(strict_types=1);

namespace Station0\Service;

use Station0\Support\SvgSanitizer;

/**
 * Downloads one image a pasted article points at (`POST {adminPath}/paste/import`)
 * without opening the server to SSRF:
 *
 * - `http` / `https` only, no user info in the URL;
 * - the host is resolved once (A + AAAA); when any address is not a public
 *   unicast one (private, loopback, link-local, CGNAT, reserved, multicast,
 *   IPv4 inside IPv6) the URL is refused, else the connection is pinned to
 *   the first address (curl `CURLOPT_RESOLVE`), so a second DNS answer can't
 *   point somewhere else;
 * - redirects are followed by hand, at most `MAX_REDIRECTS`, each target
 *   checked like the first URL;
 * - `TIMEOUT` seconds per request, no proxy from the environment;
 * - the body is cut off above `$maxBytes` (a `Content-Length` above it is
 *   refused before reading);
 * - the bytes must sniff as JPEG, PNG, GIF, WebP or SVG — whatever the
 *   server's `Content-Type` says; SVG goes through `SvgSanitizer`.
 *
 * `$resolve` / `$transport` are the DNS lookup and the HTTP request
 * (tests replace them; the defaults use the system resolver and curl).
 */
final class RemoteImageFetcher
{
    public const MAX_REDIRECTS = 3;
    public const TIMEOUT       = 10;

    /** Sniffed MIME ⇒ stored extension. */
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif',
        'image/webp' => 'webp', 'image/svg+xml' => 'svg'];

    /** @var \Closure(string): list<string> */
    private readonly \Closure $resolve;

    /** @var \Closure(string, string, int, string, int, int): array{status: int, headers: array<string, string>, body: string} */
    private readonly \Closure $transport;

    /**
     * @param (\Closure(string): list<string>)|null $resolve host ⇒ IP addresses
     * @param (\Closure(string $url, string $host, int $port, string $ip, int $maxBytes, int $timeout): array{status: int, headers: array<string, string>, body: string})|null $transport
     *        one request pinned to $ip, no redirects followed; throws RemoteImageException
     *        (e.g. above $maxBytes)
     */
    public function __construct(
        private readonly int $maxBytes = MediaService::MAX_BYTES,
        ?\Closure $resolve = null,
        ?\Closure $transport = null,
    ) {
        $this->resolve   = $resolve ?? self::systemResolve(...);
        $this->transport = $transport ?? self::curl(...);
    }

    /**
     * @return array{bytes: string, mime: string, ext: string, name: string}
     *         name = a file name for the upload (the URL's, else `pasted-image.<ext>`)
     * @throws RemoteImageException
     */
    public function fetch(string $url): array
    {
        for ($hop = 0; ; $hop++) {
            [$host, $port] = $this->check($url);
            $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ($this->resolve)($host);
            if ($ips === []) {
                throw new RemoteImageException('Host not found: ' . $host);
            }
            foreach ($ips as $ip) {
                if (!self::isPublic($ip)) {
                    throw new RemoteImageException('Address not allowed: ' . $host);
                }
            }
            $res    = ($this->transport)($url, $host, $port, $ips[0], $this->maxBytes, self::TIMEOUT);
            $status = (int) $res['status'];
            if (in_array($status, [301, 302, 303, 307, 308], true)) {
                $location = trim($res['headers']['location'] ?? '');
                if ($location === '') {
                    throw new RemoteImageException('Redirect without a target');
                }
                if ($hop >= self::MAX_REDIRECTS) {
                    throw new RemoteImageException('Too many redirects');
                }
                $url = self::absolute($url, $location);
                continue;
            }
            if ($status !== 200) {
                throw new RemoteImageException('HTTP ' . $status);
            }
            return $this->image($url, $res);
        }
    }

    /** @return array{0: string, 1: int} host (lower-cased, IPv6 without brackets), port */
    private function check(string $url): array
    {
        $parts  = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($parts === false || !in_array($scheme, ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
            throw new RemoteImageException('Only http(s) URLs can be imported');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new RemoteImageException('URLs with credentials are not imported');
        }
        $host = strtolower(trim($parts['host'], '[]'));
        return [$host, (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80))];
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $res
     * @return array{bytes: string, mime: string, ext: string, name: string}
     */
    private function image(string $url, array $res): array
    {
        $length = $res['headers']['content-length'] ?? null;
        if (($length !== null && ctype_digit(trim($length)) && (int) $length > $this->maxBytes)
            || strlen($res['body']) > $this->maxBytes) {
            throw new RemoteImageException('Image too large');
        }
        $bytes = $res['body'];
        $mime  = self::sniff($bytes);
        if ($mime === null) {
            throw new RemoteImageException('Not an image');
        }
        if ($mime === 'image/svg+xml') {
            try {
                $bytes = SvgSanitizer::sanitize($bytes)['svg'];
            } catch (\RuntimeException $e) {
                throw new RemoteImageException($e->getMessage());
            }
        }
        $ext  = self::TYPES[$mime];
        $base = pathinfo(rawurldecode((string) parse_url($url, PHP_URL_PATH)), PATHINFO_FILENAME);
        $own  = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        // Only a name that says it is an image (Google Docs' paths are long random ids).
        $name = in_array($own, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg'], true) && $base !== '' ? $base : 'pasted-image';
        return ['bytes' => $bytes, 'mime' => $mime, 'ext' => $ext, 'name' => $name . '.' . $ext];
    }

    private static function sniff(string $bytes): ?string
    {
        if ($bytes === '') {
            return null;
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: '';
        if (isset(self::TYPES[$mime]) && $mime !== 'image/svg+xml') {
            return $mime;
        }
        $head = substr($bytes, 0, 1024);
        if (in_array($mime, ['image/svg+xml', 'text/xml', 'application/xml', 'text/plain', 'text/html'], true)
            && stripos($head, '<svg') !== false && stripos($head, 'xmlns') !== false) {
            return 'image/svg+xml';
        }
        return null;
    }

    /** True for a public unicast address (not private, loopback, link-local, reserved, multicast …). */
    public static function isPublic(string $ip): bool
    {
        $ip = strtolower(trim($ip, '[]'));
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $bin = (string) inet_pton($ip);
            // IPv4 mapped / NAT64 / 6to4: judge the IPv4 address inside.
            if (str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff") || str_starts_with($bin, "\x00\x64\xff\x9b" . str_repeat("\0", 8))) {
                return self::isPublic((string) inet_ntop(substr($bin, 12, 4)));
            }
            if (str_starts_with($bin, "\x00\x64\xff\x9b\x00\x01")) {
                return false;           // 64:ff9b:1::/48, local-use NAT64 (RFC 8215)
            }
            if (str_starts_with($bin, "\x20\x02")) {
                return self::isPublic((string) inet_ntop(substr($bin, 2, 4)));
            }
            if ($bin[0] === "\xff") {
                return false;           // multicast
            }
        } elseif ((int) explode('.', $ip)[0] >= 224) {
            return false;               // multicast, class E, broadcast
        }
        return filter_var($ip, FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE) !== false;
    }

    /** A redirect target against the URL it came from. */
    private static function absolute(string $base, string $location): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $location)) {
            return $location;
        }
        $b      = parse_url($base);
        $scheme = $b['scheme'] ?? 'http';
        if (str_starts_with($location, '//')) {
            return $scheme . ':' . $location;
        }
        $origin = $scheme . '://' . (isset($b['host']) && str_contains($b['host'], ':') && !str_starts_with($b['host'], '[') ? '[' . $b['host'] . ']' : ($b['host'] ?? ''))
            . (isset($b['port']) ? ':' . $b['port'] : '');
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        $dir = preg_replace('#/[^/]*$#', '/', $b['path'] ?? '/') ?? '/';
        return $origin . ($dir === '' ? '/' : $dir) . $location;
    }

    /** @return list<string> */
    private static function systemResolve(string $host): array
    {
        $ips = gethostbynamel($host) ?: [];
        $six = @dns_get_record($host, DNS_AAAA) ?: [];
        foreach ($six as $r) {
            if (isset($r['ipv6'])) {
                $ips[] = $r['ipv6'];
            }
        }
        return array_values(array_unique($ips));
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private static function curl(string $url, string $host, int $port, string $ip, int $maxBytes, int $timeout): array
    {
        if (!function_exists('curl_init')) {
            throw new RemoteImageException('Importing images needs the PHP curl extension');
        }
        $headers = [];
        $body    = '';
        $tooBig  = false;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RESOLVE         => [$host . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)],
            CURLOPT_FOLLOWLOCATION  => false,
            CURLOPT_PROTOCOLS_STR   => 'http,https',
            CURLOPT_PROXY           => '',
            CURLOPT_NOPROXY         => '*',
            CURLOPT_CONNECTTIMEOUT  => min(5, $timeout),
            CURLOPT_TIMEOUT         => $timeout,
            CURLOPT_USERAGENT       => 'Station0 (paste image import)',
            CURLOPT_HTTPHEADER      => ['Accept: image/*'],
            CURLOPT_ENCODING        => '',
            CURLOPT_HEADERFUNCTION  => static function ($ch, string $line) use (&$headers): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $headers = [];
                } elseif (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $headers[strtolower(trim($k))] = trim($v);
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION   => static function ($ch, string $data) use (&$body, &$tooBig, $maxBytes): int {
                if (strlen($body) + strlen($data) > $maxBytes) {
                    $tooBig = true;
                    return 0;           // aborts the transfer
                }
                $body .= $data;
                return strlen($data);
            },
        ]);
        $ok     = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error  = curl_error($ch);
        if ($tooBig) {
            throw new RemoteImageException('Image too large');
        }
        if ($ok === false) {
            throw new RemoteImageException('Download failed: ' . $error);
        }
        return ['status' => $status, 'headers' => $headers, 'body' => $body];
    }
}
