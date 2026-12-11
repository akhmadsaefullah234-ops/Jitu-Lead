<?php

namespace App\Filament\Widgets\Dashboard;

use App\Shipping\Shipments\ShippingTasks;
use Filament\Widgets\Widget;

/** "Perlu ditindak" on the Dasbor (Prompt BB): the same list as the Pengiriman page, only when something waits. */
class ActionList extends Widget
{
    protected string $view = 'filament.widgets.dashboard.action-list';

    protected static ?int $sort = 1;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    /** @var list<array<string, mixed>>|null */
    private ?array $rows = null;

    public static function canView(): bool
    {
        return ShippingTasks::rows() !== [];
    }

    protected function getViewData(): array
    {
        return ['tasks' => $this->rows ??= ShippingTasks::rows()];
    }
}
