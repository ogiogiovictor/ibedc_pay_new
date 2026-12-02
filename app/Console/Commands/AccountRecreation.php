<?php

namespace App\Console\Commands;

use App\Helpers\UniqueNo;
use App\Models\ECMI\NewTarrif;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Recreates account applications from an uploaded sheet (CSV or Excel).
 * One row = one record in account_creations, continue_account_creations and upload_houses,
 * linked by a tracking ID that encodes the backdated created_at date.
 *
 * IDs: where possible a record reuses the IDs of a "donor" - an untouched application (house status 0,
 * one house, nothing else referencing it) in the same business hub, service centre and month. The donor's
 * rows are copied to new IDs at the end of each table and our record takes its old, in-range IDs.
 * Records without a donor get normal new IDs.
 *
 * Runs as a simulation by default. Pass --commit to write to the database.
 */
class AccountRecreation extends Command
{
    protected $signature = 'app:account-recreation
                            {file : Path to the CSV/XLSX file}
                            {--months=3,6,7 : Months to backdate into, rows are split evenly across them in file order}
                            {--year= : Year of the backdated dates (defaults to the current year)}
                            {--export= : Folder to write the full simulated rows of each table as CSV}
                            {--limit= : Only take the first N new records (in file order). The rest are left for a later run}
                            {--account-only : Only an existing account number counts as "already exists" (NIN, email and phone matches are ignored)}
                            {--commit : Write the records. Without it, nothing is saved}';

    protected $description = 'Create account_creations, continue_account_creations and upload_houses records (with backdated tracking IDs) from an uploaded sheet';

    private array $reservedTrackingIds = [];
    private array $tariffCache = [];
    private array $seenNins = [];

    // Every new house gets its own copy of this LECAN image under a random name
    private const LECAN_SOURCE = 'customers/pictures/y4l4hvkrvbQCwxatpeJQIrArTtdwIDdH8hnYDXVV.jpg';

    // Same for the NIN slip
    private const NIN_SLIP_SOURCE = 'customers/pictures/QlAgFQ0s4Z3HTH8rU5j8ywKqeDO9w9NX0oMmhc9s.jpg';

    private array $reservedPicturePaths = [];
    private ?array $landlordPicturePool = null;
    private array $evaluatorCache = [];
    private array $donorPools = [];

    // Spelled exactly as existing upload_houses rows store them
    private const PREMISE_TYPES = ['Others', '1Bedroom', '2Bedroom', 'Shop(s)'];

