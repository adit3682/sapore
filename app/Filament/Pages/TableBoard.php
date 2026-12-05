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

    /** @return array{total: int, occupied: int, free: int} */
    public function counts(): array
    {
        $all = collect($this->groups())->flatten();

        return [
            'total' => $all->count(),
            'occupied' => $all->filter(fn ($t) => $t->openOrder !== null)->count(),
            'free' => $all->filter(fn ($t) => $t->openOrder === null)->count(),
        ];
    }
}
