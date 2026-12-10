<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class DailySalesReportMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array{gross: string, discounts: string, tax: string, fees: string, net: string, count: int, average_ticket: string}  $summary
     * @param  array<int, array{method: string, amount: string, fee: string, net: string, count: int}>  $byMethod
     */
    public function __construct(
        public string $teamName,
        public string $currency,
        public string $date,
        public array $summary,
        public array $byMethod,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->teamName.' sales summary '.$this->date,
        );
    }

    public function content(): Content
    {
        return new Content(
            html: 'emails.daily-sales-report',
            text: 'emails.daily-sales-report-text',
            with: [
                'teamName' => $this->teamName,
                'currency' => $this->currency,
                'date' => $this->date,
                'summary' => $this->summary,
                'byMethod' => $this->byMethod,
            ],
        );
    }
}
