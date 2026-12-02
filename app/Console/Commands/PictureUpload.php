<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Fills the empty picture on upload_houses records (status 4, picture = '') left by app:account-recreation.
 *
 * A record gets a picture only when the same customer (matched by NIN, phone or email) has another
 * application whose house already has a picture. The picture used comes from the strongest match
 * (NIN, then phone + email, then phone, then email), and the most recent house within that.
 * On --commit the picture file is copied to a new random name, so each record has its own file.
 *
 * Runs as a simulation by default. Pass --commit to write to the database.
 */
class PictureUpload extends Command
{
    protected $signature = 'app:picture-upload
                            {--export= : CSV file to write the simulated result to (defaults to storage/app/picture-upload/simulation-<time>.csv)}
                            {--commit : Copy the pictures and update the records. Without it, nothing is saved}';

    protected $description = 'Fill missing upload_houses pictures (status 4) from the same customer\'s other applications';

    private const FOLDER = 'customers/pictures';

    private array $reservedPaths = [];

    public function handle()
    {
        $commit = (bool) $this->option('commit');

        $affected = $this->affected();
        $this->info("Records with status 4 and no picture: {$affected->count()}");
        if ($affected->isEmpty()) {
            return self::SUCCESS;
        }

        $plans = $this->plan($affected);
        $matched = array_filter($plans, fn($p) => $p['source_house_id']);

        $this->export($plans);
        $this->summary($plans);

        if (!$commit) {
            $this->newLine();
            $this->warn('SIMULATION ONLY - nothing was saved. Run again with --commit to update ' . count($matched) . ' records.');
            return self::SUCCESS;
        }

        if (!$this->confirm('Copy pictures and update ' . count($matched) . ' upload_houses records?')) {
            return self::SUCCESS;
        }

        $copied = [];
        try {
            DB::transaction(function () use ($matched, &$copied) {
                foreach ($matched as $plan) {
                    if (!Storage::disk('public')->copy($plan['source_picture'], $plan['new_picture'])) {
                        throw new \RuntimeException("Could not copy {$plan['source_picture']} to {$plan['new_picture']}");
                    }
                    $copied[] = $plan['new_picture'];

                    // Query builder, not Eloquent, so updated_at is not touched.
                    // Only touch the record if it is still empty, in case it was fixed in the meantime.
                    $updated = DB::table('upload_houses')
                        ->where('id', $plan['house_id'])
                        ->where('status', '4')
                        ->where('picture', '')
                        ->update(['picture' => $plan['new_picture']]);

                    if ($updated !== 1) {
                        throw new \RuntimeException("House {$plan['house_id']} ({$plan['tracking_id']}) is no longer status 4 with an empty picture");
                    }

                    // updated_at must be exactly what it was before; otherwise roll everything back
                    $after = DB::table('upload_houses')->where('id', $plan['house_id'])->value('updated_at');
                    if ($after != $plan['updated_at']) {
                        throw new \RuntimeException("updated_at changed on house {$plan['house_id']} ({$plan['updated_at']} -> {$after})");
                    }
                }
            });
        } catch (\Throwable $e) {
            // Rolled back: remove the copies so no orphan files are left
            Storage::disk('public')->delete($copied);
            $this->error('Nothing was saved: ' . $e->getMessage());
            return self::FAILURE;
        }

        $this->info('Done. Updated ' . count($matched) . ' records.');
        return self::SUCCESS;
    }

    /**
     * upload_houses records with status 4 and an empty picture, with the customer's details.
     */
    private function affected(): Collection
    {
        return DB::table('upload_houses as h')
            ->leftJoin('account_creations as a', 'a.tracking_id', '=', 'h.tracking_id')
            ->leftJoin('continue_account_creations as c', 'c.tracking_id', '=', 'h.tracking_id')
            ->whereNull('h.deleted_at')
            ->where('h.status', '4')
            ->where('h.picture', '')
            ->select(
                'h.id as house_id', 'h.tracking_id', 'h.account_no', 'h.business_hub', 'h.service_center', 'h.updated_at',
                'a.surname', 'a.firstname', 'a.phone', 'a.email', 'c.nin_number'
            )
            ->orderBy('h.id')
            ->get();
    }

