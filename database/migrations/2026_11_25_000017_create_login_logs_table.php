<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('login_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('email')->nullable(); // email yang dicoba (berguna untuk percobaan gagal dengan akun tak dikenal)
            $t->string('event', 20)->index(); // login | failed
            $t->string('channel', 10)->default('web'); // web (panel) | api (aplikasi kasir)
            $t->string('ip', 45)->nullable();
            $t->string('user_agent', 255)->nullable();
            $t->string('device_name', 100)->nullable(); // nama perangkat dari aplikasi kasir
            $t->string('note', 100)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['user_id', 'created_at']);
        });

        // Ringkasan cepat "login terakhir" supaya halaman pemantauan tidak perlu menelusuri seluruh log.
        Schema::table('users', function (Blueprint $t) {
            $t->timestamp('last_login_at')->nullable();
            $t->string('last_login_ip', 45)->nullable();
            $t->string('last_login_channel', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn(['last_login_at', 'last_login_ip', 'last_login_channel']);
        });
        Schema::dropIfExists('login_logs');
    }
};