    public function handle()
    {
        foreach ([self::LECAN_SOURCE, self::NIN_SLIP_SOURCE] as $source) {
            if (!Storage::disk('public')->exists($source)) {
                $this->error("Source image not found on public disk: {$source}");
                return self::FAILURE;
            }
        }

        $file = $this->argument('file');
        if (!is_file($file)) {
            $this->error("File not found: {$file}");
            return self::FAILURE;
        }

        $months = array_values(array_filter(array_map('intval', explode(',', $this->option('months')))));
        $year = (int) ($this->option('year') ?: now()->year);
        $commit = (bool) $this->option('commit');

        $rows = $this->readSheet($file);
        if (empty($rows)) {
            $this->error('No rows found in file.');
            return self::FAILURE;
        }

        // Same file => same dates, so the simulation matches what --commit writes
        mt_srand(crc32(file_get_contents($file)));
        // A "backdate_months" column (e.g. "2,3,4") overrides --months for that row. Rows sharing a value
        // are split evenly across those months in file order.
        $groups = [];
        foreach ($rows as $i => $row) {
            $key = trim((string) ($row['backdate_months'] ?? '')) ?: implode(',', $months);
            $groups[$key][] = $i;
        }
        $dates = [];
        foreach ($groups as $key => $indexes) {
            $groupMonths = array_values(array_filter(array_map('intval', explode(',', $key))));
            foreach ($this->backdates(count($indexes), $groupMonths, $year) as $n => $date) {
                $dates[$indexes[$n]] = $date;
            }
        }

        $plans = [];
        foreach ($rows as $i => $row) {
            $this->output->write("\rChecking row " . ($i + 1) . '/' . count($rows) . ' against the database...');
            $plans[] = $this->plan($row, $dates[$i]);
        }
        $this->newLine(2);

        // --limit: keep the first N new records, drop the other new ones from this run (existing matches still shown)
        if ($limit = (int) $this->option('limit')) {
            $kept = 0;
            $deferred = 0;
            $plans = array_values(array_filter($plans, function ($p) use ($limit, &$kept, &$deferred) {
                if ($p['skip']) {
                    return true;
                }
                if ($kept < $limit) {
                    $kept++;
                    return true;
                }
                $deferred++;
                return false;
            }));
            $this->warn("--limit={$limit}: this run covers {$kept} new records. {$deferred} more are left for a later run.");
        }

        $this->display($plans);

        if ($dir = $this->option('export')) {
            $this->export($plans, $dir);
        }

        if (!$commit) {
            $this->newLine();
            $this->warn('SIMULATION ONLY - nothing was saved. Run again with --commit to create the records.');
            return self::SUCCESS;
        }

        $toCreate = array_filter($plans, fn($p) => !$p['skip']);
        if (!$this->confirm('Create ' . count($toCreate) . ' records in all three tables?')) {
            return self::SUCCESS;
        }

        $copied = [];
        try {
            DB::transaction(function () use ($toCreate, &$copied) {
                foreach ($toCreate as $plan) {
                    $copies = [
                        self::LECAN_SOURCE => $plan['upload_houses']['lecan_link'],
                        self::NIN_SLIP_SOURCE => $plan['continue_account_creations']['nin_slip'],
                    ];
                    foreach ($copies as $source => $target) {
                        if (!Storage::disk('public')->copy($source, $target)) {
                            throw new \RuntimeException("Could not copy {$source} to {$target}");
                        }
                        $copied[] = $target;
                    }

                    // Query builder, not Eloquent: the account observer would replace our backdated tracking ID
                    if ($donor = $plan['donor']) {
                        $moved = $this->moveDonor($donor);

                        $this->insertWithId('account_creations', $donor['account_id'], $plan['account_creations']);
                        $this->insertWithId('continue_account_creations', $donor['continue_id'], ['customer_id' => (string) $donor['account_id']] + $plan['continue_account_creations']);
                        $this->insertWithId('upload_houses', $donor['house_id'], ['customer_id' => (string) $donor['account_id']] + $plan['upload_houses']);

                        $this->line("Created {$plan['account_creations']['tracking_id']} (S/N {$plan['sn']}) with reused IDs {$donor['account_id']}/{$donor['continue_id']}/{$donor['house_id']}"
                            . " - donor {$donor['tracking_id']} moved to {$moved['account']}/{$moved['continue']}/{$moved['house']}");
                    } else {
                        $accountId = DB::table('account_creations')->insertGetId($plan['account_creations']);
                        DB::table('continue_account_creations')->insert(['customer_id' => (string) $accountId] + $plan['continue_account_creations']);
                        DB::table('upload_houses')->insert(['customer_id' => (string) $accountId] + $plan['upload_houses']);

                        $this->line("Created {$plan['account_creations']['tracking_id']} (S/N {$plan['sn']}) with new IDs");
                    }
                }
            });
        } catch (\Throwable $e) {
            // Rolled back: remove the image copies so no orphan files are left
            Storage::disk('public')->delete($copied);
            $this->error('Nothing was saved: ' . $e->getMessage());
            return self::FAILURE;
        }

        $this->info('Done. Created ' . count($toCreate) . ' records.');
        return self::SUCCESS;
    }

