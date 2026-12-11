<?php

namespace App\Filament\Support;

use App\Automation\StageAutomation;
use App\Filament\Resources\Leads\LeadResource;
use App\Models\Lead;
use App\Payments\PaymentInstructions;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/**
 * Prompt BC: a shop's "Pembayaran diterima" straight from the lead list and from the "Bukti transfer menunggu dicek"
 * row of Perlu ditindak, so a waiting proof can be handled there and not only in the Inbox. The same path as the
 * Inbox and lead page button (StageAutomation::paymentReceived), shown for the same leads (canConfirmPayment) that
 * have a proof waiting. Leads are looked up through LeadResource, so an agent reaches only their own.
 */
final class PaymentReceivedAction
{
    /** For a table row (the lead list). */
    public static function forRecord(string $name = 'paymentReceived'): Action
    {
        return self::configure(Action::make($name), fn (?Lead $record) => $record);
    }

    /** For a list of leads outside a table (Perlu ditindak): called with ['lead' => id]. */
    public static function forList(string $name = 'confirmPayment'): Action
    {
        return self::configure(Action::make($name), fn (?Lead $record, array $arguments) => self::find($arguments['lead'] ?? null));
    }

    /** The lead behind a Perlu ditindak button, when the viewer may reach it. */
    public static function find(mixed $id): ?Lead
    {
        return is_numeric($id) ? LeadResource::getEloquentQuery()->whereKey((int) $id)->first() : null;
    }

    /** A proof waits and the shop's button applies (the Inbox and lead page show it for the same leads). */
    public static function shows(?Lead $lead): bool
    {
        return $lead !== null && ! $lead->trashed() && $lead->payment_proof_at !== null && $lead->paid_at === null
            && app(StageAutomation::class)->canConfirmPayment($lead);
    }

    private static function configure(Action $action, \Closure $lead): Action
    {
        return $action
            ->label('Pembayaran diterima')->icon(Heroicon::OutlinedBanknotes)->color('success')->size('sm')
            ->visible(fn (?Lead $record = null, array $arguments = []) => self::shows($lead($record, $arguments)))
            ->requiresConfirmation()
            ->modalHeading(fn (?Lead $record = null, array $arguments = []) => 'Pembayaran '.($lead($record, $arguments)?->name ?? 'lead ini').' sudah masuk?')
            ->modalDescription(fn (?Lead $record = null, array $arguments = []) => PaymentInstructions::confirmDescription($lead($record, $arguments)))
            ->modalSubmitActionLabel('Pembayaran diterima')
            ->action(function (?Lead $record = null, array $arguments = []) use ($lead) {
                $target = $lead($record, $arguments);

                if (! self::shows($target)) {
                    Notification::make()->title('Pembayaran lead ini sudah dicatat atau tidak bisa dikonfirmasi di sini.')->warning()->send();

                    return;
                }

                app(StageAutomation::class)->paymentReceived($target, auth()->user());
                Notification::make()->title('Pembayaran dicatat diterima')->success()->send();
            });
    }
}
