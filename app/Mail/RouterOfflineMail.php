<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class RouterOfflineMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $teamName,
        public string $routerHost,
        public ?string $routerIdentity,
        public string $error,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '['.$this->teamName.'] Router offline: '.($this->routerIdentity ?: $this->routerHost),
        );
    }

    public function content(): Content
    {
        return new Content(
            html: 'emails.router-offline',
            text: 'emails.router-offline-text',
            with: [
                'teamName' => $this->teamName,
                'routerHost' => $this->routerHost,
                'routerIdentity' => $this->routerIdentity,
                'error' => $this->error,
                'at' => now()->toDateTimeString(),
            ],
        );
    }
}
