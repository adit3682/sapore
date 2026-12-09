<?php

namespace App\Filament\Resources\PrintJobResource\Pages;

use App\Filament\Support\FixesTableSummaryQuery;

use App\Filament\Resources\PrintJobResource;
use Filament\Resources\Pages\ListRecords;

class ListPrintJobs extends ListRecords
{
    use FixesTableSummaryQuery;

    protected static string $resource = PrintJobResource::class;
}
