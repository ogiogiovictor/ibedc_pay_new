<?php

namespace App\Console\Commands;

use App\Enums\RoleEnum;
use App\Mail\PendingDTMValidationReportMail;
use App\Models\NAC\UploadHouses;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class PendingDTMValidation extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:pending-dtm-validation
                            {--no-mail : Only generate the Excel file, do not send the email}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Export upload houses pending DTM validation (LECAN uploaded, no MAP ID, no account number) to Excel business hub by business hub and email the count pending per DTM';

    private const RECIPIENTS = [
        'Eyinade.Wintope@ibedc.com',
        'victor.ogiogio@ibedc.com',
        'sandra.agudosi@ibedc.com',
        'Abayomi.Odunaiya@ibedc.com',
        'AllBHMs@ibedc.com',
        'AllRegionalHeads@ibedc.com',
        'Basirat.Opoola@ibedc.com',
        'frank.obasogie@ibedc.com',
        'Efosa.Okunmwendia@ibedc.com',
        'Ademola.Adewumi@ibedc.com',
        'Johnson.Tinuoye@ibedc.com',
        'babatunde.bodunde@ibedc.com',
        'adetola.abudu@ibedc.com',
        'opscomplianceteam@ibedc.com'
    ];

    private const NO_DTM = 'No DTM assigned';

    private const DETAIL_HEADERS = [
        'A' => '#', 'B' => 'Tracking ID', 'C' => 'Customer Name', 'D' => 'Region', 'E' => 'Business Hub',
        'F' => 'Service Center', 'G' => 'Address', 'H' => 'DSS', 'I' => 'Status', 'J' => 'DTM',
        'K' => 'DTM Email', 'L' => 'DTM Phone', 'M' => 'DTM Comment', 'N' => 'Billing Comment',
        'O' => 'Suspected Account', 'P' => 'MAP ID', 'Q' => 'Paid For Meter', 'R' => 'Date Created',
    ];

    private const DETAIL_WIDTHS = [
        'A' => 6, 'B' => 18, 'C' => 26, 'D' => 14, 'E' => 20, 'F' => 20, 'G' => 40,
        'H' => 26, 'I' => 18, 'J' => 28, 'K' => 32, 'L' => 16, 'M' => 30, 'N' => 30,
        'O' => 20, 'P' => 18, 'Q' => 16, 'R' => 18,
    ];

    /**
     * Execute the console command.
     */
    public function handle()
    {
        ini_set('memory_limit', '1024M');

        $this->info('🚀 STARTING PENDING DTM VALIDATION EXPORT ***********************');

        $dtms = $this->dtmsByServiceCenter();

        $rows = $this->baseQuery()->get()->each(function ($r) use ($dtms) {
            // Region/hub casing is inconsistent in the data (e.g. "Ogun West" vs "Ogun west").
            $r->region         = $this->normalizeName($r->region);
            $r->business_hub   = $this->normalizeName($r->business_hub);
            $r->service_center = $this->normalizeName($r->service_center);

            $dtm = $dtms[$this->dtmKey($r->business_hub, $r->service_center)] ?? null;

            $r->dtm_name  = $dtm['name'] ?? self::NO_DTM;
            $r->dtm_email = $dtm['email'] ?? '';
            $r->dtm_phone = $dtm['phone'] ?? '';
        });

        $this->info('📊 Total Records Found: ' . $rows->count());

        if ($rows->isEmpty()) {
            $this->info('✅ Nothing to export. Exiting.');

            return Command::SUCCESS;
        }

        $summary = $this->buildSummary($rows);
        $total   = $rows->count();

        $spreadsheet = new Spreadsheet();

        $this->writeSummarySheet($spreadsheet->getActiveSheet(), $summary, $total);

        $hubs = $rows->groupBy('business_hub')->sortKeys();
        foreach ($hubs as $hub => $hubRows) {
            $hub = $hub ?: 'No Business Hub';

            $this->writeDetailSheet(
                $spreadsheet->createSheet(),
                $this->sheetTitle($hub),
                "Pending DTM Validation — {$hub} Business Hub (LECAN uploaded, MAP ID and Account No. not assigned)",
                $hubRows->sortBy('service_center')->values()
            );
        }

        $spreadsheet->setActiveSheetIndex(0);

        $dir = storage_path('app/reports/pending_dtm_validation');
        File::ensureDirectoryExists($dir);

        $filePath = $dir . '/IBEDC_Pending_DTM_Validation_' . now()->format('Ymd_His') . '.xlsx';
        (new Xlsx($spreadsheet))->save($filePath);

        $spreadsheet->disconnectWorksheets();

        $this->info("💾 Excel saved: {$filePath}");
        $this->info('   DTM summary rows: ' . count($summary) . ' | Business hub sheets: ' . $hubs->count());

        if ($this->option('no-mail')) {
            $this->info('📭 --no-mail set, skipping email.');

            return Command::SUCCESS;
        }

        try {
            Mail::mailer('alerts')->to(self::RECIPIENTS)
                ->send(new PendingDTMValidationReportMail($summary, $total, $filePath));

            $this->info('📧 Report emailed to: ' . implode(', ', self::RECIPIENTS));
        } catch (\Throwable $e) {
            $this->error('❌ Failed to send report email: ' . $e->getMessage());

            return Command::FAILURE;
        }

        $this->info('✅ PENDING DTM VALIDATION EXPORT COMPLETE');

        return Command::SUCCESS;
    }

    private function baseQuery()
    {
        return UploadHouses::query()
            ->leftJoin('account_creations as ac', 'upload_houses.customer_id', '=', 'ac.id')
            ->whereNull('upload_houses.map_id')
            ->whereNotNull('upload_houses.lecan_link')
            ->whereNull('upload_houses.account_no')
            ->where('upload_houses.picture', '!=', '0')
            ->select([
                'upload_houses.tracking_id', 'upload_houses.house_no', 'upload_houses.full_address',
                'upload_houses.region', 'upload_houses.business_hub', 'upload_houses.service_center',
                'upload_houses.status', 'upload_houses.evaluated', 'upload_houses.dss',
                'upload_houses.dtm_comment', 'upload_houses.billing_comment', 'upload_houses.suspected_account',
                'upload_houses.map_id', 'upload_houses.paid_for_meter', 'upload_houses.created_at',
                'ac.firstname', 'ac.other_name',
            ])
            ->orderBy('upload_houses.business_hub')
            ->orderBy('upload_houses.service_center');
    }

    /**
     * DTM users keyed by business hub + service center, the same scope a DTM sees in the portal.
     * Where more than one DTM shares a service center their details are combined.
     */
    private function dtmsByServiceCenter(): array
    {
        return User::query()
            ->where('authority', RoleEnum::dtm()->value)
            ->get(['name', 'email', 'phone', 'business_hub', 'sc'])
            ->filter(fn ($u) => trim((string) $u->business_hub) !== '' && trim((string) $u->sc) !== '')
            ->groupBy(fn ($u) => $this->dtmKey($u->business_hub, $u->sc))
            ->map(fn (Collection $group) => [
                'name'  => $group->pluck('name')->map(fn ($v) => trim((string) $v))->filter()->unique()->implode(' / '),
                'email' => $group->pluck('email')->map(fn ($v) => trim((string) $v))->filter()->unique()->implode(' / '),
                'phone' => $group->pluck('phone')->map(fn ($v) => trim((string) $v))->filter()->unique()->implode(' / '),
            ])
            ->all();
    }

    /**
     * Count pending records per DTM (business hub + service center).
     */
    private function buildSummary(Collection $rows): array
    {
        return $rows
            ->groupBy(fn ($r) => $this->dtmKey($r->business_hub, $r->service_center))
            ->map(function (Collection $group) {
                $first = $group->first();

                return [
                    'business_hub'   => (string) $first->business_hub,
                    'service_center' => (string) $first->service_center,
                    'dtm_name'       => (string) $first->dtm_name,
                    'dtm_email'      => (string) $first->dtm_email,
                    'dtm_phone'      => (string) $first->dtm_phone,
                    'pending'        => $group->count(),
                ];
            })
            ->sortBy([['business_hub', 'asc'], ['service_center', 'asc']])
            ->values()
            ->all();
    }

    private function writeSummarySheet(Worksheet $sheet, array $summary, int $total): void
    {
        $sheet->setTitle('Summary');
        $lastCol = 'G';

        $this->writeTitleRows($sheet, $lastCol, 'Pending DTM Validation Summary by DTM — LECAN uploaded, MAP ID and Account No. not assigned', $total);

        $headers = [
            'A' => '#', 'B' => 'Business Hub', 'C' => 'Service Center', 'D' => 'DTM',
            'E' => 'DTM Email', 'F' => 'DTM Phone', 'G' => 'Pending',
        ];
        $this->writeHeaderRow($sheet, $headers, $lastCol);

        $row = 5;
        foreach ($summary as $i => $s) {
            $sheet->setCellValue("A{$row}", $i + 1);
            $sheet->setCellValue("B{$row}", $s['business_hub'] ?: '—');
            $sheet->setCellValue("C{$row}", $s['service_center'] ?: '—');
            $sheet->setCellValue("D{$row}", $s['dtm_name']);
            $sheet->setCellValue("E{$row}", $s['dtm_email']);
            $sheet->setCellValueExplicit("F{$row}", $s['dtm_phone'], DataType::TYPE_STRING);
            $sheet->setCellValue("G{$row}", $s['pending']);

            $this->styleDataRow($sheet, $row, $lastCol, $i);
            $row++;
        }

        $sheet->mergeCells("A{$row}:F{$row}");
        $sheet->setCellValue("A{$row}", 'GRAND TOTAL');
        $sheet->setCellValue("G{$row}", $total);
        $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
            'font'    => ['bold' => true, 'size' => 11, 'color' => ['argb' => 'FF1A3C6E']],
            'fill'    => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFE8F0FE']],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'FF1A3C6E']]],
        ]);

        $sheet->getStyle("A5:A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("G5:G{$row}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("G5:G{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

        foreach (['A' => 6, 'B' => 22, 'C' => 24, 'D' => 32, 'E' => 34, 'F' => 18, 'G' => 12] as $col => $w) {
            $sheet->getColumnDimension($col)->setWidth($w);
        }

        $sheet->setAutoFilter("A4:{$lastCol}" . ($row - 1));
        $sheet->freezePane('A5');
    }

    private function writeDetailSheet(Worksheet $sheet, string $title, string $subtitle, Collection $rows): void
    {
        $sheet->setTitle($title);
        $lastCol = 'R';

        $this->writeTitleRows($sheet, $lastCol, $subtitle, $rows->count());
        $this->writeHeaderRow($sheet, self::DETAIL_HEADERS, $lastCol);

        $row = 5;
        foreach ($rows as $i => $rec) {
            $name    = trim(($rec->firstname ?? '') . ' ' . ($rec->other_name ?? ''));
            $address = trim(($rec->house_no ? $rec->house_no . ', ' : '') . ($rec->full_address ?? ''));

            $sheet->setCellValue("A{$row}", $i + 1);
            $sheet->setCellValueExplicit("B{$row}", (string) ($rec->tracking_id ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValue("C{$row}", $name ?: '—');
            $sheet->setCellValue("D{$row}", $rec->region ?: '—');
            $sheet->setCellValue("E{$row}", $rec->business_hub ?: '—');
            $sheet->setCellValue("F{$row}", $rec->service_center ?: '—');
            $sheet->setCellValue("G{$row}", $address ?: '—');
            $sheet->setCellValueExplicit("H{$row}", (string) ($rec->dss ?? '—'), DataType::TYPE_STRING);
            $sheet->setCellValue("I{$row}", $this->statusLabel($rec));
            $sheet->setCellValue("J{$row}", $rec->dtm_name);
            $sheet->setCellValue("K{$row}", $rec->dtm_email);
            $sheet->setCellValueExplicit("L{$row}", (string) $rec->dtm_phone, DataType::TYPE_STRING);
            $sheet->setCellValue("M{$row}", $rec->dtm_comment ?? '');
            $sheet->setCellValue("N{$row}", $rec->billing_comment ?? '');
            $sheet->setCellValueExplicit("O{$row}", (string) ($rec->suspected_account ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("P{$row}", (string) ($rec->map_id ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValue("Q{$row}", $rec->paid_for_meter ?? '');
            $sheet->setCellValue("R{$row}", $rec->created_at ? \Carbon\Carbon::parse($rec->created_at)->format('d M Y, H:i') : '');

            $this->styleDataRow($sheet, $row, $lastCol, $i);
            $row++;
        }

        if ($rows->isNotEmpty()) {
            $sheet->getStyle("A5:A" . ($row - 1))->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->setAutoFilter("A4:{$lastCol}" . ($row - 1));
        }

        foreach (self::DETAIL_WIDTHS as $col => $w) {
            $sheet->getColumnDimension($col)->setWidth($w);
        }

        $sheet->freezePane('A5');
    }

    private function writeTitleRows(Worksheet $sheet, string $lastCol, string $subtitle, int $total): void
    {
        $sheet->mergeCells("A1:{$lastCol}1");
        $sheet->setCellValue('A1', 'IBEDC — Ibadan Electricity Distribution Company');
        $sheet->getStyle('A1')->applyFromArray([
            'font'      => ['bold' => true, 'size' => 16, 'color' => ['argb' => 'FFFFFFFF'], 'name' => 'Calibri'],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF1A3C6E']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(38);

        $sheet->mergeCells("A2:{$lastCol}2");
        $sheet->setCellValue('A2', $subtitle);
        $sheet->getStyle('A2')->applyFromArray([
            'font'      => ['bold' => true, 'size' => 11, 'color' => ['argb' => 'FFFFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF2E5FA3']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(2)->setRowHeight(22);

        $sheet->mergeCells("A3:{$lastCol}3");
        $sheet->setCellValue('A3', 'Generated: ' . now()->format('d M Y, H:i') . '    |    Total Records: ' . number_format($total));
        $sheet->getStyle('A3')->applyFromArray([
            'font'      => ['italic' => true, 'size' => 9, 'color' => ['argb' => 'FF2E5FA3']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFE8F0FE']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(3)->setRowHeight(18);
    }

    private function writeHeaderRow(Worksheet $sheet, array $headers, string $lastCol): void
    {
        foreach ($headers as $col => $label) {
            $sheet->setCellValue("{$col}4", $label);
        }

        $sheet->getStyle("A4:{$lastCol}4")->applyFromArray([
            'font'      => ['bold' => true, 'size' => 10, 'color' => ['argb' => 'FFFFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF343A40']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
            'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'FF555555']]],
        ]);
        $sheet->getRowDimension(4)->setRowHeight(20);
    }

    private function styleDataRow(Worksheet $sheet, int $row, string $lastCol, int $index): void
    {
        $style = [
            'font'      => ['size' => 10],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
            'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'FFDDDDDD']]],
        ];

        if ($index % 2 === 1) {
            $style['fill'] = ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFF5F8FC']];
        }

        $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray($style);
    }

    private function normalizeName(?string $value): string
    {
        $value = preg_replace('/\s+/', ' ', trim((string) $value));

        return ucwords(strtolower($value), " -");
    }

    private function dtmKey(?string $businessHub, ?string $serviceCenter): string
    {
        return strtolower($this->normalizeName($businessHub) . '|' . $this->normalizeName($serviceCenter));
    }

    /**
     * Excel sheet names are limited to 31 characters and cannot contain \ / ? * : [ ].
     */
    private function sheetTitle(string $hub): string
    {
        return mb_substr(trim(str_replace(['\\', '/', '?', '*', ':', '[', ']'], ' ', $hub)), 0, 31);
    }

    private function statusLabel($rec): string
    {
        $s    = (int) $rec->status;
        $eval = (string) ($rec->evaluated ?? '');

        return match (true) {
            in_array($s, [0, 1])             => 'With DTM',
            $s === 2 && $eval === 'no'       => 'Regional Billing',
            $s === 2 && $eval === 'approved' => 'Regional Head',
            $s === 2 && $eval === 'yes'      => 'With Billing',
            $s === 4                         => 'Completed',
            $s === 5                         => 'Rejected',
            default                          => 'Status ' . $s,
        };
    }
}
