<?php

use App\Mail\EmailOtpMail;
use App\Models\EmailOtpCode;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

test('sends verification notification', function () {
    Mail::fake();

    $user = User::factory()->unverified()->create();

    $this->actingAs($user)
        ->post(route('verification.send'))
        ->assertRedirect(route('home'));

    // Resend now delivers a 6-digit OTP code instead of a link.
    Mail::assertSent(EmailOtpMail::class, fn ($mail) => $mail->hasTo($user->email));
    expect(EmailOtpCode::query()->where('user_id', $user->id)->whereNull('consumed_at')->exists())->toBeTrue();
});

test('does not send verification notification if email is verified', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('verification.send'))
        ->assertRedirect('/dashboard');

    Notification::assertNothingSent();
});
