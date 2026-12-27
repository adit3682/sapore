<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Isi voided_at order void lama dari updated_at agar tampil di rekap harian. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('orders')
            ->where('status', 'void')
            ->whereNull('voided_at')
            ->update(['voided_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        // Backfill data tidak di-rollback.
    }
};
