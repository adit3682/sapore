<?php

namespace App\Filament\Resources;

use App\Filament\Resources\PrintJobResource\Pages;
use App\Filament\Support\ChecksAccess;
use App\Filament\Support\ScopesToBranch;
use App\Models\PrintJob;
use App\Services\PrintService;
use App\Support\Access;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

/** Antrean Cetak: riwayat semua pekerjaan cetak; yang gagal bisa dikirim ulang. Hanya dibaca. */
class PrintJobResource extends Resource
{
    use ChecksAccess, ScopesToBranch;

    protected static string $accessKey = 'print_jobs';
    protected static ?string $model = PrintJob::class;
    protected static ?string $navigationIcon = 'heroicon-o-queue-list';
    protected static ?string $navigationGroup = 'Penjualan';
    protected static ?string $modelLabel = 'Antrean Cetak';
    protected static ?string $pluralModelLabel = 'Antrean Cetak';
    protected static ?int $navigationSort = 19;

    private const KINDS = ['kitchen' => 'Dapur', 'receipt' => 'Struk', 'recap' => 'Rekap', 'test' => 'Tes'];

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('printer'))
            ->columns([
                Tables\Columns\TextColumn::make('created_at')->label('Waktu')->dateTime('d M H:i:s')->sortable(),
                Tables\Columns\TextColumn::make('kind')->label('Jenis')->badge()->formatStateUsing(fn (string $state) => self::KINDS[$state] ?? $state),
                Tables\Columns\TextColumn::make('title')->label('Judul')->searchable()->limit(40),
                Tables\Columns\TextColumn::make('printer.name')->label('Printer')->placeholder('-'),
                Tables\Columns\TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (string $state) => ['pending' => 'Menunggu', 'done' => 'Tercetak', 'failed' => 'Gagal'][$state] ?? $state)
                    ->color(fn (string $state) => ['pending' => 'warning', 'done' => 'success', 'failed' => 'danger'][$state] ?? 'gray'),
                Tables\Columns\TextColumn::make('attempts')->label('Coba')->alignEnd(),
                Tables\Columns\TextColumn::make('last_error')->label('Keterangan')->limit(50)->tooltip(fn (PrintJob $r) => $r->last_error)->placeholder('-'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->label('Status')
                    ->options(['pending' => 'Menunggu', 'done' => 'Tercetak', 'failed' => 'Gagal']),
                Tables\Filters\SelectFilter::make('kind')->label('Jenis')->options(self::KINDS),
            ])
            ->actions([
                Tables\Actions\Action::make('view')->label('Lihat')->icon('heroicon-o-eye')->color('gray')
                    ->modalHeading(fn (PrintJob $r) => $r->title)
                    ->modalContent(fn (PrintJob $r) => new HtmlString('<pre style="font-family:monospace;font-size:13px;line-height:1.35;overflow-x:auto">'.e($r->content).'</pre>'))
                    ->modalSubmitAction(false)->modalCancelActionLabel('Tutup'),
                Tables\Actions\Action::make('retry')->label('Kirim ulang')->icon('heroicon-o-arrow-path')
                    ->visible(fn (PrintJob $r) => $r->status !== 'done' && Access::can(auth()->user(), 'print_jobs', 'update'))
                    ->action(function (PrintJob $record) {
                        $job = app(PrintService::class)->send($record);
                        $job->status === 'done'
                            ? Notification::make()->success()->title('Tercetak')->send()
                            : Notification::make()->danger()->title('Masih gagal')->body((string) $job->last_error)->send();
                    }),
            ])
            ->defaultSort('created_at', 'desc')
            ->poll('10s');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListPrintJobs::route('/')];
    }
}
