<?php

declare(strict_types=1);

namespace Station0\Plugin\Analytics;

use Station0\Plugin\Seo\AiBots;

/**
 * What a request says about its sender, reduced to coarse classes: bot or
 * not, device class, browser and OS family (no versions), the referrer's
 * channel, a truncated IP for the daily visitor hash. Nothing here is
 * stored as is — Collector keeps only the classes.
 */
final class Detect
{
    /** Generic crawler / tool markers in a user agent. */
    private const BOT = '/bot\b|bot\/|crawl|spider|slurp|scrap|fetch|preview|scan|monitor|probe|check|archiver|curl|wget|python|httpclient|http-client|java\/|go-http|okhttp|axios|node-fetch|libwww|perl|ruby|php\/|headless|phantom|puppeteer|playwright|selenium|lighthouse|pagespeed|gtmetrix|pingdom|uptime|statuscake|facebookexternalhit|embedly|whatsapp|telegram|discord|slack|skype|feed|rss|validator|mediapartners|adsbot|ia_archiver/i';

    public const SEARCH = ['google.', 'bing.com', 'seznam.cz', 'duckduckgo.com', 'yahoo.', 'yandex.', 'ecosia.org',
        'baidu.com', 'search.brave.com', 'qwant.com', 'startpage.com', 'kagi.com', 'search.seznam.cz'];
    public const SOCIAL = ['facebook.com', 'fb.com', 'instagram.com', 't.co', 'twitter.com', 'x.com', 'linkedin.com',
        'lnkd.in', 'reddit.com', 'youtube.com', 'youtu.be', 'pinterest.', 'tiktok.com', 'bsky.app', 'threads.net',
        'mastodon.', 'vk.com', 'tumblr.com', 'quora.com'];

    public static function isBot(string $ua): bool
    {
        if (trim($ua) === '' || strlen($ua) < 20 || preg_match(self::BOT, $ua)) {
            return true;
        }
        foreach ([...AiBots::TRAINING, ...AiBots::SEARCH] as $agent) {
            if (stripos($ua, $agent) !== false) {
                return true;
            }
        }
        return false;
    }

    /** `Sec-GPC: 1` (Global Privacy Control) or `DNT: 1`. */
    public static function optedOut(string $gpc, string $dnt): bool
    {
        return trim($gpc) === '1' || trim($dnt) === '1';
    }

    /** `Sec-Purpose: prefetch` / `Purpose: prefetch` / `X-Moz: prefetch` / `X-Purpose: preview`. */
    public static function isPrefetch(array $headers): bool
    {
        foreach ($headers as $value) {
            if (preg_match('/prefetch|prerender|preview/i', (string) $value)) {
                return true;
            }
        }
        return false;
    }

    public static function device(string $ua): string
    {
        return match (true) {
            (bool) preg_match('/iPad|Tablet|PlayBook|Silk|Kindle|Android(?!.*Mobile)/i', $ua) => 'tablet',
            (bool) preg_match('/Mobi|iPhone|iPod|Android.*Mobile|Windows Phone|Opera Mini/i', $ua) => 'mobile',
            default => 'desktop',
        };
    }

    public static function browser(string $ua): string
    {
        return match (true) {
            (bool) preg_match('/Edg(e|A|iOS)?\//', $ua)         => 'Edge',
            (bool) preg_match('/OPR\/|Opera/', $ua)             => 'Opera',
            (bool) preg_match('/SamsungBrowser/', $ua)          => 'Samsung Internet',
            (bool) preg_match('/YaBrowser/', $ua)               => 'Yandex',
            (bool) preg_match('/Vivaldi/', $ua)                 => 'Vivaldi',
            (bool) preg_match('/Firefox|FxiOS/', $ua)           => 'Firefox',
            (bool) preg_match('/Chrome|CriOS|Chromium/', $ua)   => 'Chrome',
            (bool) preg_match('/Safari/', $ua)                  => 'Safari',
            default                                             => 'Other',
        };
    }

