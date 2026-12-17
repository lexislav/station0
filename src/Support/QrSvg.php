<?php

declare(strict_types=1);

namespace Station0\Support;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * A QR code as inline SVG markup (bacon/bacon-qr-code, rendered on the
 * server — the secret never leaves the page for a third-party service).
 * Dark modules on a white square, so it scans in the dark admin theme too.
 */
final class QrSvg
{
    public static function render(string $text, int $size = 200, string $label = ''): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle($size, 2), new SvgImageBackEnd()));
        $svg = $writer->writeString($text, Encoder::DEFAULT_BYTE_MODE_ENCODING, ErrorCorrectionLevel::M());
        $svg = (string) preg_replace('/^<\?xml[^>]*\?>\s*/', '', $svg);
        $attrs = 'role="img" class="qr-code"' . ($label !== '' ? ' aria-label="' . htmlspecialchars($label, ENT_QUOTES) . '"' : '');
        return (string) preg_replace('/^<svg /', '<svg ' . $attrs . ' ', $svg, 1);
    }
}
