<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PendingDTMValidationReportMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param array<int, array{business_hub: string, service_center: string, dtm_name: string, dtm_email: string, dtm_phone: string, pending: int}> $summary
     */
    public function __construct(
        public array $summary,
        public int $total,
        public string $filePath,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Pending DTM Validation Report - ' . now()->format('d M Y') . ' (' . number_format($this->total) . ' records)',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'email.pending_dtm_validation_report',
            with: [
                'summary' => $this->summary,
                'total'   => $this->total,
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