    /**
     * Build the three table rows for one sheet row.
     */
    private function plan(array $r, Carbon $date): array
    {
        $warnings = [];

        $first = $this->clean($r['first_name'] ?? '');
        $middle = $this->clean($r['middle_name'] ?? '');
        $last = $this->clean($r['last_name'] ?? '');
        $phone = $this->phone($r['phone'] ?? '');
        $email = $this->clean($r['email'] ?? '');
        $address = $this->clean($r['address'] ?? '');
        $accountNo = ltrim($this->clean($r['accountno'] ?? ''), "'");
        $businessHub = ucfirst(strtolower($this->clean($r['business_hub'] ?? '')));
        $serviceCenter = ucfirst(strtolower($this->clean($r['service_centre'] ?? '')));

        // House number goes to house_no and is removed from the address: "No 1, Abdulsalam Street" -> "1" + "Abdulsalam Street"
        $houseNo = null;
        if (preg_match('/^\s*(?:no\.?\s*)?(\d+[a-z]?)\b[\s,]*/i', $address, $m)) {
            $houseNo = $m[1];
            $address = trim(substr($address, strlen($m[0])));
        }

        // Records use the plain state region, e.g. "Ogun West" -> "Ogun"
        $region = trim(preg_replace('/\s+(West|East|North|South|Central)$/i', '', $this->clean($r['region'] ?? '')));

        $nin = preg_replace('/\D/', '', $this->clean($r['nin'] ?? ''));
        if (strlen($nin) !== 11) {
            $warnings[] = "Invalid NIN '{$r['nin']}' - saved as empty";
            $nin = null;
        }
        if (strlen($phone) !== 11) {
            $warnings[] = "Phone '{$r['phone']}' is not 11 digits";
        }

        // The sheet has latitude/longitude swapped (Ogun is ~6.7N, 3.2E)
        $latitude = $this->clean($r['longitude'] ?? '');
        $longitude = $this->clean($r['latitude'] ?? '');

        $tariffCode = $this->clean($r['tariff'] ?? '');
        $tariff = $this->tariffId($tariffCode);
        if ($tariff === null) {
            $warnings[] = "Unknown tariff '{$tariffCode}'";
        }

        $hasAccount = $accountNo !== '';
        if (!$hasAccount) {
            $warnings[] = 'No account number';
        }

        $accountOnly = (bool) $this->option('account-only');
        $matches = $accountOnly
            ? $this->findExisting($hasAccount ? $accountNo : null, null, '', '')
            : $this->findExisting($hasAccount ? $accountNo : null, $nin, $email, $phone);

        // Same NIN earlier in this file (e.g. a repeated row)
        if (!$accountOnly && $nin && isset($this->seenNins[$nin])) {
            $matches[] = ['NIN', $nin, 'this file', "S/N {$this->seenNins[$nin]}"];
        }
        if ($nin && !isset($this->seenNins[$nin])) {
            $this->seenNins[$nin] = $r['s/n'] ?? '?';
        }

        $skip = !empty($matches);

        // Each table gets its own timestamp. With a donor, each sits a few minutes after the donor's row in that
        // table, so the reused IDs stay in date order. created_at = updated_at.
        $donor = $skip ? null : $this->takeDonor($businessHub, $serviceCenter, $date);
        $stamp = fn(Carbon $d) => ['created_at' => $d->copy(), 'updated_at' => $d->copy()];
        if ($donor) {
            $offset = mt_rand(60, 300);
            $shift = function (string $ts) use ($offset) {
                $d = Carbon::parse($ts)->startOfSecond();
                $after = $d->copy()->addSeconds($offset);
                return $after->month === $d->month ? $after : $d->subSeconds($offset);
            };
            $date = $shift($donor['account_created_at']);
            $times = [
                'account_creations' => $stamp($date),
                'continue_account_creations' => $stamp($shift($donor['continue_created_at'])),
                'upload_houses' => $stamp($shift($donor['house_created_at'])),
            ];
        } else {
            $times = array_fill_keys(['account_creations', 'continue_account_creations', 'upload_houses'], $stamp($date));
        }

        $trackingId = $skip ? '-' : $this->trackingId($date);

        return [
            'sn' => $r['s/n'] ?? '',
            'skip' => $skip,
            'matches' => $matches,
            'donor' => $donor,
            'warnings' => $warnings,

            'account_creations' => [
                'tracking_id' => $trackingId,
                'phone' => $phone,
                'email' => $email,
                'account_no' => $hasAccount ? $accountNo : null,
                'surname' => $last,
                'firstname' => $first,
                'other_name' => $middle,
                'status' => $hasAccount ? 'completed' : 'started',
                'status_name' => $hasAccount ? 'Account Generated' : null,
                'no_of_account_apply_for' => '1',
                'region' => $region,
            ] + $times['account_creations'],

            'continue_account_creations' => [
                'tracking_id' => $trackingId,
                'nin_number' => $nin,
                'landlord_surname' => $last,
                'landlord_othernames' => trim("{$first} {$middle}"),
                'landlord_telephone' => $phone,
                'landlord_email' => $email,
                'landlord_personal_identification' => 'NIN',
                'landloard_picture' => $skip ? null : $this->randomLandlordPicture(),
                'nin_slip' => $skip ? null : $this->randomPicturePath(),
                'latitude' => $latitude ?: '0.00',
                'longitude' => $longitude ?: '0.00',
                'no_of_account_apply_for' => '1',
            ] + $times['continue_account_creations'],

            'upload_houses' => [
                'tracking_id' => $trackingId,
                'picture' => '',
                'lecan_link' => $skip ? null : $this->randomPicturePath(),
                'latitude' => $latitude,
                'longitude' => $longitude,
                'region' => $region,
                'house_no' => $houseNo,
                'full_address' => $address,
                'business_hub' => $businessHub,
                'service_center' => $serviceCenter,
                'dss' => $this->clean($r['dss_code'] ?? ''),
                'account_no' => $hasAccount ? $accountNo : null,
                'status' => $hasAccount ? '4' : '0',
                'tarrif' => $tariff,
                'lga' => $this->clean($r['lga'] ?? ''),
                'type_of_premise' => self::PREMISE_TYPES[mt_rand(0, count(self::PREMISE_TYPES) - 1)],
                'use_of_premise' => $this->clean($r['dwelling_type'] ?? '') ?: 'Residential',
                'state' => $this->clean($r['state'] ?? ''),
                'evaluated' => $hasAccount ? 'yes' : 'no',
                'evaluated_by' => $hasAccount ? $this->evaluatorFor($businessHub, $times['upload_houses']['created_at']) : null,
                'paid_for_meter' => 'Old',
                'map_id' => null,
            ] + $times['upload_houses'],
        ];
    }

