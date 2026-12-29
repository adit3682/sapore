<?php

namespace App\Filament\Pages;

use App\Services\PrintService;
use App\Services\RecapService;
use App\Support\Access;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/** Rekap Harian: satu cabang maupun gabungan semua cabang (mengikuti jam operasional tiap cabang). */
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
    public int|string|null $branchId = null;

    public static function canAccess(): bool
    {
        return Access::can(auth()->user(), 'recap', 'view');
    }

    public function mount(): void
    {
        $this->date = today()->toDateString();
        $scope = Access::branchScope(auth()->user());
        if ($scope !== null) {
            $this->branchId = $scope;
        } else {
            $keys = Access::branchOptions(auth()->user())->keys();
            $this->branchId = $keys->count() > 1 ? 'all' : $keys->first();
        }
    }

    /** @return array<int, string> pilihan cabang untuk akun pusat; kosong untuk akun cabang */
    public function branchChoices(): array
    {
        return Access::isCentral(auth()->user()) ? Access::branchOptions(auth()->user())->all() : [];
    }

    private function effectiveBranch(): int|string|null
    {
        $scope = Access::branchScope(auth()->user());
        if ($scope !== null) {
            return $scope; // akun cabang tidak bisa mengintip cabang lain
        }

        if ((string) $this->branchId === 'all') {
            return 'all';
        }

        $options = $this->branchChoices();
        $id = (int) $this->branchId;

        return isset($options[$id]) ? $id : ($options ? 'all' : null);
    }

    private function effectiveDate(): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $this->date) ? (string) $this->date : today()->toDateString();
    }

    /** @return array<string, mixed> */
    public function recap(): array
    {
        $branch = $this->effectiveBranch();
        $service = app(RecapService::class);
        $date = $this->effectiveDate();

        if ($branch === 'all' || $branch === null) {
            return $service->allBranches($date, array_keys($this->branchChoices()));
        }

        return $service->daily((int) $branch, $date);
    }

    public function printToPrinter(): void
    {
        $branch = $this->effectiveBranch();
        if ($branch === 'all' || $branch === null || (int) $branch <= 0) {
            Notification::make()->warning()->title('Pilih satu cabang dulu')
                ->body('Rekap semua cabang hanya bisa dicetak lewat browser. Pilih satu cabang untuk mencetak ke printer kasir.')->send();

            return;
        }

        $job = app(PrintService::class)->recap((int) $branch, $this->effectiveDate(), auth()->user());
        $job
            ? Notification::make()->success()->title('Rekap dikirim ke printer kasir')->body('Status ada di Penjualan > Antrean Cetak.')->send()
            : Notification::make()->warning()->title('Belum ada printer kasir')->body('Tambahkan printer berperan "Kasir" di Pengaturan > Printer, atau pakai tombol Cetak (browser).')->send();
    }
}
