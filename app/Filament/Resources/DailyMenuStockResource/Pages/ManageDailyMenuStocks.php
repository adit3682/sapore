<?php

namespace App\Filament\Resources\DailyMenuStockResource\Pages;

use App\Filament\Support\FixesTableSummaryQuery;

use App\Filament\Resources\DailyMenuStockResource;
use App\Models\DailyMenuStock;
use App\Services\DailyStockService;
use App\Support\Access;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;

class ManageDailyMenuStocks extends ManageRecords
{
    use FixesTableSummaryQuery;

    protected static string $resource = DailyMenuStockResource::class;

    protected function getHeaderActions(): array
    {
        $branchField = fn () => Forms\Components\Select::make('branch_id')->label('Cabang')->required()
            ->options(fn () => Access::branchOptions(auth()->user()))
            ->default(fn () => Access::branchScope(auth()->user()) ?? Access::branchOptions(auth()->user())->keys()->first())
            ->disabled(fn () => Access::branchScope(auth()->user()) !== null)->dehydrated();
        $canCreate = fn () => Access::can(auth()->user(), 'daily_stock', 'create');

        return [
            Actions\Action::make('prepare')->label('Siapkan stok hari ini')->icon('heroicon-o-sparkles')->color('gray')
                ->visible($canCreate)
                ->modalDescription('Membuat baris kuota dari "Kuota harian default" tiap menu untuk tanggal yang dipilih. Baris yang sudah ada tidak diubah.')
                ->form([$branchField(), Forms\Components\DatePicker::make('date')->label('Tanggal')->required()->default(today())->native(false)])
                ->action(function (array $data) {
                    $n = app(DailyStockService::class)->prepare((int) $data['branch_id'], \Illuminate\Support\Carbon::parse($data['date'])->toDateString());
                    Notification::make()->success()->title("{$n} baris kuota dibuat")->send();
                }),
            Actions\Action::make('copy')->label('Salin dari hari lain')->icon('heroicon-o-document-duplicate')->color('gray')
                ->visible($canCreate)
                ->modalDescription('Menyalin kuota (terpesan mulai 0) dari tanggal asal ke tanggal tujuan untuk menu yang belum punya baris di tujuan.')
                ->form([
                    $branchField(),
                    Forms\Components\DatePicker::make('from')->label('Dari tanggal')->required()->default(today()->subDay())->native(false),
                    Forms\Components\DatePicker::make('to')->label('Ke tanggal')->required()->default(today())->native(false),
                ])
                ->action(function (array $data) {
                    $c = fn ($d) => \Illuminate\Support\Carbon::parse($d)->toDateString();
                    $n = app(DailyStockService::class)->copy((int) $data['branch_id'], $c($data['from']), $c($data['to']));
                    Notification::make()->success()->title("{$n} baris kuota disalin")->send();
                }),
            // Membuat baris untuk (cabang, menu, tanggal) yang sudah ada = memperbarui kuotanya.
            Actions\CreateAction::make()->label('Atur kuota menu')
                ->using(fn (array $data) => DailyMenuStock::updateOrCreate(
                    ['branch_id' => $data['branch_id'], 'menu_id' => $data['menu_id'], 'stock_date' => \Illuminate\Support\Carbon::parse($data['stock_date'])->toDateString()],
                    ['quota' => $data['quota']],
                )),
        ];
    }
}