    /**
     * Existing customers matching this row by account no, NIN, email or phone.
     * Returns [field, value, table, existing tracking_id] per match.
     */
    private function findExisting(?string $accountNo, ?string $nin, string $email, string $phone): array
    {
        $matches = [];
        $add = function ($field, $value, $table, $rows) use (&$matches) {
            foreach ($rows->unique() as $trackingId) {
                $matches[] = [$field, $value, $table, $trackingId];
            }
        };

        if ($accountNo) {
            $add('Account No', $accountNo, 'upload_houses', DB::table('upload_houses')->whereNull('deleted_at')->where('account_no', $accountNo)->pluck('tracking_id'));
            // account_creations.account_no can hold several numbers, comma separated
            $add('Account No', $accountNo, 'account_creations', DB::table('account_creations')->where('account_no', 'like', "%{$accountNo}%")->pluck('tracking_id'));
        }
        if ($nin) {
            $add('NIN', $nin, 'continue_account_creations', DB::table('continue_account_creations')->where('nin_number', $nin)->pluck('tracking_id'));
        }
        if ($email !== '') {
            $add('Email', $email, 'account_creations', DB::table('account_creations')->where('email', $email)->pluck('tracking_id'));
        }
        if (strlen($phone) === 11) {
            $add('Phone', $phone, 'account_creations', DB::table('account_creations')->where('phone', $phone)->pluck('tracking_id'));
        }

        return $matches;
    }

    /**
     * customers/pictures/<40 random chars>.jpg, same format as Laravel's stored uploads (LECAN link, NIN slip).
     * Uses the seeded mt_rand so the simulation shows the same names --commit will use.
     */
    private function randomPicturePath(): string
    {
        $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        do {
            $name = '';
            for ($i = 0; $i < 40; $i++) {
                $name .= $chars[mt_rand(0, strlen($chars) - 1)];
            }
            $path = "customers/pictures/{$name}.jpg";
        } while (isset($this->reservedPicturePaths[$path]) || Storage::disk('public')->exists($path));

        $this->reservedPicturePaths[$path] = true;
        return $path;
    }

    /**
     * A real landlord picture already used on an existing record (file checked on disk).
     * Each new record gets a different one. Pool is ordered by id so simulation and --commit pick the same.
     */
    private function randomLandlordPicture(): ?string
    {
        if ($this->landlordPicturePool === null) {
            $this->landlordPicturePool = DB::table('continue_account_creations')
                ->whereNotNull('landloard_picture')
                ->where('landloard_picture', 'like', 'customers/pictures/%')
                ->orderBy('id')
                ->limit(300)
                ->pluck('landloard_picture')
                ->unique()
                ->filter(fn($p) => Storage::disk('public')->exists($p))
                ->values()
                ->all();
        }

        if (empty($this->landlordPicturePool)) {
            return null;
        }

        $i = mt_rand(0, count($this->landlordPicturePool) - 1);
        $picture = $this->landlordPicturePool[$i];
        array_splice($this->landlordPicturePool, $i, 1);
        return $picture;
    }

    /**
     * Next unused donor for this business hub + service centre + month, least recently updated first.
     * A donor is a whole application whose IDs can move without breaking anything:
     * one account, one continue row, one house (counting soft-deleted ones), house status 0,
     * no account no / MAP ID, all three rows created in that month, and no other table pointing at its IDs.
     */
    private function takeDonor(string $businessHub, string $serviceCenter, Carbon $date): ?array
    {
        $key = strtolower("{$businessHub}|{$serviceCenter}|") . $date->format('Y-m');

        if (!isset($this->donorPools[$key])) {
            $from = $date->copy()->startOfMonth();
            $to = $date->copy()->endOfMonth();

            // A donor's account id must sit inside that month's id range. This also stops a later run from
            // picking a donor this command already moved to the end of the table.
            $nextMonthFirstId = DB::table('account_creations')->where('created_at', '>', $to)->min('id') ?? PHP_INT_MAX;

            $candidates = DB::table('upload_houses as h')
                ->join('account_creations as a', 'a.tracking_id', '=', 'h.tracking_id')
                ->join('continue_account_creations as c', 'c.tracking_id', '=', 'h.tracking_id')
                ->where('h.business_hub', $businessHub)
                ->where('h.service_center', $serviceCenter)
                ->where('h.status', '0')
                ->whereNull('h.deleted_at')
                ->whereNull('h.map_id')
                ->where(fn($q) => $q->whereNull('h.account_no')->orWhere('h.account_no', ''))
                ->whereBetween('h.created_at', [$from, $to])
                ->whereBetween('a.created_at', [$from, $to])
                ->whereBetween('c.created_at', [$from, $to])
                ->where('a.id', '<', $nextMonthFirstId)
                ->orderBy('h.updated_at')
                ->orderBy('h.id')
                ->get([
                    'a.id as account_id', 'a.tracking_id', 'a.created_at as account_created_at',
                    'c.id as continue_id', 'c.customer_id as continue_customer_id', 'c.created_at as continue_created_at',
                    'h.id as house_id', 'h.customer_id as house_customer_id', 'h.created_at as house_created_at',
                ]);

            $this->donorPools[$key] = $candidates
                ->filter(fn($d) => $this->isSafeDonor($d))
                ->map(fn($d) => (array) $d)
                ->values()
                ->all();
        }

        return array_shift($this->donorPools[$key]);
    }

