<?php

declare(strict_types=1);

namespace Station0\Plugin\Redirects;

use Psr\Http\Message\ServerRequestInterface as Request;
use Station0\Plugin\Seo\AiBots;
use Station0\Support\BotCheck;

/**
 * Who asked for a missing address, judged from the request's headers. Only
 * the kind is stored (as counts, see Log), never the headers.
 *
 * Headers prove nothing: a bot that sends a browser's headers counts as a
 * person, and anybody can call themselves Googlebot.
 */
final class MissKind
{
    public const PEOPLE  = 'people';
    /** Says it is a search engine: an old address it still asks for is a reason for a redirect. */
    public const ENGINES = 'engines';
    public const BOTS    = 'bots';
    /** Filter only: every miss. */
    public const ALL     = 'all';

    /** What the log can be filtered by, in the order it is offered. */
    public const FILTERS = [self::PEOPLE, self::ENGINES, self::BOTS, self::ALL];

    /** Search engines by their user agent, with AiBots::SEARCH. Tools of the same companies (AdsBot, …) are bots. */
    private const SEARCH = ['Googlebot', 'bingbot', 'SeznamBot', 'DuckDuckBot', 'YandexBot', 'Applebot', 'Baiduspider', 'Qwantbot'];

    /** @param string $path the address as logged (language prefix included) */
    public static function of(Request $request, string $path): string
    {
        // First: a search engine gives no referrer, least of all the address itself.
        if (Log::isSelfReferrer($path, $request->getHeaderLine('Referer'), $request->getUri()->getHost())) {
            return self::BOTS;
        }
        // Before BotCheck, for which search engines are bots like any other.
        $ua = $request->getHeaderLine('User-Agent');
        foreach ([...self::SEARCH, ...AiBots::SEARCH] as $agent) {
            if (stripos($ua, $agent) !== false) {
                return self::ENGINES;
            }
        }
        return BotCheck::isAutomated($request) ? self::BOTS : self::PEOPLE;
    }

    /** A filter value from outside; unknown = people, the default view. */
    public static function filter(mixed $value): string
    {
        return is_string($value) && in_array($value, self::FILTERS, true) ? $value : self::PEOPLE;
    }
}
