<?php

namespace App\Services;

use App\Models\Branch;
use App\Support\Access;
use App\Enums\MovementType;
use App\Enums\OrderStatus;
use App\Enums\Role;
use App\Models\Ingredient;
use App\Models\KitchenTicket;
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
    public const VOID_MODES = ['waste', 'restock'];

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

        return in_array($role, [Role::Cashier, Role::Waiter, Role::Manager, Role::Owner], true);
    }

    /** Menerima pembayaran: Waiters mencatat pesanan saja. */
    public function canPay(?User $user): bool
    {
        return $user !== null && in_array(Access::roleOf($user), [Role::Cashier, Role::Manager, Role::Owner], true);
    }

    /**
     * Mengubah item order: Owner/Manager bebas. Waiters hanya pesanan buatannya sendiri, dan kasir tidak mengubah
     * pesanan yang dicatat waiters (kasir tetap bisa membayarnya).
     */
    public function canEdit(Order $order, ?User $actor): bool
    {
        if (! $actor) {
            return true;
        }
        $role = Access::roleOf($actor);
        if (in_array($role, [Role::Owner, Role::Manager], true)) {
            return true;
        }
        if ($role === Role::Waiter) {
            return (int) $order->cashier_id === (int) $actor->id;
        }
        if ($role === Role::Cashier) {
            return Access::roleOf($order->cashier) !== Role::Waiter;
        }

        return false;
    }

    private function assertCanEdit(Order $order, ?User $actor): void
    {
        if (! $this->canEdit($order, $actor)) {
            throw new RuntimeException(Access::roleOf($actor) === Role::Waiter
                ? 'Pesanan ini bukan buatan Anda, jadi tidak bisa diubah.'
                : 'Pesanan ini dicatat waiters, jadi tidak bisa diubah kasir. Kasir hanya membayarnya.');
        }
    }

    private function cleanNote(mixed $value): ?string
    {
        $text = mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $value)), 0, 120);

        return $text === '' ? null : $text;
    }

    private function cleanName(mixed $value): ?string
    {
        $text = mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $value)), 0, 80);

        return $text === '' ? null : $text;
    }

    /** Menu yang dibatalkan setelah dikerjakan: bahannya terbuang, dicatat sebagai waste (bukan kembali ke stok). */
    private function recordWaste(Order $order, array $menuLines, ?int $userId, ?string $reason = null): void
    {
        if (! $menuLines) {
            return;
        }
        foreach ($this->bom->explodeItems($menuLines) as $ingredientId => $qty) {
            if (bccomp((string) $qty, '0', 4) <= 0) {
                continue;
            }
            $ingredient = Ingredient::findOrFail($ingredientId);
            $this->stock->record([
                'ingredient_id' => $ingredientId, 'branch_id' => $order->branch_id, 'type' => MovementType::Waste,
                'qty' => $qty, 'unit_id' => $ingredient->base_unit_id,
                'reference_type' => 'order_waste', 'reference_id' => $order->id,
                'notes' => "Dibatalkan/dikurangi setelah diproses: {$order->number}".(filled($reason) ? " ({$reason})" : ''),
                'created_by' => $userId, 'allow_negative' => true,
            ]);
        }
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
                'notes' => $this->cleanNote($line['notes'] ?? null),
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
                'customer_name' => $this->cleanName($header['customer_name'] ?? null),
                'dining_table_id' => $header['dining_table_id'] ?? null,
                'notes' => $header['notes'] ?? null,
                'status' => OrderStatus::Open,
            ]);
            $order->update(['number' => sprintf('ORD-%s-%05d', now()->format('Y'), $order->id)]);

            $order = $this->fill($order, $calc);
            // porsi menu harian dipesan saat order dibuat; gagal (habis) = seluruh pembuatan order dibatalkan
            app(DailyStockService::class)->reserve($branchId, $order->created_at->toDateString(), $calc['lines'], $order->id);
            $crossings = $this->syncStock($order, $this->needs($order), $cashier->id);
            app(StationTicketService::class)->sync($order); // tiket Dapur / Bar

            return $order;
        });

        $this->notifier->notify($crossings);

        // struk dapur bila pengaturan "saat order dibuat"; kegagalan cetak tidak boleh menggagalkan order
        rescue(fn () => app(PrintService::class)->kitchen($created, 'order', $cashier), report: true);

        return $created;
    }

    /** Ganti isi order yang masih Open (dipakai saat order tersimpan dilanjutkan di kasir). */
    public function replaceItems(
        Order $order,
        array $lines,
        array $header = [],
        ?User $actor = null,
        ?string $reductionMode = null,
        ?string $reductionReason = null,
    ): Order {
        if (! $lines) {
            throw new InvalidArgumentException('Order harus berisi minimal satu item.');
        }
        if ($reductionMode !== null) {
            $this->validateVoidMode($reductionMode);
        }
        $reason = $this->normalizeReason($reductionReason);
        $calc = $this->calculate($lines, $order->branch_id);

        $before = [];
        $beforeItems = [];
        $crossings = [];
        $wastedMenus = [];

        $actor ??= auth()->user();
        $actorId = $actor?->id ?? auth()->id();

        $updated = DB::transaction(function () use ($order, $calc, $header, $actor, $actorId, $reductionMode, $reason, &$before, &$beforeItems, &$crossings, &$wastedMenus) {
            $order = Order::with('cashier')->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $this->assertOpen($order);
            $this->assertCanEdit($order, $actor);

            $oldRows = $order->items()->get();
            $oldLines = $oldRows->map(fn ($i) => [
                'type' => $i->item_type, 'id' => $i->item_id, 'qty' => $i->qty,
            ])->all();
            foreach ($oldRows as $i) {
                $k = "{$i->item_type}:{$i->item_id}";
                $before[$k] = ($before[$k] ?? 0.0) + (float) $i->qty;
                $beforeItems[$k] = [
                    'type' => $i->item_type,
                    'id' => (int) $i->item_id,
                    'name' => $i->name,
                    'qty' => ($beforeItems[$k]['qty'] ?? 0.0) + (float) $i->qty,
                ];
            }
            $oldItems = $this->signature($order->setRelation('items', $oldRows));

            $order->fill(array_filter([
                'order_type' => $header['order_type'] ?? null,
                'table_label' => $header['table_label'] ?? null,
            ], fn ($v) => $v !== null));
            if (array_key_exists('customer_name', $header)) {
                $order->customer_name = $this->cleanName($header['customer_name']);
            }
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

            // tiket Dapur/Bar mengikuti; yang sudah dikerjakan lalu dibatalkan = waste, yang belum = bahan kembali
            $wastedMenus = app(StationTicketService::class)->sync($order);
            $daily = app(DailyStockService::class);
            $date = $order->created_at->toDateString();

            if ($reductionMode === 'waste') {
                $wastedDelta = $daily->reserveDelta($order->branch_id, $date, $oldLines, $calc['lines'], $order->id);
                $this->appendWastedPortions($order, $wastedDelta);
                if ($oldItems !== $this->signature($order) || ! $this->hasMovements($order)) {
                    $crossings = $this->syncStock($order, $this->needs($order), $actorId, 'waste', $reason);
                }
            } elseif ($reductionMode === 'restock') {
                $daily->release($order->branch_id, $date, $oldLines);
                $daily->reserve($order->branch_id, $date, $calc['lines'], $order->id);
                if ($oldItems !== $this->signature($order) || ! $this->hasMovements($order)) {
                    $crossings = $this->syncStock($order, $this->needs($order), $actorId, 'restock', $reason);
                }
            } else {
                // otomatis mengikuti status tiket Dapur/Bar
                $wastedDemand = $wastedMenus ? $daily->demand($wastedMenus) : [];
                if ($wastedDemand) {
                    $this->appendWastedPortions($order, $wastedDemand);
                }
                $oldDemand = $daily->demand($oldLines);
                $releaseLines = [];
                foreach ($oldDemand as $menuId => $oldQty) {
                    $rel = $oldQty - ($wastedDemand[$menuId] ?? 0);
                    if ($rel > 0) {
                        $releaseLines[] = ['type' => 'menu', 'id' => (int) $menuId, 'qty' => $rel];
                    }
                }
                if ($releaseLines) {
                    $daily->release($order->branch_id, $date, $releaseLines);
                }
                $daily->reserve($order->branch_id, $date, $calc['lines'], $order->id);

                if ($oldItems !== $this->signature($order) || ! $this->hasMovements($order)) {
                    $crossings = $this->syncStock($order, $this->needs($order), $actorId, 'restock', $reason);
                }
                $this->recordWaste($order, $wastedMenus, $actorId, $reason);
            }

            return $order;
        });

        $this->notifier->notify($crossings);

        $printMode = $reductionMode ?? ($wastedMenus ? 'waste' : 'restock');
        // item tambahan & pengurangan/pembatalan ke dapur (hanya pengaturan "saat order dibuat")
        rescue(fn () => app(PrintService::class)->kitchenAdditions($updated, $before, $actor), report: true);
        rescue(fn () => app(PrintService::class)->kitchenReductions($updated, $beforeItems, $printMode, $reason, $actor), report: true);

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

        $payer = $userId ? User::find($userId) : null;
        if ($payer && ! $this->canPay($payer)) {
            throw new RuntimeException('Akun ini tidak boleh menerima pembayaran.');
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
                'paid_by' => $userId,
            ]);

            return $order;
        });

        $this->notifier->notify($crossings); // setelah transaksi selesai; tidak pernah menggagalkan pembayaran

        return $paid->load('items');
    }

    /** Batalkan order yang belum dibayar. Order Paid tidak bisa dibatalkan di sini (butuh alur retur). */
    public function void(Order $order, ?string $reason = null, ?User $actor = null, ?string $mode = null): Order
    {
        if ($mode !== null) {
            $this->validateVoidMode($mode);
        }
        $reason = $this->normalizeReason($reason);
        $actor ??= auth()->user();
        $actorId = $actor?->id ?? auth()->id();
        $voidMode = 'restock';

        $voided = DB::transaction(function () use ($order, $reason, $actor, $actorId, $mode, &$voidMode) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $order->loadMissing('items');
            $this->assertOpen($order);
            if ($actor && ! Access::can($actor, 'orders', 'void')) {
                throw new RuntimeException('Akun ini tidak boleh membatalkan order.');
            }
            $hasProcessed = $order->tickets()->whereIn('status', KitchenTicket::PROCESSED)->exists();
            if ($mode === null && $hasProcessed && blank($reason)) {
                throw new RuntimeException('Order ini sudah diproses dapur/bar. Isi alasan pembatalan.');
            }

            $daily = app(DailyStockService::class);
            $date = $order->created_at->toDateString();
            $oldLines = $order->items->map(fn ($i) => [
                'type' => $i->item_type, 'id' => $i->item_id, 'qty' => $i->qty,
            ])->all();

            $wastedMenus = app(StationTicketService::class)->sync($order, cancelAll: true);

            if ($mode === 'waste') {
                $voidMode = 'waste';
                $this->syncStock($order, [], $actorId, 'waste', $reason);
            } elseif ($mode === 'restock') {
                $voidMode = 'restock';
                $this->syncStock($order, [], $actorId, 'restock', $reason);
                $daily->release($order->branch_id, $date, $oldLines);
            } else {
                $oldDemand = $daily->demand($oldLines);
                $wastedDemand = $wastedMenus ? $daily->demand($wastedMenus) : [];
                if (! $wastedDemand) {
                    $voidMode = 'restock';
                    $daily->release($order->branch_id, $date, $oldLines);
                } else {
                    $allCovered = true;
                    $releaseLines = [];
                    foreach ($oldDemand as $menuId => $oldQty) {
                        $wQty = $wastedDemand[$menuId] ?? 0;
                        if ($wQty < $oldQty) {
                            $allCovered = false;
                            $releaseLines[] = ['type' => 'menu', 'id' => (int) $menuId, 'qty' => $oldQty - $wQty];
                        }
                    }
                    $voidMode = $allCovered ? 'waste' : 'partial';
                    if ($voidMode === 'partial') {
                        $this->appendWastedPortions($order, $wastedDemand);
                        $daily->release($order->branch_id, $date, $releaseLines);
                    }
                }
                $this->syncStock($order, [], $actorId, 'restock', $reason);
                $this->recordWaste($order, $wastedMenus, $actorId, $reason);
            }

            $order->update([
                'status' => OrderStatus::Void,
                'void_mode' => $voidMode,
                'void_reason' => $reason,
                'voided_by' => $actorId,
                'voided_at' => now(),
                'notes' => filled($reason) ? trim(($order->notes ? $order->notes.' | ' : '').'Dibatalkan: '.$reason) : $order->notes,
            ]);

            return $order->load('items');
        });

        rescue(fn () => app(PrintService::class)->kitchenCancellation($voided, $voidMode === 'restock' ? 'restock' : 'waste', $reason, $actor), report: true);

        return $voided;
    }

    // ------------------------------------------------------------------

    /** @param array<string, mixed> $calc */
    private function fill(Order $order, array $calc): Order
    {
        $order->items()->delete();
        foreach ($calc['lines'] as $l) {
            $order->items()->create([
                'item_type' => $l['type'], 'item_id' => $l['id'], 'name' => $l['name'],
                'notes' => $l['notes'] ?? null,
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

    private function validateVoidMode(string $mode): string
    {
        if (! in_array($mode, self::VOID_MODES, true)) {
            throw new InvalidArgumentException('Mode pembatalan tidak dikenal (waste atau restock).');
        }

        return $mode;
    }

    private function normalizeReason(?string $reason): ?string
    {
        $trimmed = trim((string) ($reason ?? ''));
        if ($trimmed === '') {
            return null;
        }
        if (mb_strlen($trimmed) < 3) {
            throw new InvalidArgumentException('Alasan pembatalan minimal 3 karakter.');
        }

        return mb_substr($trimmed, 0, 500);
    }

    /** @param array<int, int> $delta */
    private function appendWastedPortions(Order $order, array $delta): void
    {
        if (! $delta) {
            return;
        }
        $wasted = (array) ($order->wasted_portions ?? []);
        foreach ($delta as $menuId => $qty) {
            if ($qty > 0) {
                $key = (string) $menuId;
                $wasted[$key] = (int) ($wasted[$key] ?? 0) + (int) $qty;
            }
        }
        $order->wasted_portions = $wasted;
        $order->save();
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
    private function syncStock(
        Order $order,
        array $target,
        ?int $userId,
        string $reductionMode = 'waste',
        ?string $reason = null,
    ): array {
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

            $qty = ltrim($delta, '-');
            $note = $order->number.($reason && ! $out ? " · {$reason}" : '');

            $movement = $this->stock->record([
                'ingredient_id' => $ingredientId,
                'branch_id' => $order->branch_id,
                'type' => $out ? MovementType::Out : MovementType::Return,
                'qty' => $qty,
                'unit_id' => $ingredient->base_unit_id,
                'reference_type' => 'order',
                'reference_id' => $order->id,
                'notes' => $note,
                'created_by' => $userId,
                'allow_negative' => true,
            ]);

            if (! $out && $reductionMode === 'waste') {
                $this->stock->record([
                    'ingredient_id' => $ingredientId,
                    'branch_id' => $order->branch_id,
                    'type' => MovementType::Waste,
                    'qty' => $qty,
                    'unit_id' => $ingredient->base_unit_id,
                    'reference_type' => 'order_waste',
                    'reference_id' => $order->id,
                    'notes' => $order->number.' · batal/kurangi (waste)'.($reason ? ": {$reason}" : ''),
                    'created_by' => $userId,
                    'allow_negative' => true,
                ]);
            }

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
