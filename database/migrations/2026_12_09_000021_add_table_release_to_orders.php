<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Order yang sudah dibayar tetap "menahan" mejanya (pelanggan masih duduk) sampai meja dikosongkan.
        Schema::table('orders', function (Blueprint $t) {
            $t->timestamp('table_released_at')->nullable();
            $t->index(['dining_table_id', 'status', 'table_released_at'], 'orders_table_hold_idx');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            $t->dropIndex('orders_table_hold_idx');
            $t->dropColumn('table_released_at');
        });
    }
};
