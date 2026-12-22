<?php

declare(strict_types=1);

namespace Station0\Plugin\Redirects;

/**
 * The 404 log's charts on the core `Support\Charts`: the daily trend
 * (stacked bars) and per-path sparklines. Output is safe to print `|raw`.
 */
final class Charts
{
    /**
     * Stacked bars (`Support\Charts::bars()`): `open` (still unanswered)
     * over `closed` (answered since, ignored or cleared), one per day, with
     * a `<title>` tooltip each.
     *
     * @param list<array{day: string, open: int, closed: int, new: int}> $trend
     * @param array{open: string, closed: string, new: string, aria?: string, day?: string} $labels  `{n}` placeholders; `day` = date format
     * @return string '' when no day has a count
     */
    public static function trend(array $trend, array $labels, int $width = 760, int $height = 140): string
    {
        $points = [];
        foreach ($trend as $d) {
            $points[] = [
                'label' => \Station0\Support\Charts::dayLabel($d['day'], $labels['day'] ?? 'M j'),
                'tip'   => $d['day'] . ' — ' . strtr($labels['open'], ['{n}' => (string) $d['open']])
                    . ', ' . strtr($labels['closed'], ['{n}' => (string) $d['closed']])
                    . ', ' . strtr($labels['new'], ['{n}' => (string) $d['new']]),
                'parts' => [
                    ['value' => $d['closed'], 'class' => 'r404-closed'],
                    ['value' => $d['open'], 'class' => 'r404-open'],
                ],
            ];
        }
        // No counts at all: '' so the page can say there is no history yet.
        return \Station0\Support\Charts::bars($points, $labels['aria'] ?? '', $width, $height, 'r404-chart');
    }

    /** A small line of daily counts with the last value dotted; '' when there is nothing to draw. */
    public static function spark(array $values, string $title = '', int $width = 64, int $height = 22): string
    {
        return \Station0\Support\Charts::spark($values, $title, $width, $height, 'r404-spark');
    }
}
