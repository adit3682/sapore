<?php

namespace App\Services;

use App\Models\Branch;
use App\Support\Access;
use App\Enums\MovementType;
use App\Enums\OrderStatus;
use App\Enums\Role;
use App\Models\Ingredient;
use App\Models\Menu;
use App\Models\Order;
use App\Models\Package;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Penjualan (POS). Seluruh aturan ada di sini; halaman Kasir web dan API /api/v1 hanya memanggilnya.
 *
 * - Harga SELALU dibaca dari database (klien hanya mengirim jenis, id, jumlah).
 * - Stok bahan berkurang sejak order DISIMPAN (BOM Explosion + StockService). Ubah order = selisihnya saja,
 *   batal (void) = bahan kembali. Bayar tidak memotong lagi.
 * - Kasir tidak boleh terhenti karena stok sistem kosong, jadi pemotongan memakai allow_negative.
 *   Selisihnya terlihat di Stok Bahan dan dikoreksi lewat Stock Opname.
 * - create() dan pay() idempoten (uuid order): pengiriman ulang dari APK yang koneksinya putus-nyambung aman.
 */
class OrderService
{
    public function __construct(
        private readonly BomExplosionService $bom,
        private readonly StockService $stock,
        private readonly MenuCostService $costs,
        private readonly LowStockNotifier $notifier,
    ) {
    }

    public function canSell(?User $user): bool
    {
        if (! $user) {
            return false;
        }
        $role = $user->role instanceof Role ? $user->role : Role::tryFrom((string) $user->role);

        return in_array($role, [Role::Cashier, Role::Manager, Role::Owner], true);
    }

    /**
     * Hitung baris, subtotal, pajak, service, dan total dari daftar [type, id, qty].
     *
     * @param  array<int, array{type: string, id: int|string, qty: int|float|string}>  $lines
     * @param  int|null  $branchId  cabang transaksi (menentukan tarif pajak/service)
     * @return array{lines: array<int, array<string, mixed>>, subtotal: string, tax_rate: string, tax: string, service_rate: string, service: string, total: string}
     */
    public function calculate(array $lines, ?int $branchId = null): array
    {
        $menuIds = collect($lines)->where('type', 'menu')->pluck('id')->unique()->all();
        $packageIds = collect($lines)->where('type', 'package')->pluck('id')->unique()->all();

        $menus = Menu::with('recipe')->whereIn('id', $menuIds)->get()->keyBy('id');
        $packages = Package::with('items.menu.recipe')->whereIn('id', $packageIds)->get()->keyBy('id');

        $out = [];
        $subtotal = '0';

        foreach ($lines as $line) {
            $qty = UnitConverter::normalize($line['qty'] ?? 0);
            if (bccomp($qty, '0', 2) <= 0) {
                throw new InvalidArgumentException('Jumlah item harus lebih dari 0.');
            }

            $type = $line['type'] ?? '';
            $item = match ($type) {
                'menu' => $menus[$line['id']] ?? null,
                'package' => $packages[$line['id']] ?? null,
                default => throw new InvalidArgumentException("Jenis item tidak dikenal: {$type}"),
            };
            if (! $item || ! $item->is_active) {
                throw new InvalidArgumentException('Ada item yang tidak ditemukan atau sudah nonaktif.');
            }

            $price = (string) $item->selling_price;
            $cost = $type === 'menu' ? $this->costs->menuCost($item) : $this->costs->packageCost($item);
            $lineTotal = bcmul($price, $qty, 2);

            $out[] = [
                'type' => $type, 'id' => (int) $line['id'], 'name' => $item->name,
                'unit_price' => $price, 'unit_cost' => $cost, 'qty' => $qty, 'line_total' => $lineTotal,
            ];
            $subtotal = bcadd($subtotal, $lineTotal, 2);
        }

        // tarif: khusus cabang > pengaturan umum > bawaan .env (lihat SettingsService)
        $settings = app(SettingsService::class);
        $taxRate = $settings->taxRate($branchId);
        $serviceRate = $settings->serviceRate($branchId);
        $tax = $this->roundRupiah(bcdiv(bcmul($subtotal, $taxRate, 4), '100', 4));
        $service = $this->roundRupiah(bcdiv(bcmul($subtotal, $serviceRate, 4), '100', 4));

        return [
            'lines' => $out, 'subtotal' => $subtotal,
            'tax_rate' => $taxRate, 'tax' => $tax,
            'service_rate' => $serviceRate, 'service' => $service,
            'total' => bcadd(bcadd($subtotal, $tax, 2), $service, 2),
        ];
    }

