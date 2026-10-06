<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\SendsErrorReport;
use App\Mail\MafMetersErrorReportMail;
use App\Models\StoreDisrepMeter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class ProgrammeMafMeters extends Command
{
    use SendsErrorReport;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:programme-maf-meters';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Fetch not-programmed MAF meters from MSMS, validate via UBVS lookup, programme the meter, store the record, then notify MSMS';

    protected string $msmsToken = 'LIVEKEY_0XJLDYJZOQWF8UQ9XWVTH';
    protected string $lookupToken = 'muK2zwbzuZtzwKnCQBvSBHVfu7sDOWf3x0ci4Ekbd4767537';
    protected string $programToken = 'muK2zwbzuZtzwKnCQBvSBHVfu7sDOWf3x0ci4Ekbd4767537';

    protected string $mafListUrl = 'https://msms.ibedc.com/api/v2/maf/notprogrammed';
    protected string $lookupUrl = 'https://ubvs.ibedc.com/api/integration/lookup_customer';
    protected string $programUrl = 'https://ubvs.ibedc.com/api/integration/preprogram_meter';
    protected string $notifyUrl = 'https://msms.ibedc.com/api/v2/maf/program';

    protected int $totalFound = 0;
    protected int $programmed = 0;
    protected int $skipped = 0;
    protected int $failed = 0;
    protected array $errorRows = [];

    // Excel attachment columns: header => width.
    private const ERROR_COLUMNS = [
        'Account No' => 20, 'Meter No' => 18, 'Address' => 40, 'Region' => 18,
        'Business Hub' => 22, 'Error Message' => 70,
    ];

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info('🚀 STARTING MAF METER PROGRAMMING PROCESS ***********************');

        $records = $this->fetchMafRecords();

        $this->totalFound = count($records);

        $this->info("📊 Total Records Found: {$this->totalFound}");

        if ($this->totalFound === 0) {
            $this->info('✅ Nothing to process. Exiting.');

            return Command::SUCCESS;
        }

        foreach ($records as $record) {
            $this->processRecord($record);
        }

        $this->info('***********************************************************');
        $this->info('✅ MAF METER PROGRAMMING PROCESS COMPLETE');
        $this->info("   Found:      {$this->totalFound}");
        $this->info("   Programmed: {$this->programmed}");
        $this->info("   Skipped:    {$this->skipped}");
        $this->info("   Failed:     {$this->failed}");
        $this->info('***********************************************************');

        if (empty($this->errorRows)) {
            return Command::SUCCESS;
        }

        if ($reason = $this->errorReportSkipReason('programme_maf_meters')) {
            $this->info("📭 {$reason}");

            return Command::SUCCESS;
        }

        try {
            $errorSummary = $this->summariseErrors($this->errorRows);
            $filePath = $this->exportErrorRows(
                'IBEDC — MAF Meters Programming Error Report',
                self::ERROR_COLUMNS,
                array_map(fn ($err) => [
                    $err['account_no'], $err['meter_no'], $err['address'], $err['Region'] ?? '',
                    $err['BHub'] ?? '', $err['error_message'],
                ], $this->errorRows),
                'maf_meters_errors',
                'IBEDC_MAF_Meters_Programming_Errors'
            );
            $this->info("💾 Error details saved: {$filePath}");

            Mail::mailer('alerts')->to(['victor.ogiogio@ibedc.com'])
                ->cc([
                    'sandra.agudosi@ibedc.com'
                ])
                ->send(new MafMetersErrorReportMail($errorSummary, count($this->errorRows), $filePath));
            $this->markErrorReportSent('programme_maf_meters');
            $this->info("📧 Error report email queued for " . count($this->errorRows) . " failed record(s).");
        } catch (\Throwable $e) {
            $this->error("   ❌ Failed to send error report email: " . $e->getMessage());
        }

        return Command::SUCCESS;
    }

    /**
     * Fetch the list of not-yet-programmed MAF meters from MSMS.
     */
    protected function fetchMafRecords(): array
    {
        $this->info("📡 Fetching MAF list from MSMS: {$this->mafListUrl}");

        $response = Http::withToken($this->msmsToken)
            ->acceptJson()
            ->timeout(60)
            ->retry(3, 3000, throw: false)
            ->get($this->mafListUrl);

        $this->info("   📥 MSMS Response [{$response->status()}]: " . json_encode($response->json()));

        Log::info('ProgrammeMafMeters: MSMS notprogrammed response', [
            'status' => $response->status(),
            'response' => $response->json(),
        ]);

        if (!$response->successful()) {
            $this->error("❌ Failed to fetch MAF list: " . $response->body());

            return [];
        }

        $data = $response->json();

        if (!($data['status'] ?? false) || !isset($data['data']) || !is_array($data['data'])) {
            $this->warn('⚠️  No MAF data returned');

            return [];
        }

        return $data['data'];
    }

    /**
     * Run the full lookup -> programme -> store -> notify pipeline for a single record.
     */
    protected function processRecord(array $record): void
    {
        $accountNo = trim((string) ($record['AccountNo'] ?? ''));
        $meterNo = trim((string) ($record['MeterNo'] ?? ''));

        $this->line('------------------------------------------------');
        $this->info("➡️  Processing Account No: {$accountNo} | Meter No: {$meterNo}");

        if (empty($accountNo) || empty($meterNo)) {
            $this->warn('⚠️  SKIPPING: missing AccountNo or MeterNo in record');
            $this->skipped++;

            return;
        }

        if (StoreDisrepMeter::where('account_no', $accountNo)->orWhere('meter_no', $meterNo)->exists()) {
            $this->warn("⚠️  SKIPPING: {$accountNo} / {$meterNo} already programmed and stored");
            $this->skipped++;

            return;
        }

        try {
            // 1. Validate customer via UBVS lookup
            $lookupResponse = Http::withToken($this->lookupToken)
                ->acceptJson()
                ->timeout(30)
                ->retry(3, 2000, throw: false)
                ->post($this->lookupUrl, [
                    'meter_number' => "",//$meterNo,
                    'account_number' => $accountNo,
                ]);

            $lookupData = $lookupResponse->json();

            $this->info("   📥 UBVS Lookup Response [{$lookupResponse->status()}]: " . json_encode($lookupData));

            Log::info('ProgrammeMafMeters: UBVS lookup_customer response', [
                'account_no' => $accountNo,
                'meter_no' => $meterNo,
                'status' => $lookupResponse->status(),
                'response' => $lookupData,
            ]);

            $customerData = $lookupData['data'] ?? [];

            if (!$lookupResponse->successful() || !($lookupData['status'] ?? false) || ($customerData['response'] ?? null) !== 'Success') {
                $this->warn("⚠️  SKIPPING: customer lookup failed for {$accountNo} — " . ($lookupData['message'] ?? $lookupResponse->body()));
                $this->skipped++;

                return;
            }

            $this->info("   ✅ Customer validated for Account No: {$accountNo}");

            // 2. Programme the meter via UBVS
            $programPayload = [
                'meter_number' => $meterNo,
                'account_number' => str_replace(['/', '-'], '', $accountNo),
                'type' => 'disrep',
                'amount' => 1,
            ];

            $this->info("   📡 Sending meter {$meterNo} for programming...");

            $programResponse = Http::withToken($this->programToken)
                ->acceptJson()
                ->timeout(30)
                ->retry(3, 2000, throw: false)
                ->post($this->programUrl, $programPayload);

            $programData = $programResponse->json();

            $this->info("   📥 UBVS Programme Response [{$programResponse->status()}]: " . json_encode($programData));

            Log::info('ProgrammeMafMeters: UBVS preprogram_meter response', [
                'account_no' => $accountNo,
                'meter_no' => $meterNo,
                'payload' => $programPayload,
                'status' => $programResponse->status(),
                'response' => $programData,
            ]);

            // Treat "already linked" as already-programmed rather than a failure —
            // the meter/account was programmed on a previous run, so we still
            // want to store the record and notify MSMS below.
            $errMessage = (string) ($programData['err_message'] ?? '');
            $alreadyProgrammed = str_contains($errMessage, 'Account already has a meter linked')
                || str_contains($errMessage, 'Meter is already linked to another account')
                || str_contains($errMessage, 'Unlink the currently linked meter first before linking a new one');

            if (!$programResponse->successful() && !$alreadyProgrammed) {
                $errMsg = $programData['err_message'] ?? $programData['message'] ?? $programResponse->body();
                $this->error("   ❌ UBVS PROGRAMMING FAILED for meter {$meterNo}: " . $errMsg);
                $this->failed++;
                $this->errorRows[] = [
                    'meter_no' => $meterNo,
                    'account_no' => $accountNo,
                    'address' => $record['Address'] ?? '',
                    'Region' => $record['Region'] ?? '',
                    'BHub' => $record['BHub'] ?? '',
                    'error_message' => (string) $errMsg,
                ];

                return;
            }

            if ($alreadyProgrammed) {
                $this->warn("   ⚠️  Meter {$meterNo} already linked (programmed previously) — storing record and notifying MSMS anyway");
            } else {
                $this->info("   ✅ Meter {$meterNo} successfully programmed via UBVS");
            }

            // 3. Store the record
            StoreDisrepMeter::create([
                'account_no' => $accountNo,
                'meter_no' => $meterNo,
                'customer_name' => isset($record['CustomerName']) ? trim($record['CustomerName']) : null,
                'address' => $record['Address'] ?? null,
                'phone' => $record['PhoneNo'] ?? null,
                'date_installed' => $record['DateInstalled'] ?? null,
                'region' => $record['Region'] ?? null,
                'business_hub' => $record['BHub'] ?? null,
            ]);

            $this->info("   💾 Stored MAF meter record for Account No: {$accountNo}");

            // 4. Notify MSMS that the meter has been programmed
            $notifyPayload = [
                'meter_no' => $meterNo,
                'account_no' => $accountNo,
            ];

            $this->info("   📡 Notifying MSMS that meter {$meterNo} has been programmed...");

            $notifyResponse = Http::withToken($this->msmsToken)
                ->acceptJson()
                ->timeout(30)
                ->retry(3, 2000, throw: false)
                ->post($this->notifyUrl, $notifyPayload);

            $notifyData = $notifyResponse->json();

            $this->info("   📥 MSMS Notify Response [{$notifyResponse->status()}]: " . json_encode($notifyData));

            Log::info('ProgrammeMafMeters: MSMS maf/program response', [
                'account_no' => $accountNo,
                'meter_no' => $meterNo,
                'payload' => $notifyPayload,
                'status' => $notifyResponse->status(),
                'response' => $notifyData,
            ]);

            if (!$notifyResponse->successful()) {
                $errMsg = $notifyData['message'] ?? $notifyResponse->body();
                $this->error("   ❌ MSMS NOTIFY FAILED for {$accountNo}: " . $errMsg);
                $this->failed++;
                $this->errorRows[] = [
                    'meter_no' => $meterNo,
                    'account_no' => $accountNo,
                    'address' => $record['Address'] ?? '',
                    'Region' => $record['Region'] ?? '',
                    'BHub' => $record['BHub'] ?? '',
                    'error_message' => (string) $errMsg,
                ];

                return;
            }

            $this->programmed++;

            $this->info("   ✅ Account No {$accountNo} COMPLETE: Meter {$meterNo} programmed, stored, and MSMS notified");
        } catch (\Throwable $e) {
            $this->failed++;

            Log::error('ProgrammeMafMeters: Exception', [
                'account_no' => $accountNo,
                'meter_no' => $meterNo,
                'message' => $e->getMessage(),
            ]);

            $this->error("   ❌ EXCEPTION while processing {$accountNo}: " . $e->getMessage());
            $this->errorRows[] = [
                'meter_no' => $meterNo,
                'account_no' => $accountNo,
                'address' => $record['Address'] ?? '',
                'error_message' => $e->getMessage(),
            ];
        }
    }
}
