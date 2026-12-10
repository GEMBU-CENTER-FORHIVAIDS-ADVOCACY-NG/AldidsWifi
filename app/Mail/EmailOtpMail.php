<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class EmailOtpMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $code,
        public string $userName,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Your AldidsWifi verification code: '.$this->code,
        );
    }

    public function content(): Content
    {
        return new Content(
            html: 'emails.email-otp',
            text: 'emails.email-otp-text',
            with: [
                'code' => $this->code,
                'userName' => $this->userName,
            ],
        );
    }
}