    /**
     * Buat order Open. $header: uuid?, order_type?, table_label?, notes?
     *
     * @param  array<string, mixed>  $header
     * @param  array<int, array{type: string, id: int|string, qty: int|float|string}>  $lines
     */
    public function create(array $header, array $lines, User $cashier): Order
    {
        if (! empty($header['uuid']) && ($existing = Order::where('uuid', $header['uuid'])->first())) {
            return $existing->load('items');
        }
        $branchId = $cashier->branch_id;
        $central = Access::isCentral($cashier);
        if (! $branchId && $central) {
            // akun pusat (Owner) memilih cabang transaksi; akun cabang selalu memakai cabangnya sendiri
            $branchId = $header['branch_id'] ?? null;
            if ($branchId && ! Branch::where('is_active', true)->whereKey($branchId)->exists()) {
                $branchId = null;
            }
        }
        if (! $branchId) {
            throw new RuntimeException($central ? 'Pilih cabang untuk transaksi ini.' : 'Akun kasir belum terhubung ke cabang.');
        }
        if (! $lines) {
            throw new InvalidArgumentException('Order harus berisi minimal satu item.');
        }

        $calc = $this->calculate($lines, $branchId);

        $crossings = [];

        $created = DB::transaction(function () use ($header, $calc, $cashier, $branchId, &$crossings) {
            $header = app(TableService::class)->resolve($header, $branchId); // aturan meja (bila diaktifkan)
            $order = Order::create([
                'uuid' => $header['uuid'] ?? null,
                'branch_id' => $branchId,
                'cashier_id' => $cashier->id,
                'order_type' => $header['order_type'] ?? 'dine_in',
                'table_label' => $header['table_label'] ?? null,
                'dining_table_id' => $header['dining_table_id'] ?? null,
                'notes' => $header['notes'] ?? null,
                'status' => OrderStatus::Open,
            ]);
            $order->update(['number' => sprintf('ORD-%s-%05d', now()->format('Y'), $order->id)]);

            $order = $this->fill($order, $calc);
            // porsi menu harian dipesan saat order dibuat; gagal (habis) = seluruh pembuatan order dibatalkan
            app(DailyStockService::class)->reserve($branchId, $order->created_at->toDateString(), $calc['lines'], $order->id);
            $crossings = $this->syncStock($order, $this->needs($order), $cashier->id);

            return $order;
        });

        $this->notifier->notify($crossings);

        // struk dapur bila pengaturan "saat order dibuat"; kegagalan cetak tidak boleh menggagalkan order
        rescue(fn () => app(PrintService::class)->kitchen($created, 'order', $cashier), report: true);

        return $created;
    }

