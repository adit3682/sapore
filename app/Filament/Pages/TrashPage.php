<?php

namespace App\Filament\Pages;

use App\Models\DailyMenuStock;
use App\Models\Menu;
use App\Models\Order;
use App\Support\Access;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Sampah: order dan menu yang dihapus. Bisa dipulihkan; dibuang permanen otomatis setelah 30 hari. */
class TrashPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationIcon = 'heroicon-o-trash';

    protected static ?string $navigationGroup = 'Pengaturan';

    protected static ?string $navigationLabel = 'Sampah';

    protected static ?string $title = 'Sampah';

    protected static ?string $slug = 'sampah';

    protected static ?int $navigationSort = 90;

    protected static string $view = 'filament.pages.trash';

    public string $tab = 'orders';

    public static function canAccess(): bool
    {
        return Access::can(auth()->user(), 'trash', 'view');
    }

    public function updatedTab(): void
    {
        $this->resetTable();
    }

    public function table(Table $table): Table
    {
        $orders = $this->tab === 'orders';
        $scope = Access::branchScope(auth()->user());

        return $table
            ->query($orders
                ? Order::onlyTrashed()->with('deleter')->when($scope !== null, fn ($q) => $q->where('branch_id', $scope))
                : Menu::onlyTrashed()->with('deleter'))
            ->defaultSort('deleted_at', 'desc')
            ->columns($orders ? [
                Tables\Columns\TextColumn::make('number')->label('No. Order')->searchable(),
                Tables\Columns\TextColumn::make('total')->label('Total')->formatStateUsing(fn ($state) => 'Rp '.number_format((float) $state, 0, ',', '.')),
                Tables\Columns\TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn ($state) => ['open' => 'Tersimpan', 'paid' => 'Dibayar', 'returned' => 'Retur', 'void' => 'Dibatalkan'][$state instanceof \BackedEnum ? $state->value : $state] ?? $state),
                Tables\Columns\TextColumn::make('deleted_at')->label('Dihapus')->dateTime('d M Y H:i')->sortable(),
                Tables\Columns\TextColumn::make('deleter.name')->label('Oleh')->placeholder('-'),
                Tables\Columns\TextColumn::make('delete_reason')->label('Alasan')->wrap(),
            ] : [
                Tables\Columns\TextColumn::make('code')->label('Kode')->searchable(),
                Tables\Columns\TextColumn::make('name')->label('Menu')->searchable(),
                Tables\Columns\TextColumn::make('deleted_at')->label('Dihapus')->dateTime('d M Y H:i')->sortable(),
                Tables\Columns\TextColumn::make('deleter.name')->label('Oleh')->placeholder('-'),
                Tables\Columns\TextColumn::make('delete_reason')->label('Alasan')->wrap(),
            ])
            ->actions([
                Tables\Actions\Action::make('restore')->label('Pulihkan')->icon('heroicon-o-arrow-uturn-left')
                    ->visible(fn () => Access::can(auth()->user(), 'trash', 'restore'))
                    ->requiresConfirmation()
                    ->action(function ($record) {
                        $record->restore();
                        $record->forceFill(['deleted_by' => null, 'delete_reason' => null])->save();
                        Notification::make()->success()->title('Dipulihkan')->send();
                    }),
                Tables\Actions\Action::make('purge')->label('Hapus permanen')->icon('heroicon-o-x-mark')->color('danger')
                    ->visible(fn () => Access::can(auth()->user(), 'trash', 'purge'))
                    ->requiresConfirmation()->modalDescription('Data ini hilang selamanya dan tidak bisa dipulihkan.')
                    ->action(function ($record) {
                        if ($record instanceof Menu && DailyMenuStock::where('menu_id', $record->id)->exists()) {
                            Notification::make()->danger()->title('Tidak bisa dihapus permanen')->body('Menu ini masih punya histori stok harian untuk rekap. Biarkan di Sampah agar histori tetap utuh.')->send();

                            return;
                        }
                        if ($record instanceof Order) {
                            $status = $record->status instanceof \BackedEnum ? $record->status->value : (string) $record->status;
                            if (in_array($status, ['paid', 'returned', 'void'], true) || DB::table('order_returns')->where('order_id', $record->id)->exists()) {
                                Notification::make()->danger()->title('Tidak bisa dihapus permanen')->body('Order ini masih bagian dari histori audit/rekap (dibayar/retur/void). Biarkan di Sampah agar rekap tetap utuh.')->send();

                                return;
                            }
                        }
                        try {
                            $record->forceDelete();
                            Notification::make()->success()->title('Dihapus permanen')->send();
                        } catch (QueryException) {
                            Notification::make()->danger()->title('Tidak bisa dihapus permanen')->body('Masih dipakai data lain.')->send();
                        }
                    }),
            ])
            ->emptyStateHeading('Sampah kosong');
    }
}