    private function isSafeDonor(object $d): bool
    {
        $accountId = (string) $d->account_id;
        $houseId = (string) $d->house_id;

        if ((string) $d->continue_customer_id !== $accountId || (string) $d->house_customer_id !== $accountId) {
            return false;
        }

        // Exactly one row per table for this application, by tracking ID or by customer_id
        $onlyOne = fn($table, $byCustomer = true) => DB::table($table)
            ->where(function ($q) use ($d, $accountId, $byCustomer) {
                $q->where('tracking_id', $d->tracking_id);
                if ($byCustomer) {
                    $q->orWhere('customer_id', $accountId);
                }
            })
            ->count() === 1;

        return $onlyOne('account_creations', false)
            && $onlyOne('continue_account_creations')
            // counts soft-deleted houses too, which would otherwise keep pointing at the old account id
            && $onlyOne('upload_houses')
            && DB::table('pending_account_creations')->where('upload_houses_id', $houseId)->doesntExist()
            && DB::table('technical_evaluations')->where('upload_houses_id', $houseId)->doesntExist()
            // log module_id is always an upload_houses id (DTM, Billing, LatLong...)
            && DB::table('ibedcpaylogs')->where('module_id', $houseId)->doesntExist()
            && DB::table('msms_payloads')->where('customer_id', $houseId)->doesntExist()
            && DB::table('customer_accounts')->where('customer_id', $accountId)->doesntExist()
            && DB::table('upload_account_creations')->where('customer_id', $accountId)->doesntExist();
    }

    /**
     * Copy the donor's three rows to new IDs (everything else unchanged), then hard-delete the old rows.
     * Re-checks the donor first in case it changed since the simulation.
     */
    private function moveDonor(array $donor): array
    {
        $house = DB::table('upload_houses')->where('id', $donor['house_id'])->lockForUpdate()->first();
        $account = DB::table('account_creations')->where('id', $donor['account_id'])->lockForUpdate()->first();
        $continue = DB::table('continue_account_creations')->where('id', $donor['continue_id'])->lockForUpdate()->first();

        if (!$house || !$account || !$continue || $house->status !== '0' || $house->deleted_at !== null
            || !$this->isSafeDonor((object) ($donor + ['continue_customer_id' => $continue->customer_id, 'house_customer_id' => $house->customer_id]))) {
            throw new \RuntimeException("Donor {$donor['tracking_id']} changed since the simulation - re-run the simulation");
        }

        $copy = fn($row) => array_diff_key((array) $row, ['id' => true]);

        // Delete first: account_creations has a unique index on (tracking_id, phone, email), so the copy can't
        // exist next to the original. Safe - the rows are already in memory and this runs inside the transaction.
        // Hard delete (query builder ignores SoftDeletes) so the old IDs are free.
        DB::table('upload_houses')->where('id', $donor['house_id'])->delete();
        DB::table('continue_account_creations')->where('id', $donor['continue_id'])->delete();
        DB::table('account_creations')->where('id', $donor['account_id'])->delete();

        $newAccount = DB::table('account_creations')->insertGetId($copy($account));
        $newContinue = DB::table('continue_account_creations')->insertGetId(['customer_id' => (string) $newAccount] + $copy($continue));
        $newHouse = DB::table('upload_houses')->insertGetId(['customer_id' => (string) $newAccount] + $copy($house));

        return ['account' => $newAccount, 'continue' => $newContinue, 'house' => $newHouse];
    }

