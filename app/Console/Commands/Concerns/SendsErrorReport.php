<?php

namespace App\Console\Commands\Concerns;

use App\Models\StoreDisrepMeter;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * For commands that run hourly but email their error report only once a day on
 * Monday, Wednesday and Friday: the first run at or after 06:00 that has errors sends it.
 * The email body carries the error counts, the per-record details go in an Excel attachment.
 */
trait SendsErrorReport
{
    /**
     * Why the error report email should not be sent by this run, or null if it should.
     */
    protected function errorReportSkipReason(string $report): ?string
    {
        $now = Carbon::now();

        if (!in_array($now->dayOfWeek, [Carbon::MONDAY, Carbon::WEDNESDAY, Carbon::FRIDAY], true)) {
            return 'Error report email is only sent on Monday, Wednesday and Friday — skipping email today.';
        }

        if ($now->hour < 6) {
            return 'Error report email is sent from 6:00 — skipping email for this run.';
        }

        if (Cache::has($this->errorReportSentKey($report))) {
            return 'Error report email already sent today — skipping email for this run.';
        }

        return null;
    }

    protected function markErrorReportSent(string $report): void
    {
        Cache::put($this->errorReportSentKey($report), true, Carbon::now()->endOfDay());
    }

    private function errorReportSentKey(string $report): string
    {
        return "{$report}:error_mail_sent:" . Carbon::now()->toDateString();
    }

    /**
     * Group the failed records by error message, most frequent first.
     *
     * @return array<int, array{error_message: string, count: int}>
     */
    protected function summariseErrors(array $errorRows): array
    {
        $counts = [];
        foreach ($errorRows as $row) {
            // UBVS puts the meter/account number in brackets, drop them so the same error groups together.
            $message = preg_replace('/\s*\([^()]*\)/', '', (string) $row['error_message']);
            $message = trim(preg_replace('/\s+/', ' ', $message)) ?: 'Unknown error';
            $counts[$message] = ($counts[$message] ?? 0) + 1;
        }

        arsort($counts);

        $summary = [];
        foreach ($counts as $message => $count) {
            $summary[] = ['error_message' => (string) $message, 'count' => $count];
        }

        return $summary;
    }

    /**
     * Meters programmed per month, split into MAP and DISREP, from the first stored month to the current one.
     * Months follow Nigerian time (UTC+1), the stored timestamps are UTC.
     *
     * @return array<int, array{month: string, map: int, disrep: int}>
     */
    protected function monthlyProgrammedSummary(): array
    {
        $first = StoreDisrepMeter::min('created_at');

        if (!$first) {
            return [];
        }

        $rows = StoreDisrepMeter::whereNotNull('type')
            ->selectRaw('YEAR(DATEADD(hour, 1, created_at)) AS y, MONTH(DATEADD(hour, 1, created_at)) AS m, type, COUNT(DISTINCT meter_no) AS total')
            ->groupByRaw('YEAR(DATEADD(hour, 1, created_at)), MONTH(DATEADD(hour, 1, created_at)), type')
            ->get();

        $counts = [];
        foreach ($rows as $row) {
            $counts[sprintf('%04d-%02d', $row->y, $row->m)][$row->type] = (int) $row->total;
        }

        $summary = [];
        $end = Carbon::now('Africa/Lagos')->startOfMonth();
        for ($month = Carbon::parse($first, 'UTC')->setTimezone('Africa/Lagos')->startOfMonth(); $month->lte($end); $month->addMonth()) {
            $typed = $counts[$month->format('Y-m')] ?? [];
            $summary[] = [
                'month' => $month->format('F Y'),
                'map' => $typed['map'] ?? 0,
                'disrep' => $typed['disrep'] ?? 0,
            ];
        }

        return $summary;
    }

    /**
     * Write the failed records to an Excel file and return its path.
     *
     * @param array<string, int> $columns Column header => width. A leading "#" column is added.
     * @param array<int, array<int, mixed>> $rows One list of values per record, in $columns order.
     */
    protected function exportErrorRows(string $title, array $columns, array $rows, string $folder, string $filePrefix): string
    {
        $columns = ['#' => 6] + $columns;
        $lastCol = Coordinate::stringFromColumnIndex(count($columns));

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Error Details');

        $sheet->mergeCells("A1:{$lastCol}1");
        $sheet->setCellValue('A1', $title);
        $sheet->getStyle('A1')->applyFromArray([
            'font'      => ['bold' => true, 'size' => 16, 'color' => ['argb' => 'FFFFFFFF'], 'name' => 'Calibri'],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFC0392B']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(38);

        $sheet->mergeCells("A2:{$lastCol}2");
        $sheet->setCellValue('A2', 'Generated: ' . now()->format('d M Y, H:i') . '    |    Total Errors: ' . number_format(count($rows)));
        $sheet->getStyle('A2')->applyFromArray([
            'font'      => ['italic' => true, 'size' => 9, 'color' => ['argb' => 'FFC0392B']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFFDECEA']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(2)->setRowHeight(18);

        $colIndex = 1;
        foreach ($columns as $label => $width) {
            $col = Coordinate::stringFromColumnIndex($colIndex++);
            $sheet->setCellValue("{$col}3", $label);
            $sheet->getColumnDimension($col)->setWidth($width);
        }
        $sheet->getStyle("A3:{$lastCol}3")->applyFromArray([
            'font'      => ['bold' => true, 'size' => 10, 'color' => ['argb' => 'FFFFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF343A40']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
            'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'FF555555']]],
        ]);
        $sheet->getRowDimension(3)->setRowHeight(20);

        $row = 4;
        foreach (array_values($rows) as $i => $values) {
            $sheet->setCellValue("A{$row}", $i + 1);

            // Meter and account numbers must stay text, so every value is written as a string.
            foreach (array_values($values) as $j => $value) {
                $col = Coordinate::stringFromColumnIndex($j + 2);
                $sheet->setCellValueExplicit("{$col}{$row}", trim((string) $value) ?: 'N/A', DataType::TYPE_STRING);
            }

            $style = [
                'font'      => ['size' => 10],
                'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
                'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'FFDDDDDD']]],
            ];
            if ($i % 2 === 1) {
                $style['fill'] = ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFF9F9F9']];
            }
            $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray($style);
            $row++;
        }

        if ($row > 4) {
            $sheet->getStyle('A4:A' . ($row - 1))->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->setAutoFilter("A3:{$lastCol}" . ($row - 1));
        }

        $sheet->freezePane('A4');

        $dir = storage_path("app/reports/{$folder}");
        File::ensureDirectoryExists($dir);

        $filePath = "{$dir}/{$filePrefix}_" . now()->format('Ymd_His') . '.xlsx';
        (new Xlsx($spreadsheet))->save($filePath);

        $spreadsheet->disconnectWorksheets();

        return $filePath;
    }
}
