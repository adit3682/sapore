<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tujuan pembayaran non-tunai yang ditampilkan kasir setelah memilih metode: QRIS (gambar barcode), rekening bank, catatan kartu/EDC.
        Schema::create('payment_accounts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->nullable()->constrained()->cascadeOnDelete(); // NULL = berlaku di semua cabang
            $t->string('method', 20);                  // qris | transfer | card
            $t->string('label', 60);                   // mis. "QRIS Toko", "BCA"
            $t->string('account_number', 40)->nullable();
            $t->string('account_name', 80)->nullable(); // atas nama
            $t->string('image_path')->nullable();       // gambar QRIS/QR, relatif terhadap disk "public"
            $t->string('note', 255)->nullable();
            $t->unsignedSmallInteger('sort')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->index(['method', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_accounts');
    }
};
