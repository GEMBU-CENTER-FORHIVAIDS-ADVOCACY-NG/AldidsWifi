<?php

use App\Mail\EmailOtpMail;
use App\Models\EmailOtpCode;
use App\Models\User;
use App\Services\EmailOtpService;
use Illuminate\Support\Facades\Mail;

function captureOtpCode(): ?string
{
    $captured = null;
    Mail::assertSent(EmailOtpMail::class, function ($mail) use (&$captured) {
        $captured = $mail->code;

        return true;
    });

    return $captured;
}

test('registration emails a 6-digit otp and the code verifies the account', function () {
    Mail::fake();

    $this->post(route('register.store'), [
        'name' => 'Otp User',
        'email' => 'otp@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertRedirect();

    $user = User::where('email', 'otp@example.com')->first();
    expect($user)->not->toBeNull()
        ->and($user->hasVerifiedEmail())->toBeFalse();

    $code = captureOtpCode();
    expect($code)->toMatch('/^\d{6}$/');

    // Only the hash is stored.
    $row = EmailOtpCode::query()->where('user_id', $user->id)->latest('id')->first();
    expect($row->code_hash)->toBe(hash('sha256', $code))
        ->and($row->code_hash)->not->toBe($code);

    $team = $user->personalTeam();

    $this->actingAs($user)
        ->post('/email/verification-otp', ['code' => $code])
        ->assertRedirect("/{$team->slug}/dashboard?verified=1");

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue()
        ->and($row->fresh()->consumed_at)->not->toBeNull();
});

test('wrong codes increment attempts and lock after five', function () {
    Mail::fake();
    $user = User::factory()->unverified()->create();
    app(EmailOtpService::class)->send($user);
    $code = captureOtpCode();
    $wrong = $code === '000000' ? '111111' : '000000';

    $service = app(EmailOtpService::class);

    for ($i = 1; $i <= 5; $i++) {
        $result = $service->verify($user, $wrong);
        expect($result['ok'])->toBeFalse();
    }

    // Even the correct code is refused once locked.
    $locked = $service->verify($user, $code);
    expect($locked['ok'])->toBeFalse()
        ->and($locked['error'])->toContain('Too many')
        ->and($user->fresh()->hasVerifiedEmail())->toBeFalse();

    // HTTP layer surfaces the error on the code field.
    $this->actingAs($user)
        ->post('/email/verification-otp', ['code' => $wrong])
        ->assertSessionHasErrors('code');
});

test('expired codes are rejected and resend issues a fresh code', function () {
    Mail::fake();
    $user = User::factory()->unverified()->create();
    app(EmailOtpService::class)->send($user);
    $firstCode = captureOtpCode();

    EmailOtpCode::query()->where('user_id', $user->id)->update([
        'expires_at' => now()->subMinute(),
    ]);

    $expired = app(EmailOtpService::class)->verify($user, $firstCode);
    expect($expired['ok'])->toBeFalse()
        ->and($expired['error'])->toContain('expired');

    $this->actingAs($user)
        ->post(route('verification.send'))
        ->assertRedirect(route('home'));

    $secondCode = captureOtpCode();
    $row = EmailOtpCode::query()->where('user_id', $user->id)->whereNull('consumed_at')->latest('id')->first();
    expect($row)->not->toBeNull()
        ->and($row->code_hash)->toBe(hash('sha256', $secondCode));

    $previous = EmailOtpCode::query()->where('user_id', $user->id)->oldest('id')->first();
    expect($previous->consumed_at)->not->toBeNull();
});
