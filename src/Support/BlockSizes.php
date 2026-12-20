<?php

declare(strict_types=1);

namespace Station0\Support;

/**
 * Image `sizes` for blocks (Twig `block_sizes()`, 0.60): at top level the
 * template's own value for the block's `size`; inside a Layout column a
 * value scaled to the column's width.
 *
 * Config `blocks` describes the site's CSS (it must agree with it):
 *   contentWidth  width of a Layout block on wide screens (px, 1040)
 *   gap           gap between the columns (px, 32)
 *   stackBelow    below this window width the columns stack (px, 720)
 *   edge          window padding around the content (px, 48 = 3rem)
 * A designer whose grid differs passes their own `sizes` instead.
 */
final class BlockSizes
{
    public const DEFAULTS = ['contentWidth' => 1040, 'gap' => 32, 'stackBelow' => 720, 'edge' => 48];

    /** @param array{contentWidth: int, gap: int, stackBelow: int, edge: int} $config */
    public function __construct(private readonly array $config = self::DEFAULTS) {}

    /** @param array<string, mixed> $config the site config (key `blocks`) */
    public static function fromConfig(array $config): self
    {
        $raw = is_array($config['blocks'] ?? null) ? $config['blocks'] : [];
        $out = self::DEFAULTS;
        foreach (self::DEFAULTS as $key => $default) {
            if (isset($raw[$key]) && is_numeric($raw[$key]) && (int) $raw[$key] >= 0) {
                $out[$key] = (int) $raw[$key];
            }
        }
        return new self($out);
    }

    /** Pixel width of column $index (0-based) of $layout on a wide screen. */
    public function columnWidth(string $layout, int $index): int
    {
        $d    = Layout::describe($layout);
        $frac = $d['fractions'][$index] ?? $d['fractions'][0];
        return (int) round(($this->config['contentWidth'] - $this->config['gap'] * ($d['count'] - 1)) * $frac);
    }

    /**
     * `sizes` for a block in column $index of $layout:
     * `(min-width: 1088px) 336px, (min-width: 720px) calc(33.33vw - 37px), calc(100vw - 48px)`.
     */
    public function column(string $layout, int $index): string
    {
        $d     = Layout::describe($layout);
        $frac  = $d['fractions'][$index] ?? $d['fractions'][0];
        $c     = $this->config;
        $wide  = $c['contentWidth'] + $c['edge'];
        $minus = (int) round(($c['edge'] + $c['gap'] * ($d['count'] - 1)) * $frac);
        $vw    = rtrim(rtrim(number_format($frac * 100, 2, '.', ''), '0'), '.');
        return sprintf(
            '(min-width: %dpx) %dpx, (min-width: %dpx) calc(%svw - %dpx), calc(100vw - %dpx)',
            $wide,
            $this->columnWidth($layout, $index),
            $c['stackBelow'],
            $vw,
            $minus,
            $c['edge'],
        );
    }

    /**
     * Twig `block_sizes(sizes, default)`: $container = the template's
     * `container` (null at top level), $size = the block's `size`.
     * Top level: a string as it is; a map ⇒ map[size], else map[default],
     * else $default itself. In a column: column().
     *
     * @param array<string, mixed>|null $container
     */
    public function of(?array $container, mixed $sizes, mixed $size, ?string $default = null): string
    {
        if (is_array($container) && ($container['type'] ?? null) === BodyBlocks::COLUMNS) {
            return $this->column((string) ($container['layout'] ?? ''), max(0, (int) ($container['column'] ?? 1) - 1));
        }
        if (!is_array($sizes)) {
            return is_scalar($sizes) ? (string) $sizes : (string) $default;
        }
        $key = is_scalar($size) ? (string) $size : '';
        if ($key !== '' && isset($sizes[$key]) && is_scalar($sizes[$key])) {
            return (string) $sizes[$key];
        }
        if ($default !== null && isset($sizes[$default]) && is_scalar($sizes[$default])) {
            return (string) $sizes[$default];
        }
        return (string) ($default ?? '');
    }
}
