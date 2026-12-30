<?php

namespace App\Filament\Pages;

use App\Enums\Role;
use App\Models\KitchenTicket;
use App\Services\PrintService;
use App\Support\Access;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Layar Dapur / Bar: tiket pesanan per stasiun. Role Dapur hanya melihat makanan, role Bar hanya minuman;
 * Owner dan Manager bisa berpindah stasiun. Layar menyegarkan diri; cetak lewat browser di perangkat itu.
 */
class KitchenScreen extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-fire';

    protected static ?string $navigationGroup = 'Penjualan';

    protected static ?string $slug = 'layar-dapur';

    protected static ?int $navigationSort = 5;

    protected static string $view = 'filament.pages.kitchen-screen';

    public string $station = 'food';

    /** Jumlah tiket yang perlu perhatian pada penyegaran terakhir (untuk bunyi tanda). */
    public int $attention = 0;

    public static function canAccess(): bool
    {
        return Access::can(auth()->user(), 'kitchen_screen', 'view');
    }

    public static function getNavigationLabel(): string
    {
        return match (Access::roleOf(auth()->user())) {
            Role::Kitchen => 'Layar Dapur',
            Role::Bar => 'Layar Bar',
            default => 'Layar Dapur & Bar',
        };
    }

    public function getTitle(): string|Htmlable
    {
        return 'Layar '.KitchenTicket::STATIONS[$this->station()];
    }

    public function mount(): void
    {
        $this->station = $this->station();
        $this->attention = $this->attentionCount();
    }

    private function lockedStation(): ?string
    {
        return match (Access::roleOf(auth()->user())) {
            Role::Kitchen => 'food',
            Role::Bar => 'drink',
            default => null,
        };
    }

    /** Stasiun yang aktif. Dapur/Bar terkunci pada stasiunnya, apa pun yang dikirim browser. */
    public function station(): string
    {
        return $this->lockedStation() ?? (isset(KitchenTicket::STATIONS[$this->station]) ? $this->station : 'food');
    }

    public function canSwitch(): bool
    {
        return $this->lockedStation() === null;
    }

    public function setStation(string $station): void
    {
        if ($this->canSwitch() && isset(KitchenTicket::STATIONS[$station])) {
            $this->station = $station;
            $this->attention = $this->attentionCount();
        }
    }

    private function scoped(): Builder
    {
        $scope = Access::branchScope(auth()->user());

        return KitchenTicket::query()
            ->where('station', $this->station())
            ->whereHas('order', fn ($q) => $scope === null ? $q : $q->where('branch_id', $scope));
    }

    /** @return Collection<int, KitchenTicket> */
    public function tickets(): Collection
    {
        return $this->scoped()->with(['order.cashier', 'order.branch'])
            ->where('updated_at', '>=', now()->subDay())
            ->where(fn ($q) => $q->whereIn('status', KitchenTicket::ACTIVE)
                ->orWhere(fn ($c) => $c->where('status', 'cancelled')->whereNull('closed_at')))
            ->orderBy('created_at')->get();
    }

    private function attentionCount(): int
    {
        return $this->tickets()->filter(fn ($t) => $t->status === 'new' || ($t->changes && $t->status !== 'cancelled') || $t->status === 'cancelled')->count();
    }

    /** Dipanggil tiap beberapa detik; membunyikan tanda bila ada tiket baru atau berubah. */
    public function refreshBoard(): void
    {
        $now = $this->attentionCount();
        if ($now > $this->attention) {
            $this->dispatch('kitchen-beep');
        }
        $this->attention = $now;
    }

    private function ticket(int $id): ?KitchenTicket
    {
        abort_unless(Access::can(auth()->user(), 'kitchen_screen', 'update'), 403);

        return $this->scoped()->find($id);
    }

    public function start(int $id): void
    {
        $t = $this->ticket($id);
        if ($t && $t->status === 'new') {
            $t->update(['status' => 'preparing', 'started_at' => now()]);
        }
    }

    public function ready(int $id): void
    {
        $t = $this->ticket($id);
        if ($t && in_array($t->status, ['new', 'preparing'], true)) {
            $t->update(['status' => 'ready', 'started_at' => $t->started_at ?? now(), 'ready_at' => now()]);
        }
    }

    /** Sudah diantar / diambil: tiket hilang dari layar. */
    public function served(int $id): void
    {
        $t = $this->ticket($id);
        if ($t && $t->status === 'ready') {
            $t->update(['status' => 'done', 'closed_at' => now()]);
        }
    }

    /** Perubahan pesanan sudah dibaca. */
    public function acknowledge(int $id): void
    {
        $this->ticket($id)?->update(['changes' => null, 'changed_at' => null]);
    }

    public function closeCancelled(int $id): void
    {
        $t = $this->ticket($id);
        if ($t && $t->status === 'cancelled') {
            $t->update(['closed_at' => now()]);
        }
    }

    /** @var array<string, bool> */
    private array $stationPrinters = [];

    public function hasStationPrinter(int $branchId): bool
    {
        $role = $this->station() === 'drink' ? 'kitchen_drink' : 'kitchen_food';
        $key = "{$branchId}:{$role}";

        return $this->stationPrinters[$key] ??= app(PrintService::class)->printerFor($branchId, $role) !== null;
    }

    public function printTicket(int $id): void
    {
        $t = $this->ticket($id);
        if (! $t) {
            return;
        }

        $job = app(PrintService::class)->kitchenTicket($t, auth()->user());
        if (! $job) {
            Notification::make()->warning()
                ->title('Belum ada printer dapur/bar aktif')
                ->body('Tambahkan printer di Pengaturan > Printer atau gunakan tombol Browser.')
                ->send();

            return;
        }

        $job->status === 'done'
            ? Notification::make()->success()
                ->title('Tiket dikirim ke printer')
                ->body('Status tersimpan di Penjualan > Antrean Cetak.')
                ->send()
            : Notification::make()->danger()
                ->title('Gagal mencetak ke printer')
                ->body($job->last_error ?: 'Cek status di Penjualan > Antrean Cetak.')
                ->send();
    }
}
