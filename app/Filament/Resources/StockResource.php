<?php

namespace App\Filament\Resources;

use App\Support\Access;
use App\Filament\Support\ScopesToBranch;
use App\Filament\Support\ChecksAccess;
use App\Filament\Resources\StockResource\Pages;
use App\Models\Branch;
use App\Models\Stock;
use App\Models\Unit;
use App\Services\RecipeCostService;
use App\Exceptions\ConversionException;
use App\Services\StockService;
use App\Services\UnitConverter;
use App\Support\NumberInput;
use App\Support\StockStatus;
use Filament\Forms;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class StockResource extends Resource
{
    use ChecksAccess, ScopesToBranch;

    protected static string $accessKey = 'stock';

    protected static ?string $model = Stock::class;

    protected static ?string $navigationIcon = 'heroicon-o-archive-box';

    protected static ?string $navigationGroup = 'Inventory';

    protected static ?string $modelLabel = 'Stok Bahan';

    protected static ?string $pluralModelLabel = 'Stok Bahan';

    protected static ?int $navigationSort = 10;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['ingredient.baseUnit', 'ingredient.category', 'branch']))
            ->columns([
                Tables\Columns\TextColumn::make('ingredient.code')->label('Kode')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('ingredient.name')->label('Nama Bahan')->searchable(),
                Tables\Columns\TextColumn::make('ingredient.category.name')->label('Kategori')->placeholder('-'),
                Tables\Columns\TextColumn::make('branch.name')->label('Cabang')
                    ->visible(fn () => Access::branchScope(auth()->user()) === null)
                    ->badge(),
                Tables\Columns\TextColumn::make('quantity')->label('Stok')
                    ->formatStateUsing(fn ($state) => NumberInput::formatDisplay($state))->sortable()
                    ->suffix(fn (Stock $r) => ' '.$r->ingredient->baseUnit?->symbol),
                Tables\Columns\TextColumn::make('ingredient.min_stock')->label('Min')
                    ->formatStateUsing(fn ($state) => NumberInput::formatDisplay($state))
                    ->suffix(fn (Stock $r) => ' '.$r->ingredient->baseUnit?->symbol),
                Tables\Columns\TextColumn::make('nilai')->label('Nilai')
                    ->state(fn (Stock $r) => RecipeCostService::rupiah(bcmul((string) $r->quantity, (string) $r->ingredient->avg_cost, 2))),
                Tables\Columns\TextColumn::make('status')->label('Status')->badge()
                    ->state(fn (Stock $r) => StockStatus::for($r->quantity, $r->ingredient->min_stock))
                    ->formatStateUsing(fn (string $state) => StockStatus::label($state))
                    ->color(fn (string $state) => StockStatus::color($state)),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('branch_id')->label('Cabang')
                    ->options(fn () => Access::branchOptions(auth()->user()))
                    ->default(fn () => Access::branchScope(auth()->user()))
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn ($query, $v) => $query->where('stocks.branch_id', $v))),
                Tables\Filters\SelectFilter::make('status')->label('Status')
                    ->options(['critical' => 'Kritis', 'low' => 'Rendah', 'ok' => 'Aman'])
                    ->query(function (Builder $query, array $data) {
                        $min = '(select min_stock from ingredients where ingredients.id = stocks.ingredient_id)';

                        return match ($data['value'] ?? null) {
                            'critical' => $query->whereRaw("{$min} > 0 and stocks.quantity < 0.5 * {$min}"),
                            'low' => $query->whereRaw("{$min} > 0 and stocks.quantity >= 0.5 * {$min} and stocks.quantity < {$min}"),
                            'ok' => $query->whereRaw("({$min} <= 0 or stocks.quantity >= {$min})"),
                            default => $query,
                        };
                    }),
            ])
            ->actions([
                Tables\Actions\Action::make('waste')->visible(fn () => Access::can(auth()->user(), 'stock', 'waste'))->label('Waste')->icon('heroicon-o-trash')->color('danger')
                    ->form(fn (Stock $record) => [
                        Forms\Components\Placeholder::make('branch_name')->label('Cabang')
                            ->content($record->branch?->name ?? '-'),
                        Forms\Components\TextInput::make('qty')->label('Jumlah terbuang')->required()
                            ->type('text')->extraInputAttributes(['inputmode' => 'decimal', 'autocomplete' => 'off'])
                            ->rule(NumberInput::rule(maxDecimals: 4, min: '0.0001', max: '10000000'))
                            ->dehydrateStateUsing(fn ($state) => NumberInput::dehydrate($state, maxDecimals: 4))
                            ->live(onBlur: true),
                        Forms\Components\Select::make('unit_id')->label('Satuan')->required()
                            ->options(fn () => Unit::orderBy('symbol')->pluck('symbol', 'id'))
                            ->default($record->ingredient->base_unit_id)->live(),
                        Forms\Components\Placeholder::make('preview_waste')->label('Ringkasan stok')
                            ->content(function (Get $get) use ($record) {
                                $sym = $record->ingredient->baseUnit?->symbol ?? '';
                                $cur = NumberInput::formatDisplay($record->quantity);
                                $q = NumberInput::parseOrNull($get('qty'), maxDecimals: 4);
                                $unitId = $get('unit_id');
                                if ($q === null || ! $unitId || bccomp($q, '0', 4) <= 0) {
                                    return "Stok tersedia: {$cur} {$sym}";
                                }
                                try {
                                    $base = app(UnitConverter::class)->toBase($q, (int) $unitId, $record->ingredient);
                                    $after = bcsub((string) $record->quantity, $base, 4);
                                    $warn = bccomp($after, '0', 4) < 0 ? ' (melebihi stok!)' : '';

                                    return "Tersedia: {$cur} {$sym} | Dikurangi: ".NumberInput::formatDisplay($base)." {$sym} | Sisa: ".NumberInput::formatDisplay($after)." {$sym}{$warn}";
                                } catch (ConversionException $e) {
                                    return $e->getMessage();
                                }
                            }),
                        Forms\Components\Textarea::make('notes')->label('Alasan')->required()->rows(2),
                    ])
                    ->action(function (Stock $record, array $data) {
                        self::run(fn () => app(StockService::class)->waste(
                            $record->ingredient_id, $record->branch_id, $data['qty'], (int) $data['unit_id'], $data['notes'], auth()->id()
                        ), 'Waste dicatat');
                    }),
                Tables\Actions\Action::make('adjust')->visible(fn () => Access::can(auth()->user(), 'stock', 'adjust'))->label('Penyesuaian')->icon('heroicon-o-adjustments-horizontal')
                    ->form(fn (Stock $record) => [
                        Forms\Components\Placeholder::make('branch_name')->label('Cabang')
                            ->content($record->branch?->name ?? '-'),
                        Forms\Components\TextInput::make('delta')->label('Perubahan stok (+ / -)')->required()
                            ->type('text')->extraInputAttributes(['inputmode' => 'decimal', 'autocomplete' => 'off'])
                            ->rule(NumberInput::rule(maxDecimals: 4, min: '-10000000', max: '10000000', allowNegative: true, nonZero: true))
                            ->dehydrateStateUsing(fn ($state) => NumberInput::dehydrate($state, maxDecimals: 4, allowNegative: true))
                            ->helperText('Positif menambah, negatif mengurangi. Untuk hitung fisik massal gunakan Stock Opname.')
                            ->live(onBlur: true),
                        Forms\Components\Select::make('unit_id')->label('Satuan')->required()
                            ->options(fn () => Unit::orderBy('symbol')->pluck('symbol', 'id'))
                            ->default($record->ingredient->base_unit_id)->live(),
                        Forms\Components\Placeholder::make('preview_adjust')->label('Ringkasan stok')
                            ->content(function (Get $get) use ($record) {
                                $sym = $record->ingredient->baseUnit?->symbol ?? '';
                                $cur = NumberInput::formatDisplay($record->quantity);
                                $d = NumberInput::parseOrNull($get('delta'), maxDecimals: 4, allowNegative: true);
                                $unitId = $get('unit_id');
                                if ($d === null || ! $unitId || bccomp($d, '0', 4) === 0) {
                                    return "Stok saat ini: {$cur} {$sym}";
                                }
                                try {
                                    $abs = app(UnitConverter::class)->toBase(ltrim($d, '-'), (int) $unitId, $record->ingredient);
                                    $signed = str_starts_with($d, '-') ? bcmul($abs, '-1', 4) : $abs;
                                    $after = bcadd((string) $record->quantity, $signed, 4);
                                    $sign = bccomp($signed, '0', 4) > 0 ? '+' : '';
                                    $warn = bccomp($after, '0', 4) < 0 ? ' (stok jadi minus!)' : '';

                                    return "Saat ini: {$cur} {$sym} | Perubahan: {$sign}".NumberInput::formatDisplay($signed)." {$sym} | Saldo baru: ".NumberInput::formatDisplay($after)." {$sym}{$warn}";
                                } catch (ConversionException $e) {
                                    return $e->getMessage();
                                }
                            }),
                        Forms\Components\Textarea::make('notes')->label('Alasan')->required()->rows(2),
                    ])
                    ->action(function (Stock $record, array $data) {
                        self::run(fn () => app(StockService::class)->adjust(
                            $record->ingredient_id, $record->branch_id, $data['delta'], (int) $data['unit_id'], $data['notes'], auth()->id()
                        ), 'Penyesuaian dicatat');
                    }),
            ])
            ->defaultSort('ingredient_id')
            ->striped();
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListStocks::route('/')];
    }

    private static function run(\Closure $fn, string $successTitle): void
    {
        try {
            $fn();
            Notification::make()->success()->title($successTitle)->send();
        } catch (\Throwable $e) {
            Notification::make()->danger()->title('Gagal')->body($e->getMessage())->send();
        }
    }
}