    private function insertWithId(string $table, int $id, array $row): void
    {
        DB::unprepared("SET IDENTITY_INSERT [{$table}] ON");
        try {
            DB::table($table)->insert(['id' => $id] + $row);
        } finally {
            DB::unprepared("SET IDENTITY_INSERT [{$table}] OFF");
        }
    }

    /**
     * Billing user (from the users table) who evaluates this business hub.
     * Weighted by how many of the hub's houses each billing user evaluated in that month.
     */
    private function evaluatorFor(string $businessHub, Carbon $date): ?string
    {
        $key = $businessHub . '|' . $date->format('Y-m');

        if (!isset($this->evaluatorCache[$key])) {
            $this->evaluatorCache[$key] = DB::table('upload_houses')
                ->join('users', 'users.email', '=', 'upload_houses.evaluated_by')
                ->where('users.authority', 'billing')
                ->where('upload_houses.business_hub', $businessHub)
                ->whereBetween('upload_houses.created_at', [$date->copy()->startOfMonth(), $date->copy()->endOfMonth()])
                ->groupBy('users.email')
                ->orderBy('users.email')
                ->selectRaw('users.email, COUNT(*) AS total')
                ->pluck('total', 'email')
                ->all();
        }

        $weights = $this->evaluatorCache[$key];
        if (empty($weights)) {
            return null;
        }

        $pick = mt_rand(1, array_sum($weights));
        foreach ($weights as $email => $total) {
            $pick -= $total;
            if ($pick <= 0) {
                return $email;
            }
        }
        return array_key_last($weights);
    }

    /**
     * Next free tracking ID for that date, checking the DB and IDs already used in this run.
     */
    private function trackingId(Carbon $date): string
    {
        $id = (new UniqueNo)->generate(
            // Check all three tables: a few orphan houses keep tracking IDs whose account was deleted
            fn($no) => isset($this->reservedTrackingIds[$no])
                || DB::table('account_creations')->where('tracking_id', $no)->exists()
                || DB::table('continue_account_creations')->where('tracking_id', $no)->exists()
                || DB::table('upload_houses')->where('tracking_id', $no)->exists(),
            8, true, 'IBD', $date->timestamp
        );

        $this->reservedTrackingIds[$id] = true;
        return $id;
    }

    /**
     * Split rows evenly across the months in file order; random weekday 08:00-17:00, ascending within each month.
     */
    private function backdates(int $count, array $months, int $year): array
    {
        $perMonth = (int) ceil($count / count($months));
        $dates = [];

        foreach ($months as $idx => $month) {
            $n = min($perMonth, $count - count($dates));
            $batch = [];
            $start = Carbon::create($year, $month, 1);
            for ($i = 0; $i < $n; $i++) {
                do {
                    $d = $start->copy()->day(mt_rand(1, $start->daysInMonth));
                } while ($d->isWeekend());
                $batch[] = $d->setTime(mt_rand(8, 16), mt_rand(0, 59), mt_rand(0, 59));
            }
            usort($batch, fn($a, $b) => $a <=> $b);
            array_push($dates, ...$batch);
        }

        return $dates;
    }

    private function tariffId(string $code): ?string
    {
        if ($code === '') {
            return null;
        }
        if (!array_key_exists($code, $this->tariffCache)) {
            $this->tariffCache[$code] = optional(NewTarrif::where('OldTariffCode', $code)->first())->TariffID;
        }
        return $this->tariffCache[$code] !== null ? (string) $this->tariffCache[$code] : null;
    }

    /**
     * Read CSV/XLSX into rows keyed by lower-cased header.
     */
    private function readSheet(string $file): array
    {
        $sheet = IOFactory::load($file)->getActiveSheet()->toArray(null, true, false, false);
        $headers = array_map(fn($h) => strtolower(trim((string) $h)), array_shift($sheet));

        $rows = [];
        foreach ($sheet as $line) {
            if (count(array_filter($line, fn($v) => $v !== null && $v !== '')) === 0) {
                continue;
            }
            $line = array_map(fn($v) => is_float($v) && floor($v) == $v ? number_format($v, 0, '', '') : $v, $line);
            $rows[] = array_combine($headers, array_pad(array_slice($line, 0, count($headers)), count($headers), null));
        }
        return $rows;
    }

    private function clean($value): string
    {
        $value = (string) $value;
        if (!mb_check_encoding($value, 'UTF-8')) {
            $value = mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
        }
        // Broken apostrophes (e.g. "Bale�s") become a plain apostrophe
        $value = str_replace(["\u{FFFD}", "\u{2019}", "\u{2018}"], "'", $value);
        return trim(preg_replace('/\s+/', ' ', $value));
    }

