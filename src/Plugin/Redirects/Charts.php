<?php

declare(strict_types=1);

namespace Station0\Plugin\Redirects;

use Station0\Support\LocalFormat;

/**
 * The 404 log's charts on the core `Support\Charts`: the daily trend
 * (stacked bars) and per-path sparklines. Output is safe to print `|raw`.
 */
final class Charts
{
    /**
     * Stacked bars (`Support\Charts::bars()`), one per day, with a `<title>`
     * tooltip each. The misses of people are at the bottom: `closed`
     * (answered since, ignored or cleared), over it `open` (still
     * unanswered); then, lighter, those of search engines and bots.
     *
     * @param list<array{day: string, open: int, closed: int, new: int, engines?: int, bots?: int}> $trend
     * @param array{open: string, closed: string, new: string, engines?: string, bots?: string, aria?: string, day?: string} $labels  `{n}` placeholders; `day` = date format
     * @param ?LocalFormat $format  tooltip dates and numbers in the admin's language
     * @return string '' when no day has a count
     */
    public static function trend(array $trend, array $labels, int $width = 760, int $height = 140, ?LocalFormat $format = null): string
    {
        $format ??= new LocalFormat();
        $points = [];
        foreach ($trend as $d) {
            $others = '';
            foreach (['engines', 'bots'] as $kind) {
                if (isset($labels[$kind]) && ($d[$kind] ?? 0) > 0) {
                    $others .= ', ' . strtr($labels[$kind], ['{n}' => $format->number($d[$kind])]);
                }
            }
            $points[] = [
                'label' => \Station0\Support\Charts::dayLabel($d['day'], $labels['day'] ?? 'M j'),
                'tip'   => $format->date($d['day']) . ' — ' . strtr($labels['open'], ['{n}' => $format->number($d['open'])])
                    . ', ' . strtr($labels['closed'], ['{n}' => $format->number($d['closed'])])
                    . ', ' . strtr($labels['new'], ['{n}' => $format->number($d['new'])]) . $others,
                'parts' => [
                    ['value' => $d['closed'], 'class' => 'r404-closed'],
                    ['value' => $d['open'], 'class' => 'r404-open'],
                    ['value' => $d['engines'] ?? 0, 'class' => 'r404-engines'],
                    ['value' => $d['bots'] ?? 0, 'class' => 'r404-bots'],
                ],
            ];
        }
        // No counts at all: '' so the page can say there is no history yet.
        return \Station0\Support\Charts::bars($points, $labels['aria'] ?? '', $width, $height, 'r404-chart', format: $format);
    }

    /** A small line of daily counts with the last value dotted; '' when there is nothing to draw. */
    public static function spark(array $values, string $title = '', int $width = 64, int $height = 22): string
    {
        return \Station0\Support\Charts::spark($values, $title, $width, $height, 'r404-spark');
    }
}
