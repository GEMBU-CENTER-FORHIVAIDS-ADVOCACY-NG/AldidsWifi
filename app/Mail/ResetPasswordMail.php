<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ResetPasswordMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $token,
        public string $email,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Reset your password — AldidsWifi',
        );
    }

    public function content(): Content
    {
        return new Content(
            html: 'emails.reset-password',
            text: 'emails.reset-password-text',
            with: [
                'url' => route('password.reset', [
                    'token' => $this->token,
                    'email' => $this->email,
                ]),
            ],
        );
    }
}
