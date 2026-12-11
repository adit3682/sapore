<?php

namespace App\Filament\Support;

use Illuminate\Database\Eloquent\Builder;

trait FixesTableSummaryQuery
{
    public function getFilteredTableQuery(): Builder
    {
        $query = $this->getTable()->getQuery();

        if ($query->getModel() === null) {
            $model = static::getResource()::getModel();
            $query->setModel(new $model());
        }

        return $this->filterTableQuery($query);
    }

    public function getAllTableSummaryQuery(): Builder
    {
        return $this->getFilteredTableQuery();
    }
}