    public static function os(string $ua): string
    {
        return match (true) {
            (bool) preg_match('/iPhone|iPad|iPod/', $ua)        => 'iOS',
            (bool) preg_match('/Android/', $ua)                 => 'Android',
            (bool) preg_match('/CrOS/', $ua)                    => 'ChromeOS',
            (bool) preg_match('/Windows/', $ua)                 => 'Windows',
            (bool) preg_match('/Mac OS X|Macintosh/', $ua)      => 'macOS',
            (bool) preg_match('/Linux|X11/', $ua)               => 'Linux',
            default                                             => 'Other',
        };
    }

    /** Device class from a viewport width (beacon). */
    public static function deviceFromWidth(int $width): ?string
    {
        return $width <= 0 ? null : ($width < 768 ? 'mobile' : ($width < 1100 ? 'tablet' : 'desktop'));
    }

    /** IPv4 → /24, IPv6 → /48; '' for anything else. */
    public static function truncateIp(string $ip): string
    {
        $bin = @inet_pton(trim($ip));
        if ($bin === false) {
            return '';
        }
        if (strlen($bin) === 4) {
            return inet_ntop(substr($bin, 0, 3) . "\0");
        }
        return inet_ntop(substr($bin, 0, 6) . str_repeat("\0", 10));
    }

    /**
     * The referrer reduced to what is kept: `[ref, source, channel]`.
     * ref = host for other sites, host + path (no query) for this one;
     * source = the other site's host ('' for direct / internal);
     * channel = direct | internal | search | social | referral.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public static function referrer(string $referrer, string $host): array
    {
        $referrer = trim($referrer);
        if ($referrer === '') {
            return ['', '', 'direct'];
        }
        $parts = parse_url($referrer);
        $rhost = strtolower((string) ($parts['host'] ?? ''));
        if ($rhost === '' || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https', 'android-app'], true)) {
            return ['', '', 'direct'];
        }
        $bare  = preg_replace('/^www\./', '', $rhost);
        $own   = preg_replace('/^www\./', '', strtolower(explode(':', $host)[0]));
        if ($bare === $own) {
            $path = mb_strcut('/' . ltrim((string) ($parts['path'] ?? '/'), '/'), 0, 300);
            return [$bare . $path, '', 'internal'];
        }
        $bare = mb_strcut($bare, 0, 120);
        foreach (self::SEARCH as $needle) {
            if (self::hostIs($bare, $needle)) {
                return [$bare, $bare, 'search'];
            }
        }
        foreach (self::SOCIAL as $needle) {
            if (self::hostIs($bare, $needle)) {
                return [$bare, $bare, 'social'];
            }
        }
        return [$bare, $bare, 'referral'];
    }

    /** `google.` matches google.com / google.cz / news.google.com; `t.co` only t.co (+ subdomains). */
    private static function hostIs(string $host, string $needle): bool
    {
        if (str_ends_with($needle, '.')) {
            return (bool) preg_match('/(^|\.)' . preg_quote($needle, '/') . '[a-z.]+$/', $host);
        }
        return $host === $needle || str_ends_with($host, '.' . $needle);
    }

    /** utm_source / utm_medium / utm_campaign of a query, lower-cased and cut. */
    public static function utm(array $query): array
    {
        $out = [];
        foreach (['source', 'medium', 'campaign'] as $k) {
            $v = $query['utm_' . $k] ?? '';
            $out[$k] = is_string($v) ? mb_substr(mb_strtolower(trim($v)), 0, 100) : '';
        }
        return $out;
    }

    /** Two-letter country code from a trusted header value; '' when unusable (XX, T1 = Tor, A1 …). */
    public static function country(string $value): string
    {
        $value = strtoupper(trim($value));
        return preg_match('/^[A-Z]{2}$/', $value) && !in_array($value, ['XX', 'T1', 'A1', 'A2', 'O1', 'EU', 'AP'], true) ? $value : '';
    }
}
