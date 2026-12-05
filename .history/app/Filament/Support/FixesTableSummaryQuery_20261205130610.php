<?php

namespace App\Filament\Support;

use Illuminate\Database\Eloquent\Builder;

trait FixesTableSummaryQuery
{
    protected function applyFiltersToTableQuery(Builder $query): Builder
    {
        if ($query->getModel() === null) {
            $model = static::getResource()::getModel();
            $query->setModel(new $model());
        }

        return parent::applyFiltersToTableQuery($query);
    }
}