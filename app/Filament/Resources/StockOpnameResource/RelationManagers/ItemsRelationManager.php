<?php

namespace App\Filament\Resources\StockOpnameResource\RelationManagers;

use App\Enums\StockOpnameStatus;
use App\Models\StockOpnameItem;
use App\Support\NumberInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    protected static ?string $title = 'Hitung Fisik';

    // kolom stok fisik bisa diisi langsung di tabel (dikunci otomatis setelah opname tidak Draft)
    public function isReadOnly(): bool
    {
        return false;
    }

    /** Deteksi perubahan >= 10x atau <= 1/10x terhadap stok sistem (> 0) untuk mencegah salah ketik nol / koma. */
    public static function isExtremeJump(StockOpnameItem $r): bool
    {
        if ($r->physical_qty === null || bccomp((string) $r->system_qty, '0', 4) <= 0) {
            return false;
        }
        if (bccomp((string) $r->physical_qty, '0', 4) <= 0) {
            return false;
        }
        $sys = (string) $r->system_qty;
        $phys = (string) $r->physical_qty;

        return bccomp($phys, bcmul($sys, '10', 4), 4) >= 0
            || bccomp(bcmul($phys, '10', 4), $sys, 4) <= 0;
    }

    public function table(Table $table): Table
    {
        $unit = fn (StockOpnameItem $r) => ' '.$r->ingredient->baseUnit?->symbol;

        return $table
            ->recordTitleAttribute('id')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['ingredient.baseUnit', 'opname']))
            ->columns([
                Tables\Columns\TextColumn::make('ingredient.code')->label('Kode')->searchable(),
                Tables\Columns\TextColumn::make('ingredient.name')->label('Nama Bahan')->searchable(),
                Tables\Columns\TextColumn::make('system_qty')->label('Stok sistem')
                    ->formatStateUsing(fn ($state) => NumberInput::formatDisplay($state))->suffix($unit)
                    // belum dihitung: tampilkan stok terkini; sudah dihitung: stok pada saat angka fisik diisi
                    ->state(fn (StockOpnameItem $r) => $r->physical_qty === null && $r->opname->status === StockOpnameStatus::Draft
                        ? $r->currentStock() : $r->system_qty),
                Tables\Columns\TextInputColumn::make('physical_qty')->label('Stok fisik')
                    ->type('text')
                    ->extraInputAttributes(['inputmode' => 'decimal', 'autocomplete' => 'off', 'placeholder' => 'Belum'])
                    ->getStateUsing(fn (StockOpnameItem $r) => NumberInput::formatPlain($r->physical_qty))
                    ->rules([NumberInput::rule(maxDecimals: 4, min: '0', max: '10000000')])
                    ->updateStateUsing(function (StockOpnameItem $record, $state) {
                        $normalized = NumberInput::dehydrate($state, maxDecimals: 4);
                        $record->update(['physical_qty' => $normalized]);

                        return NumberInput::formatPlain($normalized);
                    })
                    ->disabled(fn (StockOpnameItem $r) => $r->opname->status !== StockOpnameStatus::Draft),
                Tables\Columns\TextColumn::make('selisih')->label('Selisih')
                    ->state(function (StockOpnameItem $r) {
                        if ($r->physical_qty === null) {
                            return null;
                        }
                        $d = bcsub((string) $r->physical_qty, (string) $r->system_qty, 4);
                        $txt = (bccomp($d, '0', 4) > 0 ? '+' : '').rtrim(rtrim($d, '0'), '.') ?: '0';

                        return self::isExtremeJump($r) ? "{$txt} (cek!)" : $txt;
                    })
                    ->placeholder('belum dihitung')
                    ->color(function (StockOpnameItem $r) {
                        if ($r->physical_qty === null) {
                            return 'gray';
                        }
                        if (self::isExtremeJump($r)) {
                            return 'warning';
                        }
                        $c = bccomp((string) $r->physical_qty, (string) $r->system_qty, 4);

                        return $c === 0 ? 'success' : ($c > 0 ? 'info' : 'danger');
                    }),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('counted')->label('Status hitung')
                    ->placeholder('Semua')->trueLabel('Sudah dihitung')->falseLabel('Belum dihitung')
                    ->queries(
                        true: fn (Builder $query) => $query->whereNotNull('physical_qty'),
                        false: fn (Builder $query) => $query->whereNull('physical_qty'),
                        blank: fn (Builder $query) => $query,
                    ),
            ])
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(50)
            ->defaultSort('id');
    }
}
