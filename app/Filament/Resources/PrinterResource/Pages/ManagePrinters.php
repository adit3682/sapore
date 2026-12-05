<?php

namespace App\Filament\Resources\PrinterResource\Pages;

use App\Filament\Resources\PrinterResource;
use App\Filament\Support\FixesTableSummaryQuery;
use Filament\Actions;
use Filament\Resources\Pages\ManageRecords;

class ManagePrinters extends ManageRecords
{
    use FixesTableSummaryQuery;

    protected static string $resource = PrinterResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}