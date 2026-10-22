<?php

namespace App\Console\Commands;

use App\Mail\RejectedMeterRequestReportMail;
use App\Models\NAC\UploadHouses;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class RejectedMeterRequest extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:rejected-meter-request
                            {--no-mail : Only generate the Excel file, do not send the email}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Export rejected (status 5) upload houses to Excel (summary + Rejected sheet) and email the business hub summary';

    private const RECIPIENTS = [
        'idris.tijani@ibedc.com',
        'basirat.akande@ibedc.com',
        'janet.dairo@ibedc.com',
        'victor.ogiogio@ibedc.com',
        'Eyinade.Wintope@ibedc.com',
        'basirat.opoola@ibedc.com',
        'grace.odejayi@ibedc.com',
        'emmanuel.adeoye@ibedc.com',
        'Waliu.Alamu@ibedc.com',
        'omoniyi.ajao@ibedc.com',
        'Oluyemisi.Adegbola@ibedc.com',
        'Olanike.Olabode@ibedc.com',
        'Olubunmi.Aina@ibedc.com',
        'Azeez.Aderibigbe@ibedc.com',
        'janet.dairo@ibedc.com',
        'Olanike.adebayo@ibedc.com',
        'surajudeen.olagunju@ibedc.com',
        'Daniel.marcus@ibedc.com',
        'Opeoluwa.adewole@ibedc.com',
        'tejumade.adediran@ibedc.com',
        'Olutoye.ogunleye@ibedc.com',
        'babatunde.bodunde@ibedc.com',
        'frank.obasogie@ibedc.com',
        'sandra.agudosi@ibedc.com',
        'Ademola.Adewumi@ibedc.com',
        'Johnson.Tinuoye@ibedc.com',
        'AllBHMs@ibedc.com',
        'AllRegionalHeads@ibedc.com'
    ];

    private const STATUS_REJECTED = 5;

    private const DETAIL_HEADERS = [
        'A' => '#', 'B' => 'ID', 'C' => 'Tracking ID', 'D' => 'Account No', 'E' => 'Customer Name', 'F' => 'MAP ID',
        'G' => 'Region', 'H' => 'Business Hub', 'I' => 'Service Center', 'J' => 'Address',
        'K' => 'Status', 'L' => 'Evaluated', 'M' => 'DSS', 'N' => 'DTM Comment',
        'O' => 'Billing Comment', 'P' => 'Date Created',
    ];

    private const DETAIL_WIDTHS = [
        'A' => 6, 'B' => 10, 'C' => 18, 'D' => 18, 'E' => 26, 'F' => 18, 'G' => 14, 'H' => 20, 'I' => 20,
        'J' => 40, 'K' => 18, 'L' => 12, 'M' => 18, 'N' => 30, 'O' => 30, 'P' => 18,
    ];

    /**
     * Execute the console command.
     */
    public function handle()
    {
        ini_set('memory_limit', '1024M');

        $this->info('🚀 STARTING REJECTED METER REQUEST EXPORT ***********************');

        $rows = $this->baseQuery()->get()->each(function ($r) {
            // Region/hub casing is inconsistent in the data (e.g. "Ogun West" vs "Ogun west").
            $r->region       = $this->normalizeName($r->region);
            $r->business_hub = $this->normalizeName($r->business_hub);
        });

        $this->info('📊 Total Records Found: ' . $rows->count());

        if ($rows->isEmpty()) {
            $this->info('✅ Nothing to export. Exiting.');

            return Command::SUCCESS;
        }

        [$summary, $totals] = $this->buildSummary($rows);

        $spreadsheet = new Spreadsheet();

        $this->writeSummarySheet($spreadsheet->getActiveSheet(), $summary, $totals);

        $this->writeDetailSheet(
            $spreadsheet->createSheet(),
            'Rejected',
            'Rejected Meter Requests (Status = ' . self::STATUS_REJECTED . ')',
            $rows
        );

        $spreadsheet->setActiveSheetIndex(0);

        $dir = storage_path('app/reports/rejected_meter_request');
        File::ensureDirectoryExists($dir);

        $filePath = $dir . '/IBEDC_Rejected_Meter_Request_' . now()->format('Ymd_His') . '.xlsx';
        (new Xlsx($spreadsheet))->save($filePath);

        $spreadsheet->disconnectWorksheets();

        $this->info("💾 Excel saved: {$filePath}");
        $this->info('   Summary hubs: ' . count($summary) . ' | Rejected: ' . $rows->count());

        if ($this->option('no-mail')) {
            $this->info('📭 --no-mail set, skipping email.');

            return Command::SUCCESS;
        }

        try {
            Mail::mailer('alerts')->to(self::RECIPIENTS)
                ->send(new RejectedMeterRequestReportMail($summary, $totals, $filePath));

            $this->info('📧 Report emailed to: ' . implode(', ', self::RECIPIENTS));
        } catch (\Throwable $e) {
            $this->error('❌ Failed to send report email: ' . $e->getMessage());

            return Command::FAILURE;
        }

        $this->info('✅ REJECTED METER REQUEST EXPORT COMPLETE');

        return Command::SUCCESS;
    }

    private function baseQuery()
    {
        return UploadHouses::query()
            ->leftJoin('continue_account_creations as cac', 'upload_houses.customer_id', '=', 'cac.customer_id')
            ->leftJoin('account_creations as ac', 'cac.customer_id', '=', 'ac.id')
            ->where('upload_houses.status', self::STATUS_REJECTED)
            ->select([
                'upload_houses.id', 'upload_houses.tracking_id', 'upload_houses.account_no', 'upload_houses.house_no', 'upload_houses.full_address',
                'upload_houses.region', 'upload_houses.business_hub', 'upload_houses.service_center',
                'upload_houses.status', 'upload_houses.evaluated', 'upload_houses.lecan_link',
                'upload_houses.map_id', 'upload_houses.dss', 'upload_houses.dtm_comment',
                'upload_houses.billing_comment', 'upload_houses.created_at',
                'ac.firstname', 'ac.other_name',
            ])
            //->orderBy('upload_houses.region')
            ->orderBy('upload_houses.business_hub');
    }

    /**
     * Group records by business hub.
     */
    private function buildSummary(Collection $rows): array
    {
        $summary = $rows
            ->groupBy(fn ($r) => (string) ($r->business_hub ?? ''))
            ->map(function (Collection $group) {
                $first = $group->first();

                return [
                    'business_hub' => (string) ($first->business_hub ?? ''),
                    'total'        => $group->count(),
                ];
            })
            ->sortBy('business_hub')
            ->values()
            ->all();

        $totals = ['total' => array_sum(array_column($summary, 'total'))];

        return [$summary, $totals];
    }

    private function writeSummarySheet(Worksheet $sheet, array $summary, array $totals): void
    {
        $sheet->setTitle('Summary');
        $lastCol = 'C';

        $this->writeTitleRows($sheet, $lastCol, 'Rejected Meter Requests Summary by Business Hub — Status = ' . self::STATUS_REJECTED, $totals['total']);

        $headers = ['A' => '#', 'B' => 'Business Hub', 'C' => 'Total Rejected'];
        $this->writeHeaderRow($sheet, $headers, $lastCol);

        $row = 5;
        foreach ($summary as $i => $s) {
            $sheet->setCellValue("A{$row}", $i + 1);
            $sheet->setCellValue("B{$row}", $s['business_hub'] ?: '—');
            $sheet->setCellValue("C{$row}", $s['total']);

            $this->styleDataRow($sheet, $row, $lastCol, $i);
            $row++;
        }

        $sheet->mergeCells("A{$row}:B{$row}");
        $sheet->setCellValue("A{$row}", 'GRAND TOTAL');
        $sheet->setCellValue("C{$row}", $totals['total']);
        $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
            'font'    => ['bold' => true, 'size' => 11, 'color' => ['argb' => 'FF1A3C6E']],
            'fill'    => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFE8F0FE']],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'FF1A3C6E']]],
        ]);

        $sheet->getStyle("A5:A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("C5:C{$row}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("C5:C{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

        foreach (['A' => 6, 'B' => 26, 'C' => 16] as $col => $w) {
            $sheet->getColumnDimension($col)->setWidth($w);
        }

        $sheet->freezePane('A5');
    }

    private function writeDetailSheet(Worksheet $sheet, string $title, string $subtitle, Collection $rows): void
    {
        $sheet->setTitle($title);
        $lastCol = 'P';

        $this->writeTitleRows($sheet, $lastCol, $subtitle, $rows->count());
        $this->writeHeaderRow($sheet, self::DETAIL_HEADERS, $lastCol);

        $row = 5;
        foreach ($rows as $i => $rec) {
            $name    = trim(($rec->firstname ?? '') . ' ' . ($rec->other_name ?? ''));
            $address = trim(($rec->house_no ? $rec->house_no . ', ' : '') . ($rec->full_address ?? ''));

            $sheet->setCellValue("A{$row}", $i + 1);
            $sheet->setCellValue("B{$row}", $rec->id);
            $sheet->setCellValueExplicit("C{$row}", (string) ($rec->tracking_id ?? ''), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("D{$row}", (string) ($rec->account_no ?? ''), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->setCellValue("E{$row}", $name ?: '—');
            $sheet->setCellValueExplicit("F{$row}", (string) ($rec->map_id ?? '—'), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->setCellValue("G{$row}", $rec->region ?? '—');
            $sheet->setCellValue("H{$row}", $rec->business_hub ?? '—');
            $sheet->setCellValue("I{$row}", $rec->service_center ?? '—');
            $sheet->setCellValue("J{$row}", $address ?: '—');
            $sheet->setCellValue("K{$row}", $this->statusLabel($rec));
            $sheet->setCellValue("L{$row}", $rec->evaluated ?? '—');
            $sheet->setCellValue("M{$row}", $rec->dss ?? '—');
            $sheet->setCellValue("N{$row}", $rec->dtm_comment ?? '');
            $sheet->setCellValue("O{$row}", $rec->billing_comment ?? '');
            $sheet->setCellValue("P{$row}", $rec->created_at ? \Carbon\Carbon::parse($rec->created_at)->format('d M Y, H:i') : '');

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

    private function statusLabel($rec): string
    {
        $s         = (int) $rec->status;
        $lecanNull = empty($rec->lecan_link);
        $eval      = (string) ($rec->evaluated ?? '');

        return match (true) {
            in_array($s, [0, 1]) && $lecanNull  => 'With Customer',
            in_array($s, [0, 1]) && !$lecanNull => 'With DTM',
            $s === 2 && $eval === 'no'          => 'Regional Billing',
            $s === 2 && $eval === 'approved'    => 'Regional Head',
            $s === 2 && $eval === 'yes'         => 'With Billing',
            $s === 4                            => 'Completed',
            $s === 5                            => 'Rejected',
            default                             => 'Status ' . $s,
        };
    }
}
