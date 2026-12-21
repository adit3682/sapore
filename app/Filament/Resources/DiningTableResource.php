<?php

namespace App\Filament\Resources;

use App\Filament\Resources\DiningTableResource\Pages;
use App\Filament\Support\ChecksAccess;
use App\Filament\Support\ScopesToBranch;
use App\Models\DiningTable;
use App\Support\Access;
use App\Support\NumberInput;
use Closure;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Daftar meja per cabang. Dipakai kasir bila "Manajemen meja" diaktifkan di Pengaturan Usaha. */
class DiningTableResource extends Resource
{
    use ChecksAccess, ScopesToBranch;

    protected static string $accessKey = 'tables';
    protected static ?string $model = DiningTable::class;
    protected static ?string $navigationIcon = 'heroicon-o-squares-2x2';
    protected static ?string $navigationGroup = 'Penjualan';
    protected static ?string $modelLabel = 'Meja';
    protected static ?string $pluralModelLabel = 'Meja';
    protected static ?int $navigationSort = 16;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Select::make('branch_id')->label('Cabang')->required()
                ->options(fn () => Access::branchOptions(auth()->user()))
                ->default(fn () => Access::branchScope(auth()->user()))
                ->disabled(fn () => Access::branchScope(auth()->user()) !== null)->dehydrated()->live(),
            Forms\Components\TextInput::make('name')->label('Nama meja')->required()->maxLength(30)->placeholder('Meja 7')
                ->rules([
                    fn (Forms\Get $get, ?Model $record): Closure => function (string $attribute, $value, Closure $fail) use ($get, $record) {
                        $dup = DiningTable::where('branch_id', $get('branch_id'))->where('name', $value)
                            ->when($record, fn ($q) => $q->whereKeyNot($record->id))->exists();
                        if ($dup) {
                            $fail('Nama meja sudah dipakai di cabang ini.');
                        }
                    },
                ]),
            Forms\Components\TextInput::make('area')->label('Area')->maxLength(40)->placeholder('Indoor, Outdoor, VIP, Lantai 2'),
            Forms\Components\TextInput::make('capacity')->label('Kapasitas (kursi)')->required()
                ->type('text')->extraInputAttributes(['inputmode' => 'numeric', 'autocomplete' => 'off'])
                ->rule(NumberInput::rule(maxDecimals: 0, min: '1', max: '100'))
                ->dehydrateStateUsing(fn ($state) => NumberInput::dehydrate($state, maxDecimals: 0))
                ->default('4'),
            Forms\Components\Toggle::make('is_active')->label('Tersedia untuk kasir')->default(true)
                ->helperText('Matikan HANYA bila meja ditutup (rusak/direnovasi). Kosong atau terisi tidak diatur di sini: itu otomatis mengikuti order di kasir (dan tombol Kosongkan setelah pelanggan pergi).'),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('Meja')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('area')->label('Area')->placeholder('-')->sortable(),
                Tables\Columns\TextColumn::make('capacity')->label('Kursi')->alignEnd(),
                Tables\Columns\TextColumn::make('branch.name')->label('Cabang'),
                Tables\Columns\TextColumn::make('state')->label('Status (otomatis)')->badge()
                    ->state(fn (DiningTable $r) => ! $r->is_active ? 'Nonaktif' : match ($r->occupancy()) {'open' => 'Menunggu bayar', 'seated' => 'Terisi', default => 'Kosong'})
                    ->color(fn (string $state) => match ($state) {'Menunggu bayar' => 'warning', 'Terisi' => 'danger', 'Nonaktif' => 'gray', default => 'success'})
                    ->description(fn (DiningTable $r) => $r->heldOrder?->number),
                Tables\Columns\ToggleColumn::make('is_active')->label('Tersedia')->tooltip('Tutup meja (rusak/renovasi). Bukan status terisi.')
                    ->disabled(fn () => ! Access::can(auth()->user(), 'tables', 'update')),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('branch_id')->label('Cabang')
                    ->options(fn () => Access::branchOptions(auth()->user())),
                Tables\Filters\TernaryFilter::make('is_active')->label('Aktif'),
            ])
            ->actions([
                Tables\Actions\Action::make('release')->label('Kosongkan')->icon('heroicon-o-arrow-uturn-left')->color('gray')
                    ->visible(fn (DiningTable $r) => $r->occupancy() === 'seated' && Access::can(auth()->user(), 'table_status', 'update'))
                    ->requiresConfirmation()->modalDescription('Pelanggan sudah pergi? Meja akan kembali berstatus Kosong.')
                    ->action(function (DiningTable $record) {
                        app(\App\Services\TableService::class)->release($record, auth()->user());
                        \Filament\Notifications\Notification::make()->success()->title("{$record->name} dikosongkan")->send();
                    }),
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->defaultSort('name')
            ->poll('10s'); // status terisi/kosong ikut berubah tanpa memuat ulang
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageDiningTables::route('/')];
    }
}
