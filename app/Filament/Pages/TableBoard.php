<?php

namespace App\Filament\Pages;

use App\Services\SettingsService;
use App\Services\TableService;
use App\Support\Access;
use Filament\Pages\Page;

/** Status Meja: denah ringkas (kosong/terisi) yang diperbarui otomatis; klik meja untuk membuka kasir. */
class TableBoard extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-map';
    protected static ?string $navigationGroup = 'Penjualan';
    protected static ?string $navigationLabel = 'Status Meja';
    protected static ?string $title = 'Status Meja';
    protected static ?string $slug = 'status-meja';
    protected static ?int $navigationSort = 17;
    protected static string $view = 'filament.pages.table-board';

    public ?int $branchId = null;

    public static function canAccess(): bool
    {
        return Access::can(auth()->user(), 'tables', 'view');
    }

    public function mount(): void
    {
        $this->branchId = Access::branchScope(auth()->user()) ?? Access::branchOptions(auth()->user())->keys()->first();
    }

    public function enabled(): bool
    {
        return app(SettingsService::class)->tablesEnabled();
    }

    /** Pilihan cabang untuk akun pusat; kosong untuk akun cabang. @return array<int, string> */
    public function branchChoices(): array
    {
        return Access::isCentral(auth()->user()) ? Access::branchOptions(auth()->user())->all() : [];
    }

    /** @return array<string, \Illuminate\Support\Collection> area => meja */
    public function groups(): array
    {
        if (! $this->branchId || Access::branchScope(auth()->user()) !== null && Access::branchScope(auth()->user()) !== $this->branchId) {
            return [];
        }

        return app(TableService::class)->board($this->branchId)
            ->groupBy(fn ($t) => $t->area ?: 'Tanpa area')->all();
    }

    /** @return array{total: int, free: int, open: int, seated: int} */
    public function counts(): array
    {
        $all = collect($this->groups())->flatten();

        return [
            'total' => $all->count(),
            'free' => $all->filter(fn ($t) => $t->occupancy() === 'free')->count(),
            'open' => $all->filter(fn ($t) => $t->occupancy() === 'open')->count(),
            'seated' => $all->filter(fn ($t) => $t->occupancy() === 'seated')->count(),
        ];
    }

    /** Pelanggan sudah pergi: kosongkan meja (melepas order yang sudah dibayar). */
    public function releaseTable(int $id): void
    {
        abort_unless(Access::can(auth()->user(), 'table_status', 'update'), 403);
        $scope = Access::branchScope(auth()->user());
        $table = \App\Models\DiningTable::when($scope !== null, fn ($q) => $q->where('branch_id', $scope))->findOrFail($id);

        try {
            app(TableService::class)->release($table, auth()->user());
            \Filament\Notifications\Notification::make()->success()->title("{$table->name} dikosongkan")->send();
        } catch (\RuntimeException $e) {
            \Filament\Notifications\Notification::make()->warning()->title('Meja belum bisa dikosongkan')->body($e->getMessage())->send();
        }
    }
}
