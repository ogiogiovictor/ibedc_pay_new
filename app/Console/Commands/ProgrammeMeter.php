<?php

namespace App\Console\Commands;

use App\Jobs\MeterProgrammedNotificationJob;
use App\Mail\ProgrammedMetersWeeklyReportMail;
use App\Models\NAC\UploadHouses;
use App\Models\StoreDisrepMeter;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class ProgrammeMeter extends Command
{
    /**
     *   Examples:
     *   php artisan app:programme-meter
     *   php artisan app:programme-meter 11195
     *   php artisan app:programme-meter 11195,11196,11197
     *   php artisan app:programme-meter --year=2026 --month=06
     *   php artisan app:programme-meter --weekly-report                       (current month)
     *   php artisan app:programme-meter --weekly-report --year=2026 --month=9
     *   php artisan app:programme-meter --weekly-report --no-mail
     *
     * @var string
     */
    protected $signature = 'app:programme-meter
                            {ids? : Comma separated UploadHouses IDs. Omit to process all eligible records}
                            {--year= : Restrict the default (no-ids) query to this created_at year}
                            {--month= : Restrict the default (no-ids) query to this created_at month}
                            {--weekly-report : Only build the weekly programmed-meters report (Excel + email) for --year/--month, do not programme meters}
                            {--no-mail : With --weekly-report, only generate the Excel file, do not send the email}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Fetch meter allocation/installation status from MSMS, programme the meter via UBVS, then notify MSMS';

    protected string $msmsToken = 'LIVEKEY_0XJLDYJZOQWF8UQ9XWVTH';
    protected string $ubvsToken = 'muK2zwbzuZtzwKnCQBvSBHVfu7sDOWf3x0ci4Ekbd4767537';

    protected string $fetchDetailsUrl = 'https://msms.ibedc.com/api/v2/setup/fetchdetails';
    protected string $programUrl = 'https://ubvs.ibedc.com/api/integration/preprogram_meter';
    protected string $notifyUrl = 'https://msms.ibedc.com/api/v2/setup/notify';

    protected int $totalFound = 0;
    protected int $programmed = 0;
    protected int $skipped = 0;
    protected int $failed = 0;

    // Weekly report recipients.
    private const WEEKLY_REPORT_RECIPIENTS = [
        'victor.ogiogio@ibedc.com',
    ];

    // Known store_disrep_meters.type values, in column order. A type only gets a
    // column in the weekly report if it has rows in that month.
    private const WEEKLY_REPORT_TYPES = [
        'map'    => 'MAP',
        'maf'    => 'MAF',
        'disrep' => 'DISREP',
    ];

    /**
     * Execute the console command.
     */
    public function handle()
    {
        if ($this->option('weekly-report')) {
            return $this->weeklyReport();
        }

        $this->info('🚀 STARTING PROGRAMME METER PROCESS ***********************');

        $ids = array_filter(
            array_map('trim', explode(',', (string) $this->argument('ids')))
        );

        $query = UploadHouses::with(['landlordinfo', 'account']);

        if (!empty($ids)) {
            $this->info('📌 Processing specific IDs: ' . implode(', ', $ids));

            $query->whereIn('id', $ids);
        } else {
            $this->info('📌 No IDs supplied — processing all eligible records');

            $query->whereNotNull('map_id')
                ->where('paid_for_meter', 'Yes')
                ->where('evaluated', 'Yes')
                ->whereNotNull('account_no')
                ->where('status', 4)
                ->where('programme', 'no')
                ->where('meterno', 'NULL');

            $year = $this->option('year') ?: now()->year;
            $month = $this->option('month') ?: now()->month;

            $this->info("📅 Restricting to updated_at year={$year} month={$month}");

            $query->whereYear('updated_at', $year)->whereMonth('updated_at', $month);
        }

        $this->totalFound = (clone $query)->count();
        $this->info("📊 Total Records Found: {$this->totalFound}");

        if ($this->totalFound === 0) {
            $this->info('✅ Nothing to process. Exiting.');

            return Command::SUCCESS;
        }

        $query->chunk(50, function ($houses) {
            foreach ($houses as $house) {
                $this->processHouse($house);
            }
        });

        $this->info('***********************************************************');
        $this->info("✅ PROGRAMME METER PROCESS COMPLETE");
        $this->info("   Found:      {$this->totalFound}");
        $this->info("   Programmed: {$this->programmed}");
        $this->info("   Skipped:    {$this->skipped}");
        $this->info("   Failed:     {$this->failed}");
        $this->info('***********************************************************');

        return Command::SUCCESS;
    }

    /**
     * Run the full fetch -> programme -> notify pipeline for a single record.
     */
    protected function processHouse(UploadHouses $house): void
    {
        $this->line('------------------------------------------------');
        $this->info("➡️  Processing UploadHouses ID: {$house->id} | MAP ID: {$house->map_id} | Account No: {$house->account_no}");

        try {
            $fetchResponse = Http::withToken($this->msmsToken)
                ->acceptJson()
                ->timeout(30)
                ->retry(3, 2000)
                ->post($this->fetchDetailsUrl, [
                    'map_id' => $house->map_id,
                ]);

            $fetchData = $fetchResponse->json();

            Log::info('ProgrammeMeter: MSMS fetchdetails response', [
                'upload_houses_id' => $house->id,
                'map_id' => $house->map_id,
                'status' => $fetchResponse->status(),
                'response' => $fetchData,
            ]);

            if (!$fetchResponse->successful() || !($fetchData['status'] ?? false)) {
                $this->warn("⚠️  MSMS fetchdetails FAILED for MAP ID {$house->map_id}: " . ($fetchData['message'] ?? $fetchResponse->body()));
                $this->skipped++;

                return;
            }

            $data = $fetchData['data'] ?? [];

            $trackingId = $data['TrackingID'] ?? $house->tracking_id;
            $paymentStatus = $data['PaymentInformation']['PaymentStatus'] ?? null;
            $allocationStatus = $data['AllocationInformation']['AllocationStatus'] ?? null;
            $installationStatus = $data['InstallationInformation']['InstallationStatus'] ?? null;
            $meterNo = $data['InstallationInformation']['MeterNo'] ?? null;
            $paymentAmount = $data['PaymentInformation']['AmountPaid'] ?? 0;

            $this->info('   📦 Payment Amount Before VAT: ' . $paymentAmount);

            $paymentAmount -= $paymentAmount * 0.075; // remove 7.5% VAT

            $this->line("   📄 Payment: {$paymentStatus} | Allocation: {$allocationStatus} | Installation: {$installationStatus} | Meter No: " . ($meterNo ?: 'N/A'));

            if ($paymentStatus !== 'Completed' || $allocationStatus !== 'Meter Allocated' || $installationStatus !== 'Meter Installed' || empty($meterNo)) {
                $this->warn("⚠️  SKIPPING ID {$house->id}: record not yet ready for programming (Payment: {$paymentStatus}, Allocation: {$allocationStatus}, Installation: {$installationStatus}, Meter No: " . ($meterNo ?: 'NULL') . ')');
                $this->skipped++;

                return;
            }

            // Send to UBVS to programme the meter
            $programPayload = [
                'meter_number' => $meterNo,
                'account_number' => $house->account_no,
                'type' => 'map',
                'amount' => $paymentAmount,
            ];

            $this->info("   📡 Sending meter {$meterNo} to UBVS for programming...");
            $this->info("   📤 UBVS URL: {$this->programUrl}");
            $this->info("   🔑 UBVS Token: {$this->ubvsToken}");
            $this->info('   📦 UBVS Payload: ' . json_encode($programPayload));

            $programResponse = Http::withToken($this->ubvsToken)
                ->acceptJson()
                ->timeout(30)
                ->retry(3, 2000, throw: false)
                ->post($this->programUrl, $programPayload);

            $programData = $programResponse->json();

            $this->info("   📥 UBVS Response [{$programResponse->status()}]: " . json_encode($programData));

            Log::info('ProgrammeMeter: UBVS preprogram_meter response', [
                'upload_houses_id' => $house->id,
                'meter_no' => $meterNo,
                'payload' => $programPayload,
                'status' => $programResponse->status(),
                'response' => $programData,
            ]);

            // UBVS returns 422 "Account already has a meter linked" or "Meter is
            // already linked to another account" when this meter was already
            // programmed on a previous run — treat that as already-done rather
            // than a failure so the record still gets marked programmed.
            $ubvsErrMessage = (string) ($programData['err_message'] ?? '');
            $alreadyProgrammed = $programResponse->status() === 422
                && (
                    str_contains($ubvsErrMessage, 'Account already has a meter linked')
                    || str_contains($ubvsErrMessage, 'Meter is already linked to another account')
                );

            if (!$programResponse->successful() && !$alreadyProgrammed) {
                $this->error("   ❌ UBVS PROGRAMMING FAILED for meter {$meterNo} (ID {$house->id}): " . ($programData['err_message'] ?? $programData['message'] ?? $programResponse->body()));
                $this->failed++;
                return;
            }

            if ($alreadyProgrammed) {
                $this->warn("   ⚠️  Meter {$meterNo} already linked via UBVS (programmed previously) — updating record only, skipping MSMS notify");

                $house->update([
                    'programme' => 'yes',
                    'meterno' => $meterNo,
                ]);

                $this->programmed++;

                $this->info("   ✅ ID {$house->id} COMPLETE: Meter {$meterNo} marked as programmed (MSMS not re-notified)");

                return;
            }

            $this->info("   ✅ Meter {$meterNo} successfully programmed via UBVS");

            // Store the record for the monthly programmed count. A failure here must
            // not stop the MSMS notify below — the meter is already programmed.
            try {
                StoreDisrepMeter::create([
                    'account_no' => $house->account_no,
                    'meter_no' => $meterNo,
                    'address' => $house->full_address,
                    'date_installed' => $data['InstallationInformation']['InstallationDate'] ?? null,
                    'region' => $house->region,
                    'business_hub' => $house->business_hub,
                    'type' => 'map',
                ]);
            } catch (\Throwable $e) {
                Log::error('ProgrammeMeter: failed to store programmed meter record', [
                    'upload_houses_id' => $house->id,
                    'meter_no' => $meterNo,
                    'message' => $e->getMessage(),
                ]);
            }

            // Notify MSMS that the meter has been programmed
            $notifyPayload = [
                'tracking_id' => $trackingId,
                'map_id' => $house->map_id,
                'meter_no' => $meterNo,
                'account_no' => $house->account_no
            ];

            $this->info("   📡 Notifying MSMS that meter {$meterNo} has been programmed...");
            $this->info("   📤 MSMS Notify URL: {$this->notifyUrl}");
            $this->info("   🔑 MSMS Token: {$this->msmsToken}");
            $this->info('   📦 MSMS Notify Payload: ' . json_encode($notifyPayload));

            $notifyResponse = Http::withToken($this->msmsToken)
                ->acceptJson()
                ->timeout(30)
                ->retry(3, 2000)
                ->post($this->notifyUrl, $notifyPayload);

            $notifyData = $notifyResponse->json();

            $this->info("   📥 MSMS Notify Response [{$notifyResponse->status()}]: " . json_encode($notifyData));

            Log::info('ProgrammeMeter: MSMS notify response', [
                'upload_houses_id' => $house->id,
                'meter_no' => $meterNo,
                'payload' => $notifyPayload,
                'status' => $notifyResponse->status(),
                'response' => $notifyData,
            ]);

            if (!$notifyResponse->successful()) {
                $this->error("   ❌ MSMS NOTIFY FAILED for ID {$house->id}: " . ($notifyData['message'] ?? $notifyResponse->body()));
                $this->failed++;
                return;
            }

            $house->update([
                'programme' => 'yes',
                'meterno' => $meterNo,
            ]);

            // Dispatch (queued) so the landlord notification email doesn't hold up processing
            MeterProgrammedNotificationJob::dispatch($house->id);

            $this->programmed++;

            $this->info("   ✅ ID {$house->id} COMPLETE: Meter {$meterNo} programmed and MSMS notified successfully");
        } catch (\Throwable $e) {
            $this->failed++;

            Log::error('ProgrammeMeter: Exception', [
                'upload_houses_id' => $house->id,
                'map_id' => $house->map_id,
                'message' => $e->getMessage(),
            ]);

            $this->error("   ❌ EXCEPTION while processing ID {$house->id}: " . $e->getMessage());
        }
    }

    /**
     * Weekly report of meters programmed in a month (from store_disrep_meters),
     * split into Monday–Sunday weeks clipped to the month, counted per type.
     * Saves an Excel file and emails it. Does not touch the programming pipeline.
     */
    protected function weeklyReport(): int
    {
        $year = (int) ($this->option('year') ?: now('Africa/Lagos')->year);
        $month = (int) ($this->option('month') ?: now('Africa/Lagos')->month);

        $monthStart = Carbon::create($year, $month, 1)->startOfDay();
        $monthEnd = $monthStart->copy()->endOfMonth();
        $monthLabel = $monthStart->format('F Y');

        $this->info("📊 BUILDING WEEKLY METER PROGRAMMING REPORT — {$monthLabel}");

        // Count the same way as the monthly summary (SendsErrorReport::monthlyProgrammedSummary):
        // distinct meters per type, in Nigerian time (stored timestamps are UTC). The table
        // has duplicate rows for many meters, so each meter is counted once, on the day it
        // was first stored in the month — the weeks then add up to the monthly figure.
        $firstSeen = StoreDisrepMeter::query()
            ->whereNotNull('type')
            ->whereRaw('DATEADD(hour, 1, created_at) >= ? AND DATEADD(hour, 1, created_at) < ?', [
                $monthStart->format('Y-m-d H:i:s'),
                $monthStart->copy()->addMonth()->format('Y-m-d H:i:s'),
            ])
            ->selectRaw('meter_no, type, MIN(DATEADD(hour, 1, created_at)) as first_at')
            ->groupBy('meter_no', 'type');

        $daily = StoreDisrepMeter::query()
            ->fromSub($firstSeen, 'm')
            ->selectRaw('CAST(first_at AS DATE) as day, type, COUNT(*) as total')
            ->groupByRaw('CAST(first_at AS DATE), type')
            ->get();

        $presentTypes = $daily->pluck('type')->map(fn ($t) => strtolower((string) $t))->unique()->all();
        $types = array_filter(
            self::WEEKLY_REPORT_TYPES,
            fn ($key) => in_array($key, $presentTypes, true),
            ARRAY_FILTER_USE_KEY
        );

        // Build Monday–Sunday weeks, clipped to the month.
        $ranges = [];
        $cursor = $monthStart->copy();
        while ($cursor->lte($monthEnd)) {
            $weekEnd = $cursor->copy()->endOfWeek(Carbon::SUNDAY)->endOfDay();
            if ($weekEnd->gt($monthEnd)) {
                $weekEnd = $monthEnd->copy();
            }

            $ranges[] = [$cursor->copy(), $weekEnd];
            $cursor = $weekEnd->copy()->addDay()->startOfDay();
        }

        // A partial week at either end with fewer than 4 days is folded into its
        // neighbour (ISO-style), so every month comes out as 4 or 5 weeks.
        $days = fn (array $r) => $r[0]->diffInDays($r[1]) + 1;
        if (count($ranges) > 1 && $days($ranges[0]) < 4) {
            $first = array_shift($ranges);
            $ranges[0][0] = $first[0];
        }
        if (count($ranges) > 1 && $days($ranges[count($ranges) - 1]) < 4) {
            $last = array_pop($ranges);
            $ranges[count($ranges) - 1][1] = $last[1];
        }

        $weeks = [];
        foreach ($ranges as $i => [$weekStart, $weekEnd]) {
            $counts = array_fill_keys(array_keys($types), 0);
            foreach ($daily as $row) {
                $day = Carbon::parse($row->day);
                $type = strtolower((string) $row->type);
                if (isset($counts[$type]) && $day->between($weekStart, $weekEnd)) {
                    $counts[$type] += (int) $row->total;
                }
            }

            $weeks[] = [
                'week'   => 'Week ' . ($i + 1),
                'range'  => $weekStart->format('D d M') . ' - ' . $weekEnd->format('D d M Y'),
                'counts' => $counts,
                'total'  => array_sum($counts),
            ];
        }

        $totals = [];
        foreach (array_keys($types) as $key) {
            $totals[$key] = array_sum(array_map(fn ($w) => $w['counts'][$key], $weeks));
        }
        $totals['total'] = array_sum(array_column($weeks, 'total'));

        // Console output
        $this->table(
            array_merge(['Week', 'Range'], array_values($types), ['Total']),
            array_merge(
                array_map(fn ($w) => array_merge(
                    [$w['week'], $w['range']],
                    array_map('number_format', array_values($w['counts'])),
                    [number_format($w['total'])]
                ), $weeks),
                [array_merge(
                    ['TOTAL', ''],
                    array_map(fn ($k) => number_format($totals[$k]), array_keys($types)),
                    [number_format($totals['total'])]
                )]
            )
        );

        // Excel
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Weekly Report');

        $headers = array_merge(['Week', 'Range'], array_values($types), ['Total']);
        $lastCol = chr(ord('A') + count($headers) - 1);

        $titleRows = [
            1 => ['IBEDC — Ibadan Electricity Distribution Company', ['bold' => true, 'size' => 16, 'color' => ['argb' => 'FFFFFFFF']], 'FF1A3C6E', 38],
            2 => ["Weekly Meter Programming Report — {$monthLabel} (Monday to Sunday)", ['bold' => true, 'size' => 11, 'color' => ['argb' => 'FFFFFFFF']], 'FF2E5FA3', 22],
            3 => ['Generated: ' . now()->format('d M Y, H:i') . '    |    Total Meters Programmed: ' . number_format($totals['total']), ['italic' => true, 'size' => 9, 'color' => ['argb' => 'FF2E5FA3']], 'FFE8F0FE', 18],
        ];
        foreach ($titleRows as $r => [$text, $font, $fill, $height]) {
            $sheet->mergeCells("A{$r}:{$lastCol}{$r}");
            $sheet->setCellValue("A{$r}", $text);
            $sheet->getStyle("A{$r}")->applyFromArray([
                'font'      => $font,
                'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => $fill]],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            ]);
            $sheet->getRowDimension($r)->setRowHeight($height);
        }

        $sheet->fromArray($headers, null, 'A4');
        $sheet->getStyle("A4:{$lastCol}4")->applyFromArray([
            'font'      => ['bold' => true, 'size' => 10, 'color' => ['argb' => 'FFFFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF343A40']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'FF555555']]],
        ]);

        $row = 5;
        foreach ($weeks as $i => $w) {
            $sheet->fromArray(array_merge([$w['week'], $w['range']], array_values($w['counts']), [$w['total']]), null, "A{$row}", true);
            $style = [
                'font'    => ['size' => 10],
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'FFDDDDDD']]],
            ];
            if ($i % 2 === 1) {
                $style['fill'] = ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFF5F8FC']];
            }
            $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray($style);
            $row++;
        }

        $totalRow = array_merge(['TOTAL', ''], array_map(fn ($k) => $totals[$k], array_keys($types)), [$totals['total']]);
        $sheet->fromArray($totalRow, null, "A{$row}", true);
        $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
            'font'    => ['bold' => true, 'size' => 11, 'color' => ['argb' => 'FF1A3C6E']],
            'fill'    => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFE8F0FE']],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'FF1A3C6E']]],
        ]);

        $sheet->getStyle("C5:{$lastCol}{$row}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("C4:{$lastCol}{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $sheet->getColumnDimension('A')->setWidth(12);
        $sheet->getColumnDimension('B')->setWidth(30);
        for ($c = 'C'; $c <= $lastCol; $c++) {
            $sheet->getColumnDimension($c)->setWidth(14);
        }
        $sheet->freezePane('A5');

        $dir = storage_path('app/reports/programmed_meters_weekly');
        File::ensureDirectoryExists($dir);

        $filePath = $dir . '/IBEDC_Programmed_Meters_Weekly_' . $monthStart->format('Y_m') . '_' . now()->format('Ymd_His') . '.xlsx';
        (new Xlsx($spreadsheet))->save($filePath);
        $spreadsheet->disconnectWorksheets();

        $this->info("💾 Excel saved: {$filePath}");

        if ($this->option('no-mail')) {
            $this->info('📭 --no-mail set, skipping email.');

            return Command::SUCCESS;
        }

        try {
            Mail::mailer('alerts')->to(self::WEEKLY_REPORT_RECIPIENTS)
                ->send(new ProgrammedMetersWeeklyReportMail($monthLabel, $types, $weeks, $totals, $filePath));

            $this->info('📧 Report emailed to: ' . implode(', ', self::WEEKLY_REPORT_RECIPIENTS));
        } catch (\Throwable $e) {
            $this->error('❌ Failed to send weekly report email: ' . $e->getMessage());

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
