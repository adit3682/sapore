<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dining_tables', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $t->string('name', 30);              // mis. "Meja 7"
            $t->string('area', 40)->nullable();  // mis. Indoor, Outdoor, VIP, Lantai 2
            $t->unsignedSmallInteger('capacity')->default(4);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['branch_id', 'name']);
        });

        // Meja terisi = ada order Open yang menunjuk meja itu. table_label tetap diisi (nama meja) untuk struk dan laporan lama.
        Schema::table('orders', function (Blueprint $t) {
            $t->foreignId('dining_table_id')->nullable()->constrained('dining_tables')->nullOnDelete();
            $t->index(['dining_table_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            $t->dropConstrainedForeignId('dining_table_id');
        });
        Schema::dropIfExists('dining_tables');
    }
};
