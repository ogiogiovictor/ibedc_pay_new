<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Rows stored before the type column existed: ProgrammeOldAccounts always
        // stored region "old_accounts", everything else came from ProgrammeDirespMeters.
        DB::table('store_disrep_meters')->whereNull('type')->where('region', 'old_accounts')->update(['type' => 'map']);
        DB::table('store_disrep_meters')->whereNull('type')->update(['type' => 'disrep']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        //
    }
};
