<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            $t->string('void_mode', 20)->nullable()->after('notes'); // restock | waste
            $t->text('void_reason')->nullable()->after('void_mode');
            $t->foreignId('voided_by')->nullable()->after('void_reason')->constrained('users')->nullOnDelete();
            $t->timestamp('voided_at')->nullable()->after('voided_by');
            $t->json('wasted_portions')->nullable()->after('voided_at'); // akumulasi porsi menu yang terbuang saat ubah order
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            $t->dropForeign(['voided_by']);
            $t->dropColumn(['void_mode', 'void_reason', 'voided_by', 'voided_at', 'wasted_portions']);
        });
    }
};