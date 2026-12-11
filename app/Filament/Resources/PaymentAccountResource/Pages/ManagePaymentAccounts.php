<?php

namespace App\Filament\Resources\PaymentAccountResource\Pages;

use App\Filament\Resources\PaymentAccountResource;
use App\Filament\Support\FixesTableSummaryQuery;
use Filament\Actions;
use Filament\Resources\Pages\ManageRecords;

class ManagePaymentAccounts extends ManageRecords
{
    use FixesTableSummaryQuery;

    protected static string $resource = PaymentAccountResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}