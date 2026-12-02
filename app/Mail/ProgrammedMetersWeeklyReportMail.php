<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ProgrammedMetersWeeklyReportMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param array<string, string> $types  type key => column label, e.g. ['map' => 'MAP']
     * @param array<int, array{week: string, range: string, counts: array<string, int>, total: int}> $weeks
     * @param array<string, int> $totals  type key => month total, plus 'total'
     */
    public function __construct(
        public string $monthLabel,
        public array $types,
        public array $weeks,
        public array $totals,
        public string $filePath,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Weekly Meter Programming Report - ' . $this->monthLabel . ' (' . number_format($this->totals['total']) . ' meters)',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'email.programmed_meters_weekly_report',
            with: [
                'monthLabel' => $this->monthLabel,
                'types'      => $this->types,
                'weeks'      => $this->weeks,
                'totals'     => $this->totals,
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
