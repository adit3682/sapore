<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Layar Dapur/Bar: tiket per stasiun, catatan per item, nama pemesan, dan siapa yang membayar. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            $t->string('customer_name', 80)->nullable()->after('table_label');
            $t->foreignId('paid_by')->nullable()->after('cashier_id')->constrained('users')->nullOnDelete();
        });

        Schema::table('order_items', function (Blueprint $t) {
            $t->string('notes', 255)->nullable()->after('name');
        });

        Schema::create('kitchen_tickets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->constrained()->cascadeOnDelete();
            $t->string('station', 10);                 // food (Dapur) | drink (Bar)
            $t->string('status', 12)->default('new');  // new | preparing | ready | done | cancelled
            $t->json('lines');                         // isi tiket saat ini
            $t->json('changes')->nullable();           // perubahan sejak dilihat stasiun (tampil sebagai peringatan)
            $t->timestamp('changed_at')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('ready_at')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->timestamps();
            $t->unique(['order_id', 'station']);
            $t->index(['station', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kitchen_tickets');
        Schema::table('order_items', fn (Blueprint $t) => $t->dropColumn('notes'));
        Schema::table('orders', function (Blueprint $t) {
            $t->dropConstrainedForeignId('paid_by');
            $t->dropColumn('customer_name');
        });
    }
};
