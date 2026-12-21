<?php

namespace App\Filament\Resources\DiningTableResource\Pages;

use App\Filament\Support\FixesTableSummaryQuery;

use App\Filament\Resources\DiningTableResource;
use App\Models\DiningTable;
use App\Services\SettingsService;
use App\Support\Access;
use App\Support\NumberInput;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Contracts\Support\Htmlable;

class ManageDiningTables extends ManageRecords
{
    use FixesTableSummaryQuery;

    protected static string $resource = DiningTableResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return app(SettingsService::class)->tablesEnabled()
            ? null
            : 'Manajemen meja dimatikan di Pengaturan > Pengaturan Usaha, jadi kasir memakai kolom ketik bebas. Nyalakan lagi di sana, atau hapus pengaturannya dengan menyimpan toggle "Aktifkan manajemen meja" dalam keadaan hidup.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('bulk')->label('Buat banyak meja')->icon('heroicon-o-squares-plus')->color('gray')
                ->visible(fn () => Access::can(auth()->user(), 'tables', 'create'))
                ->modalDescription('Membuat meja berurutan, mis. awalan "Meja " mulai 1 sebanyak 10 menjadi Meja 1 sampai Meja 10. Nama yang sudah ada dilewati.')
                ->form([
                    Forms\Components\Select::make('branch_id')->label('Cabang')->required()
                        ->options(fn () => Access::branchOptions(auth()->user()))
                        ->default(fn () => Access::branchScope(auth()->user()) ?? Access::branchOptions(auth()->user())->keys()->first())
                        ->disabled(fn () => Access::branchScope(auth()->user()) !== null)->dehydrated(),
                    Forms\Components\TextInput::make('prefix')->label('Awalan nama')->default('Meja ')->required()->maxLength(20),
                    Forms\Components\TextInput::make('start')->label('Mulai dari nomor')->required()->default('1')
                        ->type('text')->extraInputAttributes(['inputmode' => 'numeric', 'autocomplete' => 'off'])
                        ->rule(NumberInput::rule(maxDecimals: 0, min: '0', max: '10000'))
                        ->dehydrateStateUsing(fn ($state) => NumberInput::dehydrate($state, maxDecimals: 0)),
                    Forms\Components\TextInput::make('count')->label('Jumlah meja')->required()->default('10')
                        ->type('text')->extraInputAttributes(['inputmode' => 'numeric', 'autocomplete' => 'off'])
                        ->rule(NumberInput::rule(maxDecimals: 0, min: '1', max: '100'))
                        ->dehydrateStateUsing(fn ($state) => NumberInput::dehydrate($state, maxDecimals: 0)),
                    Forms\Components\TextInput::make('area')->label('Area')->maxLength(40),
                    Forms\Components\TextInput::make('capacity')->label('Kapasitas tiap meja')->required()->default('4')
                        ->type('text')->extraInputAttributes(['inputmode' => 'numeric', 'autocomplete' => 'off'])
                        ->rule(NumberInput::rule(maxDecimals: 0, min: '1', max: '100'))
                        ->dehydrateStateUsing(fn ($state) => NumberInput::dehydrate($state, maxDecimals: 0)),
                ])
                ->action(function (array $data) {
                    $made = 0;
                    for ($i = 0; $i < (int) $data['count']; $i++) {
                        $row = DiningTable::firstOrCreate(
                            ['branch_id' => $data['branch_id'], 'name' => $data['prefix'].((int) $data['start'] + $i)],
                            ['area' => $data['area'] ?: null, 'capacity' => (int) $data['capacity'], 'is_active' => true],
                        );
                        $made += $row->wasRecentlyCreated ? 1 : 0;
                    }
                    Notification::make()->success()->title("{$made} meja dibuat")->send();
                }),
            Actions\CreateAction::make(),
        ];
    }
}
