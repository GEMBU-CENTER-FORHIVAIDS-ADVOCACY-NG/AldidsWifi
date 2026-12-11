<?php

use App\Mail\ResetPasswordMail;
use App\Models\User;
use App\Notifications\ThemedResetPassword;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Features;

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::resetPasswords());
});

test('reset password link screen can be rendered', function () {
    $response = $this->get(route('password.request'));

    $response->assertOk();
});

test('reset password link can be requested', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ThemedResetPassword::class);
});

test('reset password screen can be rendered', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ThemedResetPassword::class, function ($notification) {
        $response = $this->get(route('password.reset', $notification->token));

        $response->assertOk();

        return true;
    });
});

test('password can be reset with valid token', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ThemedResetPassword::class, function ($notification) use ($user) {
        $response = $this->post(route('password.update'), [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('login'));

        return true;
    });
});

test('themed reset notification addresses the mailable to the user', function () {
    $user = User::factory()->create();

    $mail = (new ThemedResetPassword('test-token'))->toMail($user);

    expect($mail->hasTo($user->email))->toBeTrue();
});

test('forgot password sends the themed reset mail addressed to the user', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ThemedResetPassword::class, function ($notification) use ($user) {
        $mail = $notification->toMail($user);

        return $mail instanceof ResetPasswordMail
            && $mail->hasTo($user->email)
            && $mail->hasSubject('Reset your password — AldidsWifi');
    });
});

test('reset email renders with the AldidsWifi theme', function () {
    $html = (new ResetPasswordMail('test-token', 'ada@example.com'))->render();

    expect($html)->toContain('#a8872a')
        ->and($html)->toContain('Aldids')
        ->and($html)->toContain('Reset your password')
        ->and($html)->toContain('/reset-password/test-token');
});

test('password cannot be reset with invalid token', function () {
    $user = User::factory()->create();

    $response = $this->post(route('password.update'), [
        'token' => 'invalid-token',
        'email' => $user->email,
        'password' => 'newpassword123',
        'password_confirmation' => 'newpassword123',
    ]);

    $response->assertSessionHasErrors('email');
});
