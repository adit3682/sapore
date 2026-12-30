<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\KitchenTicket;
use App\Models\Order;
use App\Models\PrintJob;
use App\Models\Printer;
use App\Models\User;
use App\Support\EscPos;
use App\Support\ReceiptText;
use App\Support\TcpPrinterTransport;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Antrean cetak ke printer jaringan (LAN, port 9100). Server harus berada di jaringan yang sama dengan printer.
 * Pekerjaan cetak dikirim SETELAH respons web terkirim (tanpa worker antrean), dan semuanya tercatat di Antrean Cetak
 * sehingga yang gagal bisa dikirim ulang. Kegagalan mencetak tidak pernah menggagalkan transaksi.
 */
class PrintService
{
    public function __construct(
        private readonly TcpPrinterTransport $transport,
        private readonly KitchenTicketService $tickets,
    ) {
    }

    /**
     * Struk dapur untuk satu order. $trigger: 'order' (order dibuat), 'receipt' (struk dicetak), 'manual' (tombol).
     * 'order' dan 'receipt' hanya mencetak bila sesuai pengaturan dan order belum pernah dicetak ke dapur; 'manual' selalu (ditandai CETAK ULANG).
     *
     * @return Collection<int, PrintJob>
     */
    public function kitchen(Order $order, string $trigger, ?User $by = null): Collection
    {
        $s = app(SettingsService::class);
        if (! $s->kitchenEnabled($order->branch_id) || $order->status === OrderStatus::Void) {
            return collect();
        }
        $want = ['receipt' => 'with_receipt', 'order' => 'on_order'][$trigger] ?? null;
        if ($want !== null && $s->kitchenTrigger($order->branch_id) !== $want) {
            return collect();
        }

        $previous = PrintJob::where('order_id', $order->id)->where('kind', 'kitchen')->where('status', '!=', 'failed')->exists();
        if ($want !== null && $previous) {
            return collect(); // sudah pernah ke dapur; cetak ulang struk kasir tidak mengulang dapur
        }

        $order->loadMissing(['items', 'branch', 'cashier']);
        $lines = $order->items->map(fn ($i) => ['type' => $i->item_type, 'id' => $i->item_id, 'name' => $i->name, 'qty' => $i->qty, 'notes' => $i->notes])->all();

        return $this->enqueueKitchen($order, $lines, $previous ? 'CETAK ULANG' : null, $by);
    }

    /**
     * Item yang BARU ditambahkan pada order yang sudah punya pesanan (mode "saat order dibuat").
     *
     * @param  array<string, float>  $before  qty sebelum perubahan, kunci "type:id"
     * @return Collection<int, PrintJob>
     */
    public function kitchenAdditions(Order $order, array $before, ?User $by = null): Collection
    {
        $s = app(SettingsService::class);
        if (! $s->kitchenEnabled($order->branch_id) || $s->kitchenTrigger($order->branch_id) !== 'on_order') {
            return collect();
        }
        $order->load(['items', 'branch', 'cashier']);
        $remaining = $before;
        $added = [];
        foreach ($order->items as $i) {
            $key = "{$i->item_type}:{$i->item_id}";
            $qty = (float) $i->qty;
            $prev = (float) ($remaining[$key] ?? 0.0);
            $consumed = min($qty, $prev);
            $remaining[$key] = max(0.0, $prev - $consumed);
            $diff = $qty - $consumed;
            if ($diff > 0.0001) {
                $added[] = ['type' => $i->item_type, 'id' => $i->item_id, 'name' => $i->name, 'qty' => $diff, 'notes' => $i->notes];
            }
        }

        return $added ? $this->enqueueKitchen($order, $added, 'TAMBAHAN', $by) : collect();
    }