    /** Ganti isi order yang masih Open (dipakai saat order tersimpan dilanjutkan di kasir). */
    public function replaceItems(Order $order, array $lines, array $header = []): Order
    {
        if (! $lines) {
            throw new InvalidArgumentException('Order harus berisi minimal satu item.');
        }
        $calc = $this->calculate($lines, $order->branch_id);
        $before = $order->items()->get()->mapWithKeys(fn ($i) => ["{$i->item_type}:{$i->item_id}" => (float) $i->qty])->all();

        $crossings = [];

        $updated = DB::transaction(function () use ($order, $calc, $header, &$crossings) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $this->assertOpen($order);

            $daily = app(DailyStockService::class);
            $date = $order->created_at->toDateString();
            $daily->release($order->branch_id, $date, $order->items->map(fn ($i) => [
                'type' => $i->item_type, 'id' => $i->item_id, 'qty' => $i->qty,
            ])->all());
            $daily->reserve($order->branch_id, $date, $calc['lines'], $order->id);
            $oldItems = $this->signature($order);

            $order->fill(array_filter([
                'order_type' => $header['order_type'] ?? null,
                'table_label' => $header['table_label'] ?? null,
            ], fn ($v) => $v !== null));
            if (array_key_exists('dining_table_id', $header)) {
                // pemilihan meja dikirim (mungkin kosong): pindah meja / lepas meja; nama meja jadi table_label
                $resolved = app(TableService::class)->resolve($header + ['order_type' => $order->order_type], $order->branch_id, $order->id);
                $order->dining_table_id = $resolved['dining_table_id'] ?? null;
                if (array_key_exists('dining_table_id', $resolved)) {
                    $order->table_label = $resolved['table_label'] ?? null;
                }
            }
            $order->save();
            $order = $this->fill($order, $calc);

            // stok bahan hanya disesuaikan bila isinya berubah (atau order lama yang belum pernah dipotong)
            if ($oldItems !== $this->signature($order) || ! $this->hasMovements($order)) {
                $crossings = $this->syncStock($order, $this->needs($order), auth()->id());
            }

            return $order;
        });

        $this->notifier->notify($crossings);

        // item tambahan ke dapur (hanya pengaturan "saat order dibuat")
        rescue(fn () => app(PrintService::class)->kitchenAdditions($updated, $before), report: true);

