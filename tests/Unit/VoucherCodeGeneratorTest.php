<?php

use App\Support\VoucherCodeGenerator;

test('voucher codes use unambiguous charset and honor prefix/length', function () {
    $generator = new VoucherCodeGenerator;

    $code = $generator->code('W-', 10);
    $suffix = substr($code, 2);

    expect($code)->toStartWith('W-')
        ->and(strlen($code))->toBe(12)
        ->and($suffix)->not->toContain('0')
        ->and($suffix)->not->toContain('O')
        ->and($suffix)->not->toContain('1')
        ->and($suffix)->not->toContain('I')
        ->and($suffix)->not->toContain('L');
});

test('voucher passwords are generated', function () {
    $generator = new VoucherCodeGenerator;

    expect(strlen($generator->password()))->toBe(6);
});