    /**
     * Item yang dikurangi atau dihapus pada order yang sudah tersimpan (mode "saat order dibuat").
     *
     * @param  array<string, array{type: string, id: int, name: string, qty: float}>  $beforeItems
     * @return Collection<int, PrintJob>
     */
    public function kitchenReductions(Order $order, array $beforeItems, string $mode = 'waste', ?string $reason = null, ?User $by = null): Collection
    {
        $s = app(SettingsService::class);
        if (! $s->kitchenEnabled($order->branch_id) || $s->kitchenTrigger($order->branch_id) !== 'on_order') {
            return collect();
        }
        $order->loadMissing(['items', 'branch', 'cashier']);
        $after = [];
        foreach ($order->items as $i) {
            $k = "{$i->item_type}:{$i->item_id}";
            $after[$k] = ($after[$k] ?? 0.0) + (float) $i->qty;
        }
        $reduced = [];
        foreach ($beforeItems as $key => $item) {
            $diff = (float) $item['qty'] - ($after[$key] ?? 0.0);
            if ($diff > 0.0001) {
                $reduced[] = ['type' => $item['type'], 'id' => $item['id'], 'name' => $item['name'], 'qty' => $diff];
            }
        }
        if (! $reduced) {
            return collect();
        }
        $label = $mode === 'restock' ? 'BATAL (BELUM)' : 'BATAL (WASTE)';

        return $this->enqueueKitchen($order, $reduced, $label, $by, $reason);
    }

    /**
     * Tiket pembatalan seluruh order ke dapur (hanya mode "saat order dibuat").
     *
     * @return Collection<int, PrintJob>
     */
    public function kitchenCancellation(Order $order, string $mode = 'waste', ?string $reason = null, ?User $by = null): Collection
    {
        $s = app(SettingsService::class);
        if (! $s->kitchenEnabled($order->branch_id) || $s->kitchenTrigger($order->branch_id) !== 'on_order') {
            return collect();
        }
        $order->loadMissing(['items', 'branch', 'cashier']);
        $lines = $order->items->map(fn ($i) => ['type' => $i->item_type, 'id' => $i->item_id, 'name' => $i->name, 'qty' => $i->qty, 'notes' => $i->notes])->all();
        if (! $lines) {
            return collect();
        }
        $label = match ($mode) {
            'restock' => 'BATAL ORDER',
            'partial' => 'BATAL SEBAGIAN',
            default => 'BATAL WASTE',
        };
        $ticketNote = $s->kitchenShowNotes($order->branch_id) ? null : $reason;

        return $this->enqueueKitchen($order, $lines, $label, $by, $ticketNote);
    }

    /** Cetak satu tiket stasiun dari Layar Dapur/Bar ke printer jaringan stasiun tersebut (sinkron). */
    public function kitchenTicket(KitchenTicket $ticket, ?User $by = null): ?PrintJob
    {
        $ticket->loadMissing(['order.branch', 'order.cashier']);
        $order = $ticket->order;
        if (! $order) {
            return null;
        }

        $role = $ticket->station === 'drink' ? 'kitchen_drink' : 'kitchen_food';
        $title = $ticket->station === 'drink' ? 'MINUMAN' : 'DAPUR';
        $printer = $this->printerFor($order->branch_id, $role);
        if (! $printer) {
            return null;
        }

        $lines = array_map(fn ($l) => [
            'qty' => $l['qty'] ?? 1,
            'name' => (string) ($l['name'] ?? ''),
            'from' => filled($l['from'] ?? null) ? (string) $l['from'] : null,
            'note' => $l['note'] ?? null,
        ], $ticket->lines ?? []);
        if (! $lines) {
            return null;
        }

        $previous = PrintJob::where('order_id', $order->id)
            ->where('kind', 'kitchen')
            ->whereIn('role', [$role, 'kitchen_all'])
            ->where('status', '!=', 'failed')
            ->exists();
        $label = $ticket->status === 'cancelled' ? 'BATAL' : ($previous ? 'CETAK ULANG' : null);

        $s = app(SettingsService::class);
        $paper = $this->paperFor($order->branch_id, $role, $printer);
        [$bytes, $plain] = $this->tickets->render(
            $order, $title, $lines, $label,
            EscPos::widthFor($paper), $s->kitchenCopies($order->branch_id), $s->kitchenShowNotes($order->branch_id),
        );

        $job = $this->create(
            $order->branch_id, $printer, $role, $order->id, 'kitchen',
            "{$title} {$order->number}".($label ? " ({$label})" : ''),
            $plain, $bytes, $by, deferred: false
        );

        return $this->send($job);
    }

