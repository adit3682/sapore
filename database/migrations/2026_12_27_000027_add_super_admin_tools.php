<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Catatan audit Super Admin dan riwayat backup. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('action', 60);
            $t->json('details')->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['action', 'created_at']);
        });

        Schema::create('backup_runs', function (Blueprint $t) {
            $t->id();
            $t->string('trigger', 12);                  // schedule | manual | pre-restore
            $t->string('status', 10)->default('running'); // running | ok | partial | failed
            $t->string('filename')->nullable();
            $t->unsignedBigInteger('size_bytes')->nullable();
            $t->string('drive_file_id')->nullable();
            $t->text('error')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_runs');
        Schema::dropIfExists('audit_logs');
    }
};
