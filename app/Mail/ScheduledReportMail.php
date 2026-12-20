<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ScheduledReportMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @param  array<string, mixed>  $report */
    public function __construct(
        public readonly array $report,
        public readonly string $laboratory,
        private readonly string $filename,
        private readonly string $pdfContent,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->report['title'].': '.$this->report['period']['label']);
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.reports.scheduled', with: [
            'url' => route('laboratory-reports.show', array_filter([
                'report' => $this->report['key'], 'from' => $this->report['period']['from'], 'to' => $this->report['period']['to'], 'customer_id' => $this->report['customer']['id'] ?? null,
            ])),
        ]);
    }

    /** @return array<int, Attachment> */
    public function attachments(): array
    {
        return [Attachment::fromData(fn (): string => $this->pdfContent, $this->filename)->withMime('application/pdf')];
    }
}
