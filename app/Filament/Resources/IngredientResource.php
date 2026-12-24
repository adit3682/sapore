<?php

namespace App\Filament\Resources;

use App\Filament\Support\ChecksAccess;
use App\Filament\Resources\IngredientResource\Pages;
use App\Models\Ingredient;
use App\Models\Unit;
use App\Services\RecipeCostService;
use App\Support\NumberInput;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class IngredientResource extends Resource
{
    use ChecksAccess;

    protected static string $accessKey = 'master_data';

    protected static ?string $model = Ingredient::class;

    protected static ?string $navigationIcon = 'heroicon-o-cube';

    protected static ?string $navigationGroup = 'Master Data';

    protected static ?string $modelLabel = 'Bahan Baku';

    protected static ?string $pluralModelLabel = 'Bahan Baku';

    protected static ?int $navigationSort = 10;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('code')->label('Kode')->required()->maxLength(30)
                ->unique(ignoreRecord: true)->placeholder('BB-001'),
            Forms\Components\TextInput::make('name')->label('Nama bahan')->required()->maxLength(255),
            Forms\Components\Select::make('category_id')->label('Kategori')
                ->relationship('category', 'name', fn (Builder $query) => $query->where('type', 'ingredient'))
                ->searchable()->preload(),
            Forms\Components\TextInput::make('min_stock')->label('Stok minimum')->default(0)
                ->type('text')->extraInputAttributes(['inputmode' => 'decimal', 'autocomplete' => 'off'])
                ->formatStateUsing(fn ($state) => NumberInput::formatPlain($state))
                ->rule(NumberInput::rule(maxDecimals: 4, min: '0', max: '10000000'))
                ->dehydrateStateUsing(fn ($state) => NumberInput::dehydrate($state, maxDecimals: 4) ?? '0'),
            Forms\Components\TextInput::make('max_stock')->label('Stok maksimum')
                ->type('text')->extraInputAttributes(['inputmode' => 'decimal', 'autocomplete' => 'off'])
                ->formatStateUsing(fn ($state) => NumberInput::formatPlain($state))
                ->rule(NumberInput::rule(maxDecimals: 4, min: '0', max: '10000000'))
                ->rule(fn (Get $get) => function (string $attribute, mixed $value, \Closure $fail) use ($get): void {
                    $max = NumberInput::parseOrNull($value, maxDecimals: 4);
                    $min = NumberInput::parseOrNull($get('min_stock'), maxDecimals: 4);
                    if ($max !== null && $min !== null && bccomp($max, $min, 4) < 0) {
                        $fail('Stok maksimum tidak boleh lebih kecil dari stok minimum.');
                    }
                })
                ->dehydrateStateUsing(fn ($state) => NumberInput::dehydrate($state, maxDecimals: 4)),
            Forms\Components\Fieldset::make('Satuan dan harga')->columnSpanFull()->columns(3)->schema([
                Forms\Components\Select::make('base_unit_id')->label('Satuan dasar')
                    ->relationship('baseUnit', 'symbol')->required()->searchable()->preload()->live()
                    ->disabled(fn (?Ingredient $record) => (bool) $record?->exists)
                    ->helperText('Tidak bisa diubah setelah dibuat. Stok dan harga selalu dalam satuan ini.'),
                Forms\Components\TextInput::make('avg_cost')->label('Harga rata-rata')->default(0)
                    ->type('text')->extraInputAttributes(['inputmode' => 'decimal', 'autocomplete' => 'off'])
                    ->formatStateUsing(fn ($state) => NumberInput::formatPlain($state))
                    ->rule(NumberInput::rule(maxDecimals: 4, min: '0', max: '1000000000'))
                    ->dehydrateStateUsing(fn ($state) => NumberInput::dehydrate($state, maxDecimals: 4) ?? '0')
                    ->prefix('Rp')
                    ->suffix(fn (Get $get) => self::perUnit($get('base_unit_id')))
                    ->helperText('Diperbarui otomatis oleh penerimaan barang. Isi manual untuk saldo awal.'),
                Forms\Components\TextInput::make('last_cost')->label('Harga beli terakhir')->default(0)
                    ->type('text')->extraInputAttributes(['inputmode' => 'decimal', 'autocomplete' => 'off'])
                    ->formatStateUsing(fn ($state) => NumberInput::formatPlain($state))
                    ->rule(NumberInput::rule(maxDecimals: 4, min: '0', max: '1000000000'))
                    ->dehydrateStateUsing(fn ($state) => NumberInput::dehydrate($state, maxDecimals: 4) ?? '0')
                    ->prefix('Rp')
                    ->suffix(fn (Get $get) => self::perUnit($get('base_unit_id'))),
            ]),
            Forms\Components\Toggle::make('is_active')->label('Aktif')->default(true),
        ])->columns(2);
    }

    private static function perUnit(mixed $unitId): string
    {
        $symbol = $unitId ? Unit::find($unitId)?->symbol : null;

        return '/ '.($symbol ?? 'satuan dasar');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('baseUnit'))
            ->columns([
                Tables\Columns\TextColumn::make('code')->label('Kode')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('name')->label('Nama')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('category.name')->label('Kategori')->placeholder('-'),
                Tables\Columns\TextColumn::make('stocks_sum_quantity')->label('Stok total')
                    ->sum('stocks', 'quantity')->default(0)
                    ->formatStateUsing(fn ($state) => NumberInput::formatDisplay($state ?? '0'))
                    ->suffix(fn (Ingredient $r) => ' '.$r->baseUnit?->symbol),
                Tables\Columns\TextColumn::make('min_stock')->label('Min')
                    ->formatStateUsing(fn ($state) => NumberInput::formatDisplay($state))
                    ->suffix(fn (Ingredient $r) => ' '.$r->baseUnit?->symbol),
                Tables\Columns\TextColumn::make('avg_cost')->label('Harga (rata-rata)')
                    ->formatStateUsing(fn ($state, Ingredient $r) => RecipeCostService::rupiah($state).' / '.$r->baseUnit?->symbol)
                    ->description(fn (Ingredient $r) => bccomp((string) $r->last_cost, '0', 4) > 0
                        ? 'Beli terakhir '.RecipeCostService::rupiah($r->last_cost).' / '.$r->baseUnit?->symbol : null),
                Tables\Columns\IconColumn::make('is_active')->label('Aktif')->boolean(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('category_id')->label('Kategori')
                    ->relationship('category', 'name', fn (Builder $query) => $query->where('type', 'ingredient')),
                Tables\Filters\TernaryFilter::make('is_active')->label('Aktif'),
            ])
            ->actions([
                Tables\Actions\EditAction::make()
                    // harga berubah -> HPP resep yang memakai bahan ini ikut diperbarui
                    ->after(fn (Ingredient $record) => app(RecipeCostService::class)->recalculateForIngredient($record->id)),
            ])
            ->defaultSort('code');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageIngredients::route('/')];
    }
}
