<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class DisrepMetersErrorReportMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * @param array<int, array{error_message: string, count: int}> $errorSummary
     * @param array<int, array{month: string, map: int, disrep: int}> $monthlySummary
     */
    public function __construct(
        public array $errorSummary,
        public int $totalErrors,
        public string $filePath,
        public array $monthlySummary = [],
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'DISREP Meters Programming - Error Report (' . $this->totalErrors . ' failed)',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'email.disrep_meters_error_report',
            with: [
                'errorSummary' => $this->errorSummary,
                'totalErrors'  => $this->totalErrors,
                'monthlySummary' => $this->monthlySummary,
            ],
        );
    }

    public function attachments(): array
    {
        return [
            Attachment::fromPath($this->filePath)
                ->as(basename($this->filePath))
                ->withMime('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
        ];
    }
}
