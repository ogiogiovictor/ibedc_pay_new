<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\NAC\UploadHouses;
use App\Services\MapIdService;
use Illuminate\Support\Facades\Log;

class Generatemapid extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:generatemapid {year} {month}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Generate MSMS MAP IDs for all eligible records created in the given year and month';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $year = $this->argument('year');
        $month = $this->argument('month');

        if (!ctype_digit((string) $year) || !ctype_digit((string) $month) || $month < 1 || $month > 12) {
            $this->error('❌ Invalid year or month provided.');
            return;
        }

        $this->info("🔄 Starting processing for {$year}-{$month}...");
        $this->newLine();

        $totalProcessed = 0;
        $totalSuccess = 0;
        $totalFailed = 0;


        UploadHouses::with(['landlordinfo', 'account'])
            ->whereYear('created_at', $year)
            ->whereMonth('created_at', $month)
            ->whereIn('paid_for_meter', ["No", "Old"])
            ->whereNull('map_id')
            ->whereNotNull('dss')
            ->where('status', '2')
            ->chunk(50, function ($records) use (&$totalProcessed, &$totalSuccess, &$totalFailed) {

                foreach ($records as $data) {

                    $response = [];

                    try {
                        $this->info("➡️ Processing ID: {$data->id}");

                        $response = $this->synctoMSMS($data->id);

                        $this->line("Status Code: " . ($response['status'] ?? 'N/A'));
                        $this->line("Message: " . ($response['message'] ?? 'N/A'));

                        if (!empty($response['error'])) {
                            $this->error("Error: " . $response['error']);
                        }

                        $this->line("Payload:");
                        $this->line(json_encode($response['payload'] ?? [], JSON_PRETTY_PRINT));

                        $this->line("Response:");
                        $this->line(json_encode($response['response'] ?? [], JSON_PRETTY_PRINT));

                        if ($response['success']) {
                            $totalSuccess++;
                            $this->info("✅ Success for ID: {$data->id}");
                        } else {
                            $totalFailed++;
                            $this->error("❌ Failed for ID: {$data->id}");

                            Log::error('MSMS Command Failed', [
                                'id' => $data->id,
                                'status' => $response['status'] ?? null,
                                'message' => $response['message'] ?? null,
                                'error' => $response['error'] ?? null,
                                'payload' => $response['payload'] ?? null,
                                'response' => $response['response'] ?? null,
                            ]);
                        }

                    } catch (\Exception $e) {

                        $totalFailed++;

                        $this->error("❌ Exception for ID: {$data->id}");
                        $this->line($e->getMessage());

                        $this->line("Payload:");
                        $this->line(json_encode($response['payload'] ?? [], JSON_PRETTY_PRINT));

                        $this->line("Response:");
                        $this->line(json_encode($response['response'] ?? [], JSON_PRETTY_PRINT));

                        Log::error('MSMS Command Exception', [
                            'id' => $data->id,
                            'error' => $e->getMessage(),
                            'payload' => $response['payload'] ?? null,
                            'response' => $response['response'] ?? null,
                        ]);
                    }

                    $this->newLine();
                    $totalProcessed++;
                }
            });

        $this->info('-----------------------------------');
        $this->info("✅ Processing completed.");
        $this->info("Total Processed: {$totalProcessed}");
        $this->info("Successful: {$totalSuccess}");
        $this->info("Failed: {$totalFailed}");
    }

    private function synctoMSMS($id)
    {
        return app(MapIdService::class)->generate($id);
    }
}
