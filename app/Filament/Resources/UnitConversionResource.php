<?php

namespace App\Filament\Resources;

use App\Filament\Support\ChecksAccess;
use App\Filament\Resources\UnitConversionResource\Pages;
use App\Models\UnitConversion;
use App\Services\UnitConverter;
use App\Support\NumberInput;
use Filament\Notifications\Notification;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class UnitConversionResource extends Resource
{
    use ChecksAccess;

    protected static string $accessKey = 'master_data';

    protected static ?string $model = UnitConversion::class;

    protected static ?string $navigationIcon = 'heroicon-o-arrows-right-left';

    protected static ?string $navigationGroup = 'Master Data';

    protected static ?string $modelLabel = 'Konversi Satuan';

    protected static ?string $pluralModelLabel = 'Konversi Satuan';

    protected static ?int $navigationSort = 31;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Select::make('from_unit_id')->label('Dari satuan')
                ->relationship('fromUnit', 'symbol')->required()->searchable()->preload(),
            Forms\Components\Select::make('to_unit_id')->label('Ke satuan')
                ->relationship('toUnit', 'symbol')->required()->searchable()->preload()
                ->different('from_unit_id'),
            Forms\Components\TextInput::make('multiplier')->label('Pengali')->required()
                ->type('text')->extraInputAttributes(['inputmode' => 'decimal', 'autocomplete' => 'off'])
                ->formatStateUsing(fn ($state) => NumberInput::formatPlain($state))
                ->rule(NumberInput::rule(maxDecimals: 6, min: '0.000001', max: '1000000'))
                ->dehydrateStateUsing(fn ($state) => NumberInput::dehydrate($state, maxDecimals: 6))
                ->helperText('1 [dari satuan] = [pengali] [ke satuan]. Contoh: 1 kg = 1000 g. Arah sebaliknya dihitung otomatis.'),
            Forms\Components\Select::make('ingredient_id')->label('Khusus bahan (opsional)')
                ->relationship('ingredient', 'name')->searchable()->preload()
                ->placeholder('Berlaku untuk semua bahan')
                ->helperText('Isi bila konversi hanya untuk satu bahan, mis. 1 butir telur = 0,06 kg.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('fromUnit.symbol')->label('Dari')->badge(),
                Tables\Columns\TextColumn::make('multiplier')->label('Pengali')
                    ->formatStateUsing(fn ($state) => NumberInput::formatDisplay($state)),
                Tables\Columns\TextColumn::make('toUnit.symbol')->label('Ke')->badge(),
                Tables\Columns\TextColumn::make('ingredient.name')->label('Bahan')->placeholder('Umum'),
            ])
            ->actions([
                Tables\Actions\EditAction::make()
                    ->before(function (UnitConversion $record, array $data, Tables\Actions\EditAction $action) {
                        $broken = app(UnitConverter::class)->recipesBrokenByChange($record, $data);
                        if ($broken) {
                            Notification::make()->danger()
                                ->title('Tidak bisa mengubah konversi')
                                ->body(UnitConversion::blockedMessage($broken, 'diubah'))
                                ->send();
                            $action->halt();
                        }
                    }),
                Tables\Actions\DeleteAction::make()
                    ->before(function (UnitConversion $record, Tables\Actions\DeleteAction $action) {
                        $broken = app(UnitConverter::class)->recipesBrokenByChange($record);
                        if ($broken) {
                            Notification::make()->danger()
                                ->title('Tidak bisa menghapus konversi')
                                ->body(UnitConversion::blockedMessage($broken, 'dihapus'))
                                ->send();
                            $action->cancel();
                        }
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageUnitConversions::route('/')];
    }
}
