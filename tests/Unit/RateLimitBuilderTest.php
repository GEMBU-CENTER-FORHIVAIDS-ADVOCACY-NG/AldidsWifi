<?php

use App\Support\RateLimitBuilder;

test('rate limit builder formats speeds', function () {
    $builder = new RateLimitBuilder;

    expect($builder->format(512_000))->toBe('512k')
        ->and($builder->format(5_000_000))->toBe('5M')
        ->and($builder->format(1_500_000))->toBe('1.5M')
        ->and($builder->build(1_000_000, 5_000_000))->toBe('1M/5M')
        ->and($builder->build(null, null))->toBeNull();
});

test('rate limit builder parses user input', function () {
    $builder = new RateLimitBuilder;

    expect($builder->parse('512k'))->toBe(512_000)
        ->and($builder->parse('5M'))->toBe(5_000_000)
        ->and($builder->parse('1024'))->toBe(1024)
        ->and($builder->parse('nope'))->toBeNull()
        ->and($builder->parse(''))->toBeNull();
});

test('rate limit builder converts durations to RouterOS syntax', function () {
    $builder = new RateLimitBuilder;

    expect($builder->duration(45))->toBe('45m')
        ->and($builder->duration(60))->toBe('1h')
        ->and($builder->duration(90))->toBe('1h30m')
        ->and($builder->duration(1440))->toBe('1d')
        ->and($builder->duration(10080))->toBe('1w')
        ->and($builder->duration(1560))->toBe('1d2h');
});
