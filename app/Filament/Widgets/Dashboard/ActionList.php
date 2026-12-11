<?php

namespace App\Filament\Widgets\Dashboard;

use App\Filament\Support\PaymentReceivedAction;
use App\Shipping\Shipments\ShippingTasks;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Widgets\Widget;

/** "Perlu ditindak" on the Dasbor (Prompt BB): the same list as the Pengiriman page, only when something waits. */
class ActionList extends Widget implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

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

    /** "Pembayaran diterima" on a waiting transfer proof (Prompt BC). */
    public function confirmPaymentAction(): Action
    {
        return PaymentReceivedAction::forList()->after(fn () => $this->rows = null);
    }
}