    private function phone($value): string
    {
        $digits = preg_replace('/\D/', '', (string) $value);
        if (strlen($digits) === 10) {
            $digits = '0' . $digits;
        }
        if (str_starts_with($digits, '234') && strlen($digits) === 13) {
            $digits = '0' . substr($digits, 3);
        }
        return $digits;
    }

    /**
     * One CSV per table with every column that would be inserted, plus the already-existing rows.
     */
    private function export(array $plans, string $dir): void
    {
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $create = array_filter($plans, fn($p) => !$p['skip']);
        $write = function (string $name, array $rows) use ($dir) {
            $fh = fopen("{$dir}/{$name}.csv", 'w');
            if ($rows) {
                fputcsv($fh, array_keys(reset($rows)));
                foreach ($rows as $row) {
                    fputcsv($fh, array_map(fn($v) => $v instanceof Carbon ? $v->format('Y-m-d H:i:s') : $v, $row));
                }
            }
            fclose($fh);
        };

        foreach (['account_creations', 'continue_account_creations', 'upload_houses'] as $table) {
            $write($table, array_map(function ($p) use ($table) {
                $row = $p[$table];
                $idKey = ['account_creations' => 'account_id', 'continue_account_creations' => 'continue_id', 'upload_houses' => 'house_id'][$table];
                $ids = ['id' => $p['donor'][$idKey] ?? '(new id)'];
                if ($table !== 'account_creations') {
                    $ids['customer_id'] = $p['donor']['account_id'] ?? '(new account_creations.id)';
                }
                return ['sheet_sn' => $p['sn']] + $ids + $row;
            }, $create));
        }

        $existing = [];
        foreach (array_filter($plans, fn($p) => $p['skip']) as $p) {
            foreach ($p['matches'] as [$field, $value, $table, $trackingId]) {
                $existing[] = [
                    'sheet_sn' => $p['sn'],
                    'name' => trim($p['account_creations']['surname'] . ' ' . $p['account_creations']['firstname'] . ' ' . $p['account_creations']['other_name']),
                    'found_in' => $table, 'matched_on' => $field, 'value' => $value, 'existing_tracking_id' => $trackingId,
                ];
            }
        }
        $write('already_exist', $existing);

        $write('id_reuse', array_map(fn($p) => [
            'sheet_sn' => $p['sn'],
            'new_tracking_id' => $p['account_creations']['tracking_id'],
            'service_center' => $p['upload_houses']['service_center'],
            'uses' => $p['donor'] ? 'donor IDs' : 'new IDs',
            'donor_tracking_id' => $p['donor']['tracking_id'] ?? '',
            'account_creations_id' => $p['donor']['account_id'] ?? '',
            'continue_account_creations_id' => $p['donor']['continue_id'] ?? '',
            'upload_houses_id' => $p['donor']['house_id'] ?? '',
            'donor_account_created_at' => isset($p['donor']) ? substr($p['donor']['account_created_at'], 0, 19) : '',
            'new_account_created_at' => $p['account_creations']['created_at']->format('Y-m-d H:i:s'),
        ], array_values($create)));

        $this->info("Full simulated rows written to {$dir}");
    }

