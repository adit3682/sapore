<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menus', function (Blueprint $t) {
            $t->string('image_path')->nullable(); // relatif terhadap disk "public"
            $t->unsignedInteger('daily_quota')->nullable(); // kuota default per hari; NULL = tidak dibatasi
        });
        Schema::table('packages', function (Blueprint $t) {
            $t->string('image_path')->nullable();
        });

        // Kuota porsi per menu per cabang per hari (mis. Sapi BBQ 11 porsi). Tidak ada baris = tidak dibatasi
        // (kecuali menu punya kuota harian default, maka barisnya dibuat otomatis saat pertama dipakai).
        Schema::create('daily_menu_stocks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $t->foreignId('menu_id')->constrained()->cascadeOnDelete();
            $t->date('stock_date');
            $t->unsignedInteger('quota');
            $t->unsignedInteger('sold')->default(0); // porsi yang sudah dipesan (order Open maupun Paid)
            $t->timestamps();
            $t->unique(['branch_id', 'menu_id', 'stock_date']);
            $t->index(['branch_id', 'stock_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_menu_stocks');
        Schema::table('packages', fn (Blueprint $t) => $t->dropColumn('image_path'));
        Schema::table('menus', fn (Blueprint $t) => $t->dropColumn(['image_path', 'daily_quota']));
    }
};
