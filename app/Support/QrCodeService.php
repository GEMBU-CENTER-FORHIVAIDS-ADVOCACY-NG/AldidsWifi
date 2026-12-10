<?php

namespace App\Support;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * Server-side QR generation (SVG, no internet/CDN needed).
 */
class QrCodeService
{
    public function svg(string $payload, int $size = 220, ?ErrorCorrectionLevel $level = null): string
    {
        $level ??= ErrorCorrectionLevel::M();

        $renderer = new ImageRenderer(
            new RendererStyle($size, 2),
            new SvgImageBackEnd,
        );

        return (new Writer($renderer))->writeString($payload, ecLevel: $level);
    }
}
