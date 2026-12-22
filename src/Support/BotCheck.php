<?php

declare(strict_types=1);

namespace Station0\Support;

use Psr\Http\Message\ServerRequestInterface;
use Station0\Plugin\Seo\AiBots;

/**
 * Did a person ask for this page? The one rule for every statistic that
 * counts visitors: the analytics plugin and the search log. It only reads
 * headers — a bot that sends a real browser's headers passes.
 */
final class BotCheck
{
    /** Generic crawler / tool markers in a user agent. */
    private const BOT = '/bot\b|bot\/|crawl|spider|slurp|scrap|fetch|preview|scan|monitor|probe|check|archiver|curl|wget|python|httpclient|http-client|java\/|go-http|okhttp|axios|node-fetch|libwww|perl|ruby|php\/|headless|phantom|puppeteer|playwright|selenium|lighthouse|pagespeed|gtmetrix|pingdom|uptime|statuscake|facebookexternalhit|embedly|whatsapp|telegram|discord|slack|skype|feed|rss|validator|mediapartners|adsbot|ia_archiver/i';

    /** A bot's user agent, no `Accept-Language` (every browser sends it), or a prefetch. */
    public static function isAutomated(ServerRequestInterface $request): bool
    {
        return self::isBot($request->getHeaderLine('User-Agent'))
            || $request->getHeaderLine('Accept-Language') === ''
            || self::isPrefetch([$request->getHeaderLine('Sec-Purpose'), $request->getHeaderLine('Purpose'),
                $request->getHeaderLine('X-Moz'), $request->getHeaderLine('X-Purpose')]);
    }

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
}
