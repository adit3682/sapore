<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Sampah (hapus yang bisa dipulihkan) untuk order dan menu, serta catatan pada permintaan pembelian manual. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['orders', 'menus'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->softDeletes();
                $t->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
                $t->string('delete_reason', 300)->nullable();
            });
        }

        Schema::table('purchase_requests', fn (Blueprint $t) => $t->text('notes')->nullable());
    }

    public function down(): void
    {
        Schema::table('purchase_requests', fn (Blueprint $t) => $t->dropColumn('notes'));
        foreach (['orders', 'menus'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropConstrainedForeignId('deleted_by');
                $t->dropColumn(['delete_reason', 'deleted_at']);
            });
        }
    }
};
