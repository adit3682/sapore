<?php

namespace App\Filament\Pages;

use App\Services\PrintService;
use App\Services\RecapService;
use App\Support\Access;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/** Rekap Harian: ringkasan penjualan, metode bayar, retur, menu terjual, dan stok menu harian; bisa dicetak. */
class RecapPage extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-document-chart-bar';
    protected static ?string $navigationGroup = 'Penjualan';
    protected static ?string $navigationLabel = 'Rekap Harian';
    protected static ?string $title = 'Rekap Harian';
    protected static ?string $slug = 'rekap-harian';
    protected static ?int $navigationSort = 18;
    protected static string $view = 'filament.pages.recap';

    public ?string $date = null;
    public ?int $branchId = null;

    public static function canAccess(): bool
    {
        return Access::can(auth()->user(), 'recap', 'view');
    }

    public function mount(): void
    {
        $this->date = today()->toDateString();
        $this->branchId = Access::branchScope(auth()->user()) ?? Access::branchOptions(auth()->user())->keys()->first();
    }

    /** @return array<int, string> pilihan cabang untuk akun pusat; kosong untuk akun cabang */
    public function branchChoices(): array
    {
        return Access::isCentral(auth()->user()) ? Access::branchOptions(auth()->user())->all() : [];
    }

    private function effectiveBranch(): int
    {
        return (int) (Access::branchScope(auth()->user()) ?? $this->branchId); // akun cabang tidak bisa mengintip cabang lain
    }

    private function effectiveDate(): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $this->date) ? (string) $this->date : today()->toDateString();
    }

    /** @return array<string, mixed> */
    public function recap(): array
    {
        return app(RecapService::class)->daily($this->effectiveBranch(), $this->effectiveDate());
    }

    public function printToPrinter(): void
    {
        $job = app(PrintService::class)->recap($this->effectiveBranch(), $this->effectiveDate(), auth()->user());
        $job
            ? Notification::make()->success()->title('Rekap dikirim ke printer kasir')->body('Status ada di Penjualan > Antrean Cetak.')->send()
            : Notification::make()->warning()->title('Belum ada printer kasir')->body('Tambahkan printer berperan "Kasir" di Pengaturan > Printer, atau pakai tombol Cetak (browser).')->send();
    }
}
