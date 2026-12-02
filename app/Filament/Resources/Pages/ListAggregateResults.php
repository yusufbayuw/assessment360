<?php

namespace App\Filament\Resources\Pages;

use App\Filament\Resources\AggregateResultResource;
use Filament\Resources\Pages\ListRecords;

class ListAggregateResults extends ListRecords
{
    protected static string $resource = AggregateResultResource::class;
}