    private function display(array $plans): void
    {
        $fmt = fn($d) => $d->format('Y-m-d H:i:s');
        $newId = '(new id)';
        $id = fn($p, $key) => $p['donor'][$key] ?? $newId;
        $all = $plans;
        $existing = array_filter($plans, fn($p) => $p['skip']);
        $plans = array_values(array_filter($plans, fn($p) => !$p['skip']));

        $this->info('=== WILL BE CREATED: ' . count($plans) . ' rows ===');

        $this->info('=== account_creations ===');
        $this->table(
            ['S/N', 'id', 'tracking_id', 'surname', 'firstname', 'other_name', 'phone', 'email', 'account_no', 'status', 'region', 'created_at = updated_at'],
            array_map(fn($p) => [
                $p['sn'], $id($p, 'account_id'), ...array_map(fn($k) => $p['account_creations'][$k],
                    ['tracking_id', 'surname', 'firstname', 'other_name', 'phone', 'email', 'account_no', 'status', 'region']),
                $fmt($p['account_creations']['created_at']),
            ], $plans)
        );

        $this->info('=== continue_account_creations ===');
        $this->table(
            ['S/N', 'id', 'customer_id', 'tracking_id', 'nin_number', 'landlord_surname', 'landlord_othernames', 'landlord_telephone', 'landlord_email', 'id_type', 'lat', 'lng', 'created_at = updated_at'],
            array_map(fn($p) => [
                $p['sn'], $id($p, 'continue_id'), $id($p, 'account_id'), ...array_map(fn($k) => $p['continue_account_creations'][$k],
                    ['tracking_id', 'nin_number', 'landlord_surname', 'landlord_othernames', 'landlord_telephone', 'landlord_email', 'landlord_personal_identification', 'latitude', 'longitude']),
                $fmt($p['continue_account_creations']['created_at']),
            ], $plans)
        );

        $this->info('=== upload_houses ===');
        $this->table(
            ['S/N', 'id', 'customer_id', 'tracking_id', 'lecan_link', 'house_no', 'full_address', 'lga', 'region', 'business_hub', 'service_center', 'dss', 'account_no', 'status', 'tarrif', 'type_of_premise', 'premise', 'evaluated_by', 'paid_for_meter', 'lat', 'lng', 'created_at = updated_at'],
            array_map(fn($p) => [
                $p['sn'], $id($p, 'house_id'), $id($p, 'account_id'), ...array_map(fn($k) => $p['upload_houses'][$k],
                    ['tracking_id', 'lecan_link', 'house_no', 'full_address', 'lga', 'region', 'business_hub', 'service_center', 'dss', 'account_no', 'status', 'tarrif', 'type_of_premise', 'use_of_premise', 'evaluated_by', 'paid_for_meter', 'latitude', 'longitude']),
                $fmt($p['upload_houses']['created_at']),
            ], $plans)
        );

        $this->newLine();
        $swaps = array_filter($plans, fn($p) => $p['donor']);
        $this->info('=== ID REUSE: ' . count($swaps) . ' records reuse donor IDs, ' . (count($plans) - count($swaps)) . ' get new IDs ===');
        $this->line('Each donor application keeps all its data and tracking ID, but moves to new IDs at the end of each table.');
        $this->table(
            ['S/N', 'service_center', 'donor tracking_id', 'reused account id', 'reused continue id', 'reused house id', 'donor created_at', 'our created_at'],
            array_map(fn($p) => $p['donor'] ? [
                $p['sn'], $p['upload_houses']['service_center'], $p['donor']['tracking_id'],
                $p['donor']['account_id'], $p['donor']['continue_id'], $p['donor']['house_id'],
                substr($p['donor']['account_created_at'], 0, 19), $fmt($p['account_creations']['created_at']),
            ] : [
                $p['sn'], $p['upload_houses']['service_center'], 'no donor - new IDs', '-', '-', '-', '-', $fmt($p['account_creations']['created_at']),
            ], $plans)
        );

        if ($existing) {
            $this->newLine();
            $this->warn('=== ALREADY EXIST - NOT CREATED: ' . count($existing) . ' rows (grouped by the table they were found in) ===');

            foreach (['account_creations', 'continue_account_creations', 'upload_houses', 'this file'] as $table) {
                $lines = [];
                foreach ($existing as $p) {
                    foreach ($p['matches'] as [$field, $value, $foundIn, $trackingId]) {
                        if ($foundIn !== $table) {
                            continue;
                        }
                        $lines[] = [
                            $p['sn'],
                            trim($p['account_creations']['surname'] . ' ' . $p['account_creations']['firstname'] . ' ' . $p['account_creations']['other_name']),
                            $field, $value, $trackingId,
                        ];
                    }
                }
                if (!$lines) {
                    $this->line("  {$table}: no matches");
                    continue;
                }
                $label = $table === 'this file' ? 'Duplicates inside the uploaded file' : "Found in {$table}";
                $this->warn("--- {$label} (" . count(array_unique(array_column($lines, 0))) . ' rows) ---');
                $this->table(['S/N', 'Name in file', 'Matched on', 'Value', $table === 'this file' ? 'Same as' : 'Existing tracking_id'], $lines);
            }
        }

        $flagged = array_filter($plans, fn($p) => !empty($p['warnings']));
        if ($flagged) {
            $this->warn('=== Warnings ===');
            $this->table(['S/N', 'Name', 'Warning'], array_map(fn($p) => [
                $p['sn'],
                $p['account_creations']['surname'] . ' ' . $p['account_creations']['firstname'],
                implode('; ', $p['warnings']),
            ], $flagged));
        }

        $count = fn($m) => count(array_filter($plans, fn($p) => !$p['skip'] && (int) $p['account_creations']['created_at']->month === $m));
        $this->info(sprintf(
            'Rows: %d | to create: %d | already exist: %d | with account no: %d | per month: %s',
            count($all),
            count(array_filter($plans, fn($p) => !$p['skip'])),
            count($existing),
            count(array_filter($plans, fn($p) => !$p['skip'] && $p['account_creations']['account_no'])),
            implode(', ', array_map(fn($m) => Carbon::create(null, $m, 1)->format('M') . '=' . $count($m), array_unique(array_map(fn($p) => (int) $p['account_creations']['created_at']->month, $all))))
        ));
    }
}
