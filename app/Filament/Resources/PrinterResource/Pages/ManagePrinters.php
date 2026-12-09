<?php

namespace App\Filament\Resources\PrinterResource\Pages;

use App\Filament\Support\FixesTableSummaryQuery;

use App\Filament\Resources\PrinterResource;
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
