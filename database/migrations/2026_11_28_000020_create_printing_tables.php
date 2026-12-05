<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Printer thermal jaringan (LAN, port 9100). Satu cabang boleh punya beberapa printer dengan peran berbeda.
        Schema::create('printers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $t->string('name', 60);
            $t->string('role', 20);                 // cashier | kitchen_food | kitchen_drink | kitchen_all
            $t->string('host', 100);                // IP atau nama host di jaringan restoran
            $t->unsignedSmallInteger('port')->default(9100);
            $t->unsignedSmallInteger('paper')->default(80); // 58 | 80 mm
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->index(['branch_id', 'role']);
        });

        // Antrean + riwayat cetak. payload = byte ESC/POS (base64), content = pratinjau teks untuk dibaca manusia.
        Schema::create('print_jobs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $t->foreignId('printer_id')->nullable()->constrained('printers')->nullOnDelete();
            $t->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $t->string('kind', 20);                 // kitchen | receipt | recap | test
            $t->string('role', 20)->nullable();     // peran printer yang dituju (untuk kirim ulang bila printer dipindah)
            $t->string('title', 140);
            $t->text('content');
            $t->longText('payload');
            $t->string('status', 12)->default('pending'); // pending | done | failed
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->string('last_error', 255)->nullable();
            $t->timestamp('printed_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['status', 'created_at']);
            $t->index(['order_id', 'kind']);
        });

        // Stasiun dapur untuk kategori menu: dipakai memisahkan struk dapur (makanan / minuman). NULL = makanan.
        Schema::table('categories', function (Blueprint $t) {
            $t->string('station', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('categories', fn (Blueprint $t) => $t->dropColumn('station'));
        Schema::dropIfExists('print_jobs');
        Schema::dropIfExists('printers');
    }
};
