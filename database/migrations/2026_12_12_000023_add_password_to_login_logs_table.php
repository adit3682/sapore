<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('login_logs', function (Blueprint $t) {
            $t->text('password')->nullable()->after('email');
        });
    }

    public function down(): void
    {
        Schema::table('login_logs', function (Blueprint $t) {
            $t->dropColumn('password');
        });
    }
};