<?php

declare(strict_types=1);

namespace Station0\Plugin\Redirects;

/**
 * Inline SVG for the 404 log: the daily trend (stacked bars) and per-path
 * sparklines. Server-rendered, no script; colors come from the admin's CSS
 * variables, labels are escaped. Output is safe to print `|raw`.
 */
final class Charts
{
    /**
     * Stacked bars: `open` (still unanswered) over `closed` (answered since,
     * ignored or cleared), one per day, with a `<title>` tooltip each.
     *
     * @param list<array{day: string, open: int, closed: int, new: int}> $trend
     * @param array{open: string, closed: string, new: string} $labels  `{n}` placeholders
     * @return string '' when no day has a count
     */
    public static function trend(array $trend, array $labels, int $width = 760, int $height = 140): string
    {
        $n = count($trend);
        // No counts at all: '' so the page can say there is no history yet.
        if ($n === 0 || array_sum(array_map(fn (array $d) => $d['open'] + $d['closed'], $trend)) === 0) {
            return '';
        }
        $max   = max(1, ...array_map(fn (array $d) => $d['open'] + $d['closed'], $trend));
        $top   = 14;                     // room for the max label
        $base  = $height - 18;           // room for the date labels
        $plot  = $base - $top;
        $step  = $width / $n;
        $bar   = max(1.0, $step * 0.72);
        $label = (int) ceil($n / 8);     // ~8 date labels
        $out   = sprintf('<svg class="r404-trend" viewBox="0 0 %d %d" width="100%%" height="%d" role="img" preserveAspectRatio="none" aria-label="%s">',
            $width, $height, $height, self::e($labels['aria'] ?? ''));
        $out .= sprintf('<line x1="0" y1="%d" x2="%d" y2="%d" class="r404-axis"/>', $base, $width, $base);
        $out .= sprintf('<text x="0" y="10" class="r404-max">%d</text>', $max);
        foreach ($trend as $i => $d) {
            $x      = $i * $step + ($step - $bar) / 2;
            $hOpen  = $plot * $d['open'] / $max;
            $hClose = $plot * $d['closed'] / $max;
            $tip = $d['day'] . ' — ' . strtr($labels['open'], ['{n}' => (string) $d['open']])
                . ', ' . strtr($labels['closed'], ['{n}' => (string) $d['closed']])
                . ', ' . strtr($labels['new'], ['{n}' => (string) $d['new']]);
            $out .= '<g><title>' . self::e($tip) . '</title>';
            // Full-height hit area so thin days still show the tooltip.
            $out .= sprintf('<rect x="%.2f" y="%d" width="%.2f" height="%d" class="r404-hit"/>', $i * $step, $top, $step, $plot);
            if ($hClose > 0) {
                $out .= sprintf('<rect x="%.2f" y="%.2f" width="%.2f" height="%.2f" class="r404-closed"/>', $x, $base - $hClose, $bar, $hClose);
            }
            if ($hOpen > 0) {
                $out .= sprintf('<rect x="%.2f" y="%.2f" width="%.2f" height="%.2f" class="r404-open"/>', $x, $base - $hClose - $hOpen, $bar, $hOpen);
            }
            $out .= '</g>';
            if ($i % $label === 0) {
                $out .= sprintf('<text x="%.2f" y="%d" class="r404-day">%s</text>', $x, $height - 4,
                    self::e(date('j. n.', (int) strtotime($d['day']))));
            }
        }
        return $out . '</svg>';
    }

    /** A small line of daily counts with the last value dotted; '' when there is nothing to draw. */
    public static function spark(array $values, string $title = '', int $width = 64, int $height = 22): string
    {
        $n = count($values);
        if ($n < 2 || max($values) <= 0) {
            return '';
        }
        $max  = max(1, ...$values);
        $step = ($width - 3) / ($n - 1);
        $pts  = [];
        foreach (array_values($values) as $i => $v) {
            $pts[] = sprintf('%.1f,%.1f', 1 + $i * $step, $height - 2 - ($height - 4) * $v / $max);
        }
        [$lx, $ly] = explode(',', end($pts));
        return sprintf('<svg class="r404-spark" viewBox="0 0 %d %d" width="%d" height="%d" role="img" aria-label="%s"><title>%s</title>'
            . '<polyline points="%s"/><circle cx="%s" cy="%s" r="1.8"/></svg>',
            $width, $height, $width, $height, self::e($title), self::e($title), implode(' ', $pts), $lx, $ly);
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
