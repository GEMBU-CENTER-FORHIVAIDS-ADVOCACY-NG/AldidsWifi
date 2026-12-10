<?php

namespace App\Services;

use App\Mail\EmailOtpMail;
use App\Models\EmailOtpCode;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Six-digit email verification codes (hashed at rest, 10-minute
 * expiry, max 5 attempts). Sending never throws: a mail outage
 * must not break registration — the user can resend from the
 * verification page once mail is back.
 */
class EmailOtpService
{
    public const EXPIRY_MINUTES = 10;

    public const MAX_ATTEMPTS = 5;

    public function send(User $user): void
    {
        EmailOtpCode::query()
            ->where('user_id', $user->id)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        EmailOtpCode::create([
            'user_id' => $user->id,
            'code_hash' => hash('sha256', $code),
            'attempts' => 0,
            'expires_at' => now()->addMinutes(self::EXPIRY_MINUTES),
        ]);

        try {
            Mail::to($user->email)->send(new EmailOtpMail($code, $user->name));
        } catch (\Throwable $e) {
            Log::warning('Email OTP send failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return array{ok: bool, error: ?string}
     */
    public function verify(User $user, string $code): array
    {
        $otp = EmailOtpCode::query()
            ->where('user_id', $user->id)
            ->whereNull('consumed_at')
            ->latest('id')
            ->first();

        if ($otp === null) {
            return ['ok' => false, 'error' => 'No verification code was requested for this account. Use “Resend code” to get a new one.'];
        }

        if ($otp->expires_at === null || $otp->expires_at->isPast()) {
            return ['ok' => false, 'error' => 'This code has expired. Use “Resend code” to get a new one.'];
        }

        if ($otp->attempts >= self::MAX_ATTEMPTS) {
            return ['ok' => false, 'error' => 'Too many incorrect attempts. Use “Resend code” to get a new code.'];
        }

        if (! hash_equals($otp->code_hash, hash('sha256', trim($code)))) {
            $otp->increment('attempts');

            $remaining = self::MAX_ATTEMPTS - $otp->fresh()->attempts;

            return ['ok' => false, 'error' => 'Invalid code.'.($remaining > 0 ? " {$remaining} attempt(s) remaining." : ' This code is now locked — use “Resend code”.')];
        }

        $otp->update(['consumed_at' => now()]);
        $user->forceFill(['email_verified_at' => now()])->save();
        event(new Verified($user));

        return ['ok' => true, 'error' => null];
    }
}
