<?php

use App\Enums\QrMode;
use App\Models\Plan;
use App\Models\Voucher;
use App\Support\QrPayloadBuilder;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Renderer\Image\ImagickImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Zxing\QrReader;

/**
 * Automated QR content verification: renders the same payloads the
 * print pipeline encodes to PNG and decodes them back. (On-device
 * camera scanning still needs real phones.)
 */
function decodeQrPng(string $payload): string
{
    // Render at a few sizes until the decoder locks on (raster
    // scaling can blur module edges at unlucky sizes).
    foreach ([1600, 2400, 1200] as $size) {
        $path = tempnam(sys_get_temp_dir(), 'qr-').'.png';
        $renderer = new ImageRenderer(new RendererStyle($size, 64), new ImagickImageBackEnd);
        (new Writer($renderer))->writeFile($payload, $path, ecLevel: ErrorCorrectionLevel::H());

        try {
            $decoded = (new QrReader($path, QrReader::SOURCE_TYPE_FILE))->text();
            if (is_string($decoded) && $decoded !== '') {
                return $decoded;
            }
        } finally {
            @unlink($path);
        }
    }

    return '';
}

test('auto-login, plain-code and wifi QR payloads decode to the exact strings', function () {
    [$team] = tenantWithUser();
    $plan = Plan::factory()->for($team)->create();
    $voucher = Voucher::factory()->for($team)->for($plan)->withPassword()->create([
        'code' => 'DECODE001',
    ]);

    $builder = app(QrPayloadBuilder::class);

    $autoLogin = $builder->build(QrMode::AutoLogin, $voucher, 'http://hotspot.test', 'ShopWiFi', 'http://portal.test');
    expect(decodeQrPng($autoLogin))->toBe($autoLogin)
        ->and($autoLogin)->toContain('username=DECODE001');

    $plain = $builder->build(QrMode::PlainCode, $voucher, 'http://hotspot.test', 'ShopWiFi', 'http://portal.test');
    expect(decodeQrPng($plain))->toBe($plain);

    $wifi = $builder->build(QrMode::WifiJoin, $voucher, 'http://hotspot.test', 'ShopWiFi', 'http://portal.test');
    expect(decodeQrPng($wifi))->toBe($wifi)
        ->and($wifi)->toStartWith('WIFI:T:nopass;S:ShopWiFi;;');
});
