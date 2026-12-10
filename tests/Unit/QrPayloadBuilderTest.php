<?php

use App\Enums\QrMode;
use App\Models\Voucher;
use App\Support\QrCodeService;
use App\Support\QrPayloadBuilder;

function qrVoucher(): Voucher
{
    return new Voucher(['code' => 'ABC123', 'password' => 'pw123']);
}

test('auto-login QR payload encodes username and password', function () {
    $payload = (new QrPayloadBuilder)->autoLogin(qrVoucher(), 'http://hotspot.test/');

    expect($payload)->toBe('http://hotspot.test/login?username=ABC123&password=pw123');
});

test('plain code payload uses code and password', function () {
    expect((new QrPayloadBuilder)->plainCode(qrVoucher()))->toBe('ABC123:pw123');

    $voucher = new Voucher(['code' => 'XYZ789']);
    expect((new QrPayloadBuilder)->plainCode($voucher))->toBe('XYZ789');
});

test('wifi join payload escapes special characters', function () {
    $payload = (new QrPayloadBuilder)->wifiJoin('My;WiFi:Net');

    expect($payload)->toBe('WIFI:T:nopass;S:My\;WiFi\:Net;;');
});

test('qr mode builder dispatches', function () {
    $builder = new QrPayloadBuilder;

    expect($builder->build(QrMode::PortalLink, qrVoucher(), 'http://h.test', 'SSID', 'http://app.test/p/x'))
        ->toBe('http://app.test/p/x');
});

test('qr service generates svg', function () {
    $svg = (new QrCodeService)->svg('http://hotspot.test/login?username=ABC123');

    expect($svg)->toContain('<svg');
});
