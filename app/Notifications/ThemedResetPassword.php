<?php

namespace App\Notifications;

use App\Mail\ResetPasswordMail;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Mail\Mailable;

/**
 * Password-reset notification rendered with the AldidsWifi themed
 * email layout instead of Laravel's default mail template. The
 * token flow (broker, expiry, throttling) is unchanged.
 */
class ThemedResetPassword extends ResetPassword
{
    public function toMail($notifiable): Mailable
    {
        // When toMail() returns a Mailable, MailChannel sends it
        // as-is without setting the recipient — so set it here.
        return (new ResetPasswordMail($this->token, $notifiable->email))
            ->subject('Reset your password — AldidsWifi')
            ->to($notifiable->email);
    }
}
