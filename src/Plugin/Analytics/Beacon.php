<?php

declare(strict_types=1);

namespace Station0\Plugin\Analytics;

/**
 * The optional beacon (`collect: beacon | both`): an inline script printed
 * by `head_tags()`. It reports the page view and the time the page was
 * visible, with `fetch(…, {keepalive, credentials: 'omit'})` GETs to
 * Collector::BEACON_PATH — no cookies sent or set, no storage API, no
 * fingerprinting; nothing is sent when the browser signals GPC / DNT.
 */
final class Beacon
{
    /** Minified; `C` = {u: endpoint, v: page view id ('' = random per load), p: folder path, l: language}. */
    private const JS = '(function(C){var n=navigator,d=document;if(n.globalPrivacyControl||n.doNotTrack=="1"||!window.fetch)return;'
        . 'C.v=C.v||(Math.random().toString(16).slice(2)+"0000000000000000").slice(0,16);'
        . 'function s(q){q.v=C.v;try{fetch(C.u+"?"+new URLSearchParams(q),{keepalive:true,credentials:"omit",cache:"no-store"})}catch(e){}}'
        . 's({t:"p",p:C.p,l:C.l,r:d.referrer,w:innerWidth,q:location.search.slice(0,500)});'
        . 'var t=0,a=d.visibilityState=="visible"?Date.now():0;'
        . 'function h(){if(a){t+=Date.now()-a;a=0}if(t>999){s({t:"e",e:t});t=0}}'
        . 'd.addEventListener("visibilitychange",function(){d.visibilityState=="visible"?a=Date.now():h()});'
        . 'addEventListener("pagehide",h)})';

    /**
     * @param ?string $pv the server hit's page view id (both mode); null = the script makes one per load
     *                     (a cached copy of the page must not reuse an id)
     */
    public static function script(string $path, string $lang, ?string $pv = null): string
    {
        $config = [
            'u' => Collector::BEACON_PATH,
            'v' => $pv ?? '',
            'p' => $path,
            'l' => $lang,
        ];
        return '<script>' . self::JS . '(' . json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) . ');</script>';
    }
}