    private function plan(Collection $affected): array
    {
        $nins = $affected->pluck('nin_number')->filter(fn($n) => $n && strlen($n) === 11)->unique()->values()->all();
        $phones = $affected->pluck('phone')->filter()->unique()->values()->all();
        $emails = $affected->pluck('email')->filter(fn($e) => $e && str_contains($e, '@'))->unique()->values()->all();

        // value => [tracking_id, ...] across all applications
        $ninMap = $this->trackingIdsBy('continue_account_creations', 'nin_number', $nins);
        $phoneMap = $this->trackingIdsBy('account_creations', 'phone', $phones);
        $emailMap = $this->trackingIdsBy('account_creations', 'email', $emails);

        $allTrackingIds = [];
        foreach ([$ninMap, $phoneMap, $emailMap] as $map) {
            foreach ($map as $ids) {
                foreach ($ids as $id) {
                    $allTrackingIds[$id] = true;
                }
            }
        }
        $pictured = $this->picturedHouses(array_keys($allTrackingIds));

        $plans = [];
        foreach ($affected as $r) {
            $byNin = $this->others($ninMap, $r->nin_number, $r->tracking_id, $pictured);
            $byPhone = $this->others($phoneMap, $r->phone, $r->tracking_id, $pictured);
            $byEmail = $this->others($emailMap, $r->email, $r->tracking_id, $pictured);

            // Strongest match first
            $candidates = [];
            $via = '';
            foreach ([
                'nin' => $byNin,
                'phone+email' => array_values(array_intersect($byPhone, $byEmail)),
                'phone' => $byPhone,
                'email' => $byEmail,
            ] as $key => $ids) {
                if ($ids) {
                    $candidates = $ids;
                    $via = $key;
                    break;
                }
            }

            $source = null;
            foreach ($candidates as $trackingId) {
                $house = $pictured[$trackingId];
                if (!$source || $house->id > $source->id) {
                    $source = $house;
                }
            }

            $matchedOn = array_keys(array_filter(['nin' => $byNin, 'phone' => $byPhone, 'email' => $byEmail]));

            $plans[] = [
                'house_id' => $r->house_id,
                'tracking_id' => $r->tracking_id,
                'account_no' => $r->account_no,
                'customer_name' => trim("{$r->surname} {$r->firstname}"),
                'business_hub' => $r->business_hub,
                'service_center' => $r->service_center,
                'nin' => $r->nin_number,
                'phone' => $r->phone,
                'email' => $r->email,
                'matched_on' => implode('+', $matchedOn),
                'picture_taken_via' => $via,
                'other_pictured_applications' => count(array_unique(array_merge($byNin, $byPhone, $byEmail))),
                'source_house_id' => $source->id ?? null,
                'source_tracking_id' => $source->tracking_id ?? null,
                'source_customer_name' => $source ? trim("{$source->surname} {$source->firstname}") : null,
                'source_account_no' => $source->account_no ?? null,
                'source_picture' => $source->picture ?? null,
                'new_picture' => $source ? $this->newPicturePath($source->picture) : null,
                'updated_at' => $r->updated_at,
            ];
        }

        return $plans;
    }

    /**
     * Other tracking IDs (not this record's own) sharing the value and having a pictured house.
     */
    private function others(array $map, ?string $value, string $self, array $pictured): array
    {
        if (!$value || !isset($map[$value])) {
            return [];
        }
        return array_values(array_unique(array_filter(
            $map[$value],
            fn($t) => $t !== $self && isset($pictured[$t])
        )));
    }

    private function trackingIdsBy(string $table, string $column, array $values): array
    {
        $map = [];
        // SQL Server allows ~2100 parameters per query
        foreach (array_chunk($values, 1000) as $chunk) {
            foreach (DB::table($table)->whereIn($column, $chunk)->select($column, 'tracking_id')->get() as $row) {
                $map[$row->$column][] = $row->tracking_id;
            }
        }
        return $map;
    }

    /**
     * tracking_id => most recent house with a picture whose file exists on disk.
     */
    private function picturedHouses(array $trackingIds): array
    {
        $houses = [];
        foreach (array_chunk($trackingIds, 1000) as $chunk) {
            $rows = DB::table('upload_houses as h')
                ->leftJoin('account_creations as a', 'a.tracking_id', '=', 'h.tracking_id')
                ->whereNull('h.deleted_at')
                ->whereIn('h.tracking_id', $chunk)
                ->where('h.picture', 'like', self::FOLDER . '/%')
                ->select('h.id', 'h.tracking_id', 'h.picture', 'h.account_no', 'a.surname', 'a.firstname')
                ->orderByDesc('h.id')
                ->get();

            foreach ($rows as $row) {
                if (isset($houses[$row->tracking_id]) || !Storage::disk('public')->exists($row->picture)) {
                    continue;
                }
                $houses[$row->tracking_id] = $row;
            }
        }
        return $houses;
    }

    /**
     * customers/pictures/<40 random chars>.<ext>, same format as Laravel's stored uploads.
     */
    private function newPicturePath(string $source): string
    {
        $ext = strtolower(pathinfo($source, PATHINFO_EXTENSION)) ?: 'jpg';
        do {
            $path = self::FOLDER . '/' . Str::random(40) . ".{$ext}";
        } while (isset($this->reservedPaths[$path]) || Storage::disk('public')->exists($path));

        $this->reservedPaths[$path] = true;
        return $path;
    }

    private function export(array $plans): void
    {
        $file = $this->option('export') ?: storage_path('app/picture-upload/simulation-' . now()->format('Ymd-His') . '.csv');
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0775, true);
        }

        $out = fopen($file, 'w');
        fputcsv($out, array_merge(['will_update'], array_keys($plans[0])));
        foreach ($plans as $p) {
            fputcsv($out, array_merge([$p['source_house_id'] ? 'YES' : 'NO'], array_map(
                // Keep long numbers as text in Excel
                fn($v) => is_string($v) && preg_match('/^\d{10,}$/', $v) ? "'{$v}" : $v,
                array_values($p)
            )));
        }
        fclose($out);

        $this->info("Simulation exported to {$file}");
    }

    private function summary(array $plans): void
    {
        $matched = array_filter($plans, fn($p) => $p['source_house_id']);
        $via = array_count_values(array_column($matched, 'picture_taken_via'));
        $names = count(array_filter($matched, fn($p) => strcasecmp($p['customer_name'], $p['source_customer_name']) === 0));

        $this->table(['', 'Records'], [
            ['Will get a picture', count($matched)],
            ['No match - left as is', count($plans) - count($matched)],
            ['Picture taken via NIN', $via['nin'] ?? 0],
            ['Picture taken via phone + email', $via['phone+email'] ?? 0],
            ['Picture taken via phone only', $via['phone'] ?? 0],
            ['Picture taken via email only', $via['email'] ?? 0],
            ['Source has the same customer name', $names],
        ]);
    }
}