        return $updated;
    }

    /**
     * Bayar: status Paid. Stok bahan sudah dipotong saat order disimpan; hanya order lama
     * (dibuat sebelum aturan ini) yang dipotong di sini.
     * Idempoten: order yang sudah Paid dikembalikan apa adanya.
     */
    public function pay(Order $order, string $method, string|int|float|null $amountPaid = null, ?int $userId = null): Order
    {
        if (! in_array($method, ['cash', 'qris', 'card', 'transfer'], true)) {
            throw new InvalidArgumentException('Metode pembayaran tidak dikenal.');
        }

        $crossings = [];

        $paid = DB::transaction(function () use ($order, $method, $amountPaid, $userId, &$crossings) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($order->status === OrderStatus::Paid) {
                return $order;
            }
            $this->assertOpen($order);

            $total = (string) $order->total;
            if ($method === 'cash') {
                $given = UnitConverter::normalize($amountPaid ?? 0);
                if (bccomp($given, $total, 2) < 0) {
                    throw new RuntimeException('Uang yang diterima kurang dari total pembayaran.');
                }
                $change = bcsub($given, $total, 2);
            } else {
                $given = $total;
                $change = '0.00';
            }

            if (! $this->hasMovements($order)) {
                $crossings = $this->syncStock($order, $this->needs($order), $userId);
            }

            $order->update([
                'status' => OrderStatus::Paid,
                'payment_method' => $method,
                'amount_paid' => $given,
                'change_amount' => $change,
                'paid_at' => now(),
            ]);

            return $order;
        });

        $this->notifier->notify($crossings); // setelah transaksi selesai; tidak pernah menggagalkan pembayaran

        return $paid->load('items');
    }

    /** Batalkan order yang belum dibayar. Order Paid tidak bisa dibatalkan di sini (butuh alur retur). */
    public function void(Order $order): Order
    {
        return DB::transaction(function () use ($order) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $this->assertOpen($order);

            $this->syncStock($order, [], auth()->id()); // bahan kembali sebanyak yang tadi dipotong

            // porsi menu harian kembali tersedia
            app(DailyStockService::class)->release($order->branch_id, $order->created_at->toDateString(), $order->items->map(fn ($i) => [
                'type' => $i->item_type, 'id' => $i->item_id, 'qty' => $i->qty,
            ])->all());
            $order->update(['status' => OrderStatus::Void]);

            return $order;
        });
    }

    // ------------------------------------------------------------------

    /** @param array<string, mixed> $calc */
    private function fill(Order $order, array $calc): Order
    {
        $order->items()->delete();
        foreach ($calc['lines'] as $l) {
            $order->items()->create([
                'item_type' => $l['type'], 'item_id' => $l['id'], 'name' => $l['name'],
                'unit_price' => $l['unit_price'], 'unit_cost' => $l['unit_cost'],
                'qty' => $l['qty'], 'line_total' => $l['line_total'],
            ]);
        }
        $order->update([
            'subtotal' => $calc['subtotal'],
            'tax_rate' => $calc['tax_rate'], 'tax_amount' => $calc['tax'],
            'service_rate' => $calc['service_rate'], 'service_amount' => $calc['service'],
            'total' => $calc['total'],
        ]);

        return $order->load('items');
    }

    private function assertOpen(Order $order): void
    {
        if ($order->status !== OrderStatus::Open) {
            throw new RuntimeException('Order ini sudah '.($order->status === OrderStatus::Paid ? 'dibayar' : 'dibatalkan').' dan tidak bisa diubah.');
        }
    }

    /** @return array<int, string> ingredient_id => kebutuhan seluruh item order (satuan dasar) */
    private function needs(Order $order): array
    {
        return $this->bom->explodeItems($order->items->map(fn ($i) => [
            'type' => $i->item_type, 'id' => $i->item_id, 'qty' => $i->qty,
        ])->all());
    }

    private function hasMovements(Order $order): bool
    {
        return StockMovement::where('reference_type', 'order')->where('reference_id', $order->id)->exists();
    }

    private function signature(Order $order): string
    {
        return $order->items->map(fn ($i) => "{$i->item_type}:{$i->item_id}:".(float) $i->qty)->sort()->implode('|');
    }

    /**
     * Samakan stok yang sudah dipotong untuk order ini dengan $target: kurang = keluar, lebih = kembali.
     * Yang sudah dipotong dibaca dari riwayat pergerakan, sehingga tidak bisa terpotong dua kali.
     * Wajib dipanggil di dalam transaksi dengan baris order terkunci (atau order yang baru dibuat).
     *
     * @param  array<int, string>  $target  ingredient_id => kebutuhan (satuan dasar)
     * @return array<int, array{ingredient: Ingredient, balance: string, branch_id: int}> bahan yang baru turun di bawah minimum
     */
    private function syncStock(Order $order, array $target, ?int $userId): array
    {
        $taken = [];
        foreach (StockMovement::where('reference_type', 'order')->where('reference_id', $order->id)->get(['ingredient_id', 'qty_base']) as $m) {
            $taken[$m->ingredient_id] = bcsub($taken[$m->ingredient_id] ?? '0', (string) $m->qty_base, 4);
        }

        $ids = array_unique(array_merge(array_keys($target), array_keys($taken)));
        sort($ids); // urutan tetap: mencegah deadlock antar kasir
        $crossings = [];

        foreach ($ids as $ingredientId) {
            $delta = bcsub($target[$ingredientId] ?? '0', $taken[$ingredientId] ?? '0', 4);
            if (bccomp($delta, '0', 4) === 0) {
                continue;
            }
            $ingredient = Ingredient::with('baseUnit')->findOrFail($ingredientId);
            $out = bccomp($delta, '0', 4) > 0;

            $movement = $this->stock->record([
                'ingredient_id' => $ingredientId,
                'branch_id' => $order->branch_id,
                'type' => $out ? MovementType::Out : MovementType::Return,
                'qty' => ltrim($delta, '-'),
                'unit_id' => $ingredient->base_unit_id,
                'reference_type' => 'order',
                'reference_id' => $order->id,
                'notes' => $order->number,
                'created_by' => $userId,
                'allow_negative' => true,
            ]);

            $min = (string) $ingredient->min_stock;
            $after = (string) $movement->balance_after;
            if ($out && bccomp($min, '0', 4) > 0 && bccomp($after, $min, 4) < 0 && bccomp(bcadd($after, $delta, 4), $min, 4) >= 0) {
                $crossings[] = ['ingredient' => $ingredient, 'balance' => $after, 'branch_id' => $order->branch_id];
            }
        }

        return $crossings;
    }

    /** Pembulatan rupiah ke bilangan bulat terdekat (0,5 ke atas). */
    private function roundRupiah(string $value): string
    {
        return bcadd(bcadd($value, '0.5', 4), '0', 0).'.00';
    }
}
