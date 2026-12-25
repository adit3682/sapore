<?php

namespace App\Filament\Resources\PurchaseRequestResource\Pages;

use App\Filament\Resources\PurchaseRequestResource;
use App\Services\PurchaseRequestService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

class CreatePurchaseRequest extends CreateRecord
{
    protected static string $resource = PurchaseRequestResource::class;

    protected static ?string $title = 'Ajukan Kebutuhan';

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(PurchaseRequestService::class)->createManual($data, auth()->user());
        } catch (RuntimeException $e) {
            Notification::make()->danger()->title('Belum bisa diajukan')->body($e->getMessage())->send();
            $this->halt();
        }
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Permintaan pembelian dikirim';
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
