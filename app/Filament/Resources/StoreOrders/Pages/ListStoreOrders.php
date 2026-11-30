<?php

namespace App\Filament\Resources\StoreOrders\Pages;

use App\Filament\Concerns\InSettingsAndTools;
use App\Filament\Resources\StoreOrders\StoreOrderResource;
use Filament\Resources\Pages\ListRecords;

class ListStoreOrders extends ListRecords
{
    use InSettingsAndTools;

    protected static string $resource = StoreOrderResource::class;
}
