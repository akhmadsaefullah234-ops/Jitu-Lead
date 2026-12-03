<?php

namespace App\Push;

use App\Enums\Role;
use App\Filament\Pages\Inbox;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Support\ShipmentActions;
use App\Jobs\SendPushAlert;
use App\Models\Lead;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WaMessage;
use App\Shipping\Buyers\BuyerRisk;
use App\Support\CurrentTenant;
use App\WhatsApp\MessageContent;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Decides who is told about a new lead or message, and what the notification says.
 * A new lead goes to the agency's admins and the lead's owner; a message goes to the lead's owner
 * (or the admins when nobody owns the lead yet). People can switch each kind off on their own.
 */
class Alerts
{
    public function __construct(private CurrentTenant $current) {}

    /** @param  string  $via  Where it came from, shown in the title ("formulir", "WhatsApp", ...) */
    public function newLead(Lead $lead, string $via, ?string $firstMessage = null): void
    {
        $tenant = $this->current->get();

        if ($tenant === null) {
            return;
        }

        $body = collect([$lead->name, $firstMessage ? Str::limit($firstMessage, 80) : ($lead->phone ?: $lead->email)])->filter()->implode(' · ');

        // Riwayat kirim (Prompt W): a buyer of a shop with shipping whose earlier parcels failed or came back. Team only.
        if (ShipmentActions::available() && filled($lead->phone) && ($risk = BuyerRisk::line(BuyerRisk::forLead($lead))) !== null) {
            $body .= "\n".Str::limit($risk, 160);
        }

        $this->send($this->recipients($tenant, $lead, withAdmins: true), 'notify_leads', [
            'title' => "Lead baru dari {$via}",
            'body' => $body,
            'url' => LeadResource::getUrl('edit', ['record' => $lead], tenant: $tenant),
            'tag' => 'lead-'.$lead->getKey(),
        ]);
    }

    /** Tells the new owner that a lead was handed to them. */
    public function leadMoved(Lead $lead): void
    {
        $tenant = $this->current->get();

        if ($tenant === null || $lead->owner_id === null) {
            return;
        }

        $this->send($this->recipients($tenant, $lead, withAdmins: false), 'notify_leads', [
            'title' => 'Lead dipindahkan ke Anda',
            'body' => collect([$lead->name, $lead->phone])->filter()->implode(' · '),
            'url' => LeadResource::getUrl('edit', ['record' => $lead], tenant: $tenant),
            'tag' => 'lead-'.$lead->getKey(),
        ]);
    }

    /** A buyer waiting to pay sent a picture, probably the transfer receipt: the owner and the admins check it. */
    public function paymentProof(Lead $lead, bool $uploaded = false): void
    {
        $tenant = $this->current->get();

        if ($tenant === null) {
            return;
        }

        $this->send($this->recipients($tenant, $lead, withAdmins: true), 'notify_messages', [
            'title' => 'Bukti transfer masuk, perlu dicek',
            'body' => collect([$lead->name, $lead->phone, $uploaded ? 'lewat halaman unggah' : null])->filter()->implode(' · '),
            'url' => $uploaded ? LeadResource::getUrl('edit', ['record' => $lead], tenant: $tenant) : Inbox::getUrl(['lead' => $lead->getKey()], tenant: $tenant),
            'tag' => 'payment-'.$lead->getKey(),
        ]);
    }

    /** A digital purchase was paid through iPaymu but the product has no access link: a person sends the access. */
    public function accessNeeded(Lead $lead): void
    {
        $tenant = $this->current->get();

        if ($tenant === null) {
            return;
        }

        $this->send($this->recipients($tenant, $lead, withAdmins: true), 'notify_messages', [
            'title' => 'Lunas lewat iPaymu, kirim akses',
            'body' => collect([$lead->name, $lead->property?->name])->filter()->implode(' · '),
            'url' => Inbox::getUrl(['lead' => $lead->getKey()], tenant: $tenant),
            'tag' => 'access-'.$lead->getKey(),
        ]);
    }

    /** The digital purchase form could not record the purchase on its own (App\Digital\FormPurchase): why, for a person. */
    public function purchaseNeedsAdmin(Lead $lead, string $why): void
    {
        $tenant = $this->current->get();

        if ($tenant === null) {
            return;
        }

        $this->send($this->recipients($tenant, $lead, withAdmins: true), 'notify_messages', [
            'title' => 'Pembelian formulir perlu dicek',
            'body' => Str::limit(collect([$lead->name, $why])->filter()->implode(' · '), 140),
            'url' => Inbox::getUrl(['lead' => $lead->getKey()], tenant: $tenant),
            'tag' => 'purchase-'.$lead->getKey(),
        ]);
    }

    public function newMessage(Lead $lead, WaMessage $message): void
    {
        $tenant = $this->current->get();

        if ($tenant === null) {
            return;
        }

        $text = $message->type === 'text' && filled($message->body) ? Str::limit(trim((string) $message->body), 100) : (MessageContent::preview($message) ?? 'Pesan');

        $this->send($this->recipients($tenant, $lead, withAdmins: $lead->owner_id === null), 'notify_messages', [
            'title' => 'Pesan WhatsApp dari '.($lead->name ?: $lead->phone),
            'body' => $text,
            'url' => Inbox::getUrl(['lead' => $lead->getKey()], tenant: $tenant),
            'tag' => 'chat-'.$lead->getKey(),
        ]);
    }

    /** A product or variant of the store reached its low-stock mark or ran out: the admins restock it (Prompt AA). */
    public function lowStock(string $label, int $left, string $url): void
    {
        $tenant = $this->current->get();

        if ($tenant === null) {
            return;
        }

        $this->send($tenant->activeUsers()->get()->filter(fn (User $u) => $u->pivot->role === Role::Admin)->values(), 'notify_leads', [
            'title' => $left <= 0 ? 'Stok habis' : 'Stok menipis',
            'body' => $label.($left <= 0 ? ' habis, tidak bisa dibeli di toko.' : " tinggal {$left}."),
            'url' => $url,
            'tag' => 'stock-'.md5($label),
        ]);
    }

    /** A store order that CS must look at (the buyer already had an open order, nothing was overwritten). */
    public function storeOrderReview(Lead $lead, string $number): void
    {
        $tenant = $this->current->get();

        if ($tenant === null) {
            return;
        }

        $this->send($this->recipients($tenant, $lead, withAdmins: true), 'notify_leads', [
            'title' => 'Pesanan toko perlu dicek',
            'body' => collect([$number, $lead->name])->filter()->implode(' · '),
            'url' => LeadResource::getUrl('edit', ['record' => $lead], tenant: $tenant),
            'tag' => 'store-'.$number,
        ]);
    }

    /** @return Collection<int, User> */
    private function recipients(Tenant $tenant, Lead $lead, bool $withAdmins): Collection
    {
        $members = $tenant->activeUsers()->get();

        return $members->filter(fn (User $u) => $u->getKey() === $lead->owner_id
            || ($withAdmins && $u->pivot->role === Role::Admin))->values();
    }

    /**
     * @param  Collection<int, User>  $people
     * @param  array{title: string, body: string, url: string, tag?: string}  $payload
     */
    private function send(Collection $people, string $preference, array $payload): void
    {
        $ids = $people->filter(fn (User $u) => $u->{$preference})->pluck('id')->all();

        if ($ids !== [] && app(PushTransport::class)->enabled()) {
            SendPushAlert::dispatch($ids, $payload);
        }
    }
}