    /** Struk kasir (order/retur) ke printer peran "Kasir". Null bila cabang belum punya printer kasir aktif. */
    public function receiptFromData(array $data, int $branchId, ?int $orderId, ?User $by = null): ?PrintJob
    {
        $printer = $this->printerFor($branchId, 'cashier');
        if (! $printer) {
            return null;
        }
        $data['paper'] = $printer->paper;
        $text = ReceiptText::format($data);

        return $this->create($branchId, $printer, 'cashier', $orderId, 'receipt',
            ($data['kind'] ?? 'order') === 'return' ? "Struk retur {$data['number']}" : "Struk {$data['number']}",
            $text, EscPos::fromText($text, EscPos::widthFor($printer->paper))->bytes(), $by);
    }

    public function receipt(Order $order, ?User $by = null): ?PrintJob
    {
        return $this->receiptFromData(app(ReceiptService::class)->build($order), $order->branch_id, $order->id, $by);
    }

    public function recap(int $branchId, string $date, ?User $by = null): ?PrintJob
    {
        $printer = $this->printerFor($branchId, 'cashier');
        if (! $printer) {
            return null;
        }
        $recap = app(RecapService::class);
        $text = $recap->text($recap->daily($branchId, $date), EscPos::widthFor($printer->paper));

        return $this->create($branchId, $printer, 'cashier', null, 'recap', "Rekap harian {$date}",
            $text, EscPos::fromText($text, EscPos::widthFor($printer->paper))->bytes(), $by);
    }

    /** Cetak uji; dikirim langsung (sinkron) supaya hasilnya bisa langsung ditampilkan. */
    public function test(Printer $printer, ?User $by = null): PrintJob
    {
        $text = implode("\n", ['SAPORE Kasir', str_repeat('-', EscPos::widthFor($printer->paper)), 'Tes printer: '.$printer->name,
            'Peran: '.(Printer::ROLES[$printer->role] ?? $printer->role), now()->format('d/m/Y H:i'), 'Teks ini harus rapi dan tidak terpotong.']);
        $job = $this->create($printer->branch_id, $printer, $printer->role, null, 'test', "Tes {$printer->name}",
            $text, EscPos::fromText($text, EscPos::widthFor($printer->paper))->bytes(), $by, deferred: false);

        return $this->send($job);
    }

    public function send(PrintJob $job): PrintJob
    {
        $job->refresh();
        if ($job->status === 'done') {
            return $job;
        }
        $printer = $job->printer;
        if ((! $printer || ! $printer->is_active) && $job->role) {
            $printer = $this->printerFor($job->branch_id, $job->role) ?? $printer;
        }
        if (! $printer || ! $printer->is_active) {
            $job->update(['status' => 'failed', 'last_error' => 'Belum ada printer aktif untuk peran ini.']);

            return $job;
        }
        if ((int) $printer->branch_id !== (int) $job->branch_id) {
            $job->update(['status' => 'failed', 'last_error' => 'Printer tidak sesuai dengan cabang pekerjaan cetak.']);

            return $job;
        }

        $job->update(['printer_id' => $printer->id, 'attempts' => $job->attempts + 1]);
        try {
            $this->transport->send($printer->host, $printer->port, (string) base64_decode($job->payload, true));
            $job->update(['status' => 'done', 'printed_at' => now(), 'last_error' => null]);
        } catch (Throwable $e) {
            $job->update(['status' => 'failed', 'last_error' => mb_substr($e->getMessage(), 0, 255)]);
        }

        return $job;
    }

    /** Pilih printer aktif untuk peran; peran dapur punya cadangan (mis. makanan -> gabungan). */
    public function printerFor(int $branchId, string $role): ?Printer
    {
        $prefs = $this->printerPrefs($role);
        $all = Printer::where('branch_id', $branchId)->where('is_active', true)->whereIn('role', $prefs)->orderBy('id')->get();
        foreach ($prefs as $r) {
            if ($p = $all->firstWhere('role', $r)) {
                return $p;
            }
        }

        return null;
    }

