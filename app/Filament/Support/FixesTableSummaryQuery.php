<?php

namespace App\Filament\Support;

use Illuminate\Database\Eloquent\Builder;

trait FixesTableSummaryQuery
{
    public function getAllTableSummaryQuery(): Builder
    {
        $query = $this->getFilteredTableQuery();

        if ($query->getModel() === null) {
            $model = static::getResource()::getModel();
            $query->setModel(new $model());
        }

        return $query;
    }
}