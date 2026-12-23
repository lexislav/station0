<?php

declare(strict_types=1);

namespace Station0\Support;

/**
 * Small inline SVG charts for admin screens (plugins included): a sparkline
 * and a bar series with an optional comparison line. Server-rendered, no
 * script; colors come from CSS (the classes below, styled with the admin's
 * design tokens), labels are escaped — the output is safe to print `|raw`.
 *
 * Classes: bars = `<div class="s0-chart {class}">` holding the <svg>
 * (`.ch-bar`, `.ch-hit`, `.ch-prev` comparison polyline, `.ch-axis`) and
 * HTML labels `.ch-max`, `.ch-label` laid over it (admin.css "Charts") —
 * the svg stretches to the width (`preserveAspectRatio="none"`), so text
 * inside it would be stretched too; sparkline: `polyline` + `circle`
 * inside `.{class}`.
 */
final class Charts
{
    /**
     * A day (`2026-03-05`) under a chart, in the admin's language: $format =
     * the core string `chart_day` (`date()` format: 5. 3. / Mar 5).
     */
    public static function dayLabel(string $day, string $format = 'M j'): string
    {
        return date($format, (int) strtotime($day));
    }

    /** A small line of values with the last one dotted; '' when there is nothing to draw. */
    public static function spark(array $values, string $title = '', int $width = 64, int $height = 22, string $class = 's0-spark'): string
    {
        $values = array_values(array_map(fn ($v) => (float) $v, $values));
        $n = count($values);
        if ($n < 2 || max($values) <= 0) {
            return '';
        }
        $max  = max(1, ...$values);
        $step = ($width - 3) / ($n - 1);
        $pts  = [];
        foreach ($values as $i => $v) {
            $pts[] = sprintf('%.1f,%.1f', 1 + $i * $step, $height - 2 - ($height - 4) * $v / $max);
        }
        [$lx, $ly] = explode(',', end($pts));
        return sprintf('<svg class="%s" viewBox="0 0 %d %d" width="%d" height="%d" role="img" aria-label="%s"><title>%s</title>'
            . '<polyline points="%s"/><circle cx="%s" cy="%s" r="1.8"/></svg>',
            self::e($class), $width, $height, $width, $height, self::e($title), self::e($title), implode(' ', $pts), $lx, $ly);
    }

    /**
     * Bars, one per point, with a `<title>` tooltip each and every few
     * labels under the axis; `prev` (same length) is drawn as a line over
     * them — the comparison period (a null `prev` breaks the line). `$unit`
     * follows the scale's top value (`%`). `parts` stacks the bar from the
     * bottom up, each part a rect `.ch-bar.{class}` (its `value` is then the
     * sum of the parts) — the 404 trend's answered / open days.
     *
     * Numbers (the scale, default tooltips) follow $format — pass the container's
     * LocalFormat for the admin's language; null = plain `1234.5`.
     *
     * @param list<array{label: string, value?: int|float, tip?: string, prev?: int|float|null, parts?: list<array{value: int|float, class: string}>}> $points
     * @return string '' when every value is 0
     */
    public static function bars(array $points, string $aria = '', int $width = 760, int $height = 160, string $class = 's0-bars', string $unit = '', ?LocalFormat $format = null): string
    {
        $n = count($points);
        $values = array_map(fn (array $p) => isset($p['parts'])
            ? (float) array_sum(array_column($p['parts'], 'value'))
            : (float) $p['value'], $points);
        $prev   = array_map(fn (array $p) => isset($p['prev']) ? (float) $p['prev'] : null, $points);
        if ($n === 0 || (array_sum($values) <= 0 && array_sum(array_filter($prev)) <= 0)) {
            return '';
        }
        $max   = max(1, ...$values, ...array_map(fn ($v) => $v ?? 0.0, $prev));
        $top   = 14;
        $base  = $height - 18;
        $plot  = $base - $top;
        $step  = $width / $n;
        $bar   = max(1.0, $step * 0.72);
        $every = (int) ceil($n / 8);
        $out = sprintf('<svg viewBox="0 0 %d %d" width="100%%" height="%d" role="img" preserveAspectRatio="none" aria-label="%s">',
            $width, $height, $height, self::e($aria));
        $out .= sprintf('<line x1="0" y1="%d" x2="%d" y2="%d" class="ch-axis"/>', $base, $width, $base);
        // Text goes outside the stretched svg (HTML over it), so it keeps its shape.
        $labels = sprintf('<span class="ch-max">%s</span>', self::e(self::number($max, $format) . $unit));
        foreach ($points as $i => $p) {
            $x = $i * $step + ($step - $bar) / 2;
            $out .= '<g><title>' . self::e((string) ($p['tip'] ?? ($p['label'] . ': ' . self::number($values[$i], $format)))) . '</title>';
            $out .= sprintf('<rect x="%.2f" y="%d" width="%.2f" height="%d" class="ch-hit"/>', $i * $step, $top, $step, $plot);
            $y = (float) $base;
            foreach ($p['parts'] ?? [['value' => $values[$i], 'class' => '']] as $part) {
                $ph = $plot * (float) $part['value'] / $max;
                if ($ph > 0) {
                    $y -= $ph;
                    $out .= sprintf('<rect x="%.2f" y="%.2f" width="%.2f" height="%.2f" class="%s"/>',
                        $x, $y, $bar, $ph, self::e(trim('ch-bar ' . $part['class'])));
                }
            }
            $out .= '</g>';
            if ($i % $every === 0) {
                $labels .= sprintf('<span class="ch-label" style="left: %.2f%%">%s</span>', 100 * $x / $width, self::e($p['label']));
            }
        }
        // The comparison line breaks where a point has no previous value.
        $runs = [[]];
        foreach ($prev as $i => $v) {
            if ($v === null) {
                $runs[] = [];
                continue;
            }
            $runs[count($runs) - 1][] = sprintf('%.1f,%.1f', $i * $step + $step / 2, $base - $plot * $v / $max);
        }
        foreach ($runs as $pts) {
            if (count($pts) > 1) {
                $out .= '<polyline class="ch-prev" points="' . implode(' ', $pts) . '"/>';
            }
        }
        return sprintf('<div class="s0-chart %s" style="height: %dpx">', self::e($class), $height)
            . $out . '</svg><div class="ch-labels" aria-hidden="true">' . $labels . '</div></div>';
    }

    private static function number(float $v, ?LocalFormat $format): string
    {
        if ($format !== null) {
            return $format->number($v, $v == floor($v) ? 0 : 1);
        }
        return $v == floor($v) ? (string) (int) $v : number_format($v, 1, '.', '');
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