    /** @return string[] */
    private function printerPrefs(string $role): array
    {
        return match ($role) {
            'kitchen_food' => ['kitchen_food', 'kitchen_all'],
            'kitchen_drink' => ['kitchen_drink', 'kitchen_all'],
            'kitchen_all' => ['kitchen_all', 'kitchen_food', 'kitchen_drink'],
            default => [$role],
        };
    }

    private function paperFor(int $branchId, string $role, ?Printer $active): int
    {
        if ($active) {
            return (int) $active->paper;
        }
        $prefs = $this->printerPrefs($role);
        $all = Printer::where('branch_id', $branchId)->whereIn('role', $prefs)->orderBy('id')->get();
        foreach ($prefs as $r) {
            if ($p = $all->firstWhere('role', $r)) {
                return (int) $p->paper;
            }
        }

        return app(SettingsService::class)->receipt()['paper'];
    }

    /**
     * @param  array<int, array{type: string, id: int|string, name: string, qty: int|float|string}>  $lines
     * @return Collection<int, PrintJob>
     */
    private function enqueueKitchen(Order $order, array $lines, ?string $label, ?User $by, ?string $ticketNote = null): Collection
    {
        $s = app(SettingsService::class);
        $stations = $this->tickets->stations($lines);

        $groups = [];
        if ($s->kitchenMode($order->branch_id) === 'split') {
            foreach (['food' => 'DAPUR', 'drink' => 'MINUMAN'] as $st => $title) {
                if ($stations[$st]) {
                    $groups[] = ['role' => "kitchen_{$st}", 'title' => $title, 'lines' => $stations[$st]];
                }
            }
        } else {
            $buckets = [];
            foreach (array_merge($stations['food'], $stations['drink']) as $item) {
                if ($item['from'] === null) {
                    $buckets[] = [$item];
                    continue;
                }
                $key = 'pkg:'.$item['from']."\0".($item['note'] ?? '');
                $buckets[$key][] = $item;
            }
            $all = $buckets ? array_merge(...array_values($buckets)) : [];
            if ($all) {
                $groups[] = ['role' => 'kitchen_all', 'title' => 'DAPUR', 'lines' => $all];
            }
        }

        $jobs = collect();
        foreach ($groups as $g) {
            $printer = $this->printerFor($order->branch_id, $g['role']);
            $paper = $this->paperFor($order->branch_id, $g['role'], $printer);
            [$bytes, $plain] = $this->tickets->render(
                $order, $g['title'], $g['lines'], $label,
                EscPos::widthFor($paper), $s->kitchenCopies($order->branch_id), $s->kitchenShowNotes($order->branch_id),
                $ticketNote,
            );
            $jobs->push($this->create($order->branch_id, $printer, $g['role'], $order->id, 'kitchen',
                "{$g['title']} {$order->number}".($label ? " ({$label})" : ''), $plain, $bytes, $by, deferred: false));
        }
        $this->dispatch($jobs->filter(fn ($j) => $j->status === 'pending'));

        return $jobs;
    }

    private function create(int $branchId, ?Printer $printer, string $role, ?int $orderId, string $kind, string $title,
        string $content, string $bytes, ?User $by, bool $deferred = true): PrintJob
    {
        $job = PrintJob::create([
            'branch_id' => $branchId, 'printer_id' => $printer?->id, 'order_id' => $orderId, 'kind' => $kind, 'role' => $role,
            'title' => mb_substr($title, 0, 140), 'content' => $content, 'payload' => base64_encode($bytes),
            'status' => $printer ? 'pending' : 'failed',
            'last_error' => $printer ? null : 'Belum ada printer aktif untuk peran ini.',
            'created_by' => $by?->id,
        ]);
        if ($deferred && $printer) {
            $this->dispatch(collect([$job]));
        }

        return $job;
    }

    /** @param Collection<int, PrintJob> $jobs */
    private function dispatch(Collection $jobs): void
    {
        if ($jobs->isEmpty()) {
            return;
        }
        $run = function () use ($jobs) {
            foreach ($jobs as $job) {
                try {
                    $this->send($job);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        };
        if (app()->runningInConsole()) {
            $run(); // artisan/test: langsung
        } else {
            app()->terminating($run); // web: sesudah respons terkirim ke browser/aplikasi
        }
    }
}
