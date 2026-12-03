<?php

namespace App\Privacy;

use App\Models\Lead;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Shipping\Buyers\BuyerHistory;
use App\Shipping\Buyers\SafeSheet;
use App\Shipping\Carriers\ShipmentStatus;
use App\Support\Industry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * "Data Lead" of the platform panel (Prompt Z): the leads of the agencies that consented (PlatformLeadConsent), one
 * .xlsx sheet per business category plus Ringkasan. Only these columns: agency, name, phone, city/kecamatan, source,
 * stage, product/interest, value, date, and for shops the shipping group (Sukses, Retur, Gagal-Proses, Belum dikirim,
 * App\Shipping\Buyers\BuyerHistory's rule for the lead's newest parcel). Never chat text, payment proofs, bank data or
 * secrets. Deleted leads are left out (soft delete scope). Formula-safe (SafeSheet); a temporary file the caller
 * sends and deletes.
 */
final class PlatformLeadExport
{
    public const HEADER = ['Agensi', 'Nama', 'No. HP', 'Kota', 'Kecamatan', 'Sumber', 'Tahap', 'Produk/minat', 'Nilai (Rp)', 'Tanggal masuk'];

    /**
     * @param  array{industries?: list<string>, tenants?: list<int>, from?: ?string, until?: ?string}  $filters
     * @return array{path: string, rows: int, per_tenant: array<int, int>}
     */
    public function write(array $filters): array
    {
        $tenants = self::tenants($filters);
        $sheet = new SafeSheet;
        $perTenant = [];
        $summary = [];

        foreach (self::industries($filters) as $industry => $label) {
            $inIndustry = $tenants->filter(fn (Tenant $t) => $t->industry()->key === $industry);
            $retail = $industry === 'retail';
            $sheet->sheet($label, $retail ? [...self::HEADER, 'Kelompok kiriman'] : self::HEADER);

            foreach ($inIndustry as $tenant) {
                $count = 0;

                self::query($tenant, $filters)->chunkById(500, function (Collection $leads) use ($sheet, $tenant, $retail, &$count) {
                    $groups = $retail ? self::groups($leads) : [];

                    foreach ($leads as $lead) {
                        $parts = (array) $lead->shipping_address_parts;
                        $row = [
                            $tenant->name, $lead->name, $lead->phone, $parts['kota'] ?? $lead->location, $parts['kecamatan'] ?? null,
                            $lead->source?->name, $lead->stage?->name,
                            implode(' · ', array_filter([$lead->property?->name, $lead->variant, $lead->interest?->getLabel()])) ?: null,
                            $lead->deal_value !== null ? (int) $lead->deal_value : null,
                            $lead->created_at?->timezone($tenant->timezone ?: 'Asia/Jakarta')->format('Y-m-d'),
                        ];
                        $sheet->row($retail ? [...$row, $groups[$lead->getKey()] ?? BuyerHistory::GROUPS[BuyerHistory::NOT_SENT]] : $row);
                        $count++;
                    }
                }, 'leads.id', 'id');

                $perTenant[$tenant->getKey()] = $count;
                $summary[] = [$label, $tenant->name, $count];
            }
        }

        $sheet->sheet('Ringkasan', ['Kategori', 'Agensi', 'Jumlah lead']);

        foreach ($summary as $line) {
            $sheet->row($line);
        }

        return ['path' => $sheet->close(), 'rows' => array_sum($perTenant), 'per_tenant' => $perTenant];
    }

    /** @return Collection<int, Tenant> the consenting agencies the filters keep */
    public static function tenants(array $filters): Collection
    {
        $granted = PlatformLeadConsent::grantedTenantIds();
        $wanted = array_map('intval', (array) ($filters['tenants'] ?? []));

        return Tenant::query()->whereIn('id', $granted)->when($wanted !== [], fn ($q) => $q->whereIn('id', $wanted))->orderBy('name')->get()
            ->filter(fn (Tenant $t) => array_key_exists($t->industry()->key, self::industries($filters)))->values();
    }

    /** @return array<string, string> industry key => sheet name */
    public static function industries(array $filters): array
    {
        $all = Industry::options();
        $wanted = (array) ($filters['industries'] ?? []);

        return $wanted === [] ? $all : array_intersect_key($all, array_flip($wanted));
    }

    /** The agency's leads (not deleted) in the date range, without the tenant scope of the current request. */
    public static function query(Tenant $tenant, array $filters): Builder
    {
        $tz = $tenant->timezone ?: 'Asia/Jakarta';

        return Lead::query()->withoutGlobalScope('tenant')->where('leads.tenant_id', $tenant->getKey())
            ->with(['source' => fn ($q) => $q->withoutGlobalScopes(), 'stage' => fn ($q) => $q->withoutGlobalScopes(), 'property' => fn ($q) => $q->withoutGlobalScopes()])
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->where('leads.created_at', '>=', CarbonImmutable::parse($d, $tz)->startOfDay()->utc()))
            ->when($filters['until'] ?? null, fn ($q, $d) => $q->where('leads.created_at', '<', CarbonImmutable::parse($d, $tz)->addDay()->startOfDay()->utc()))
            ->select(['leads.id', 'leads.tenant_id', 'leads.name', 'leads.phone', 'leads.location', 'leads.shipping_address_parts', 'leads.lead_source_id', 'leads.stage_id',
                'leads.property_id', 'leads.variant', 'leads.interest', 'leads.deal_value', 'leads.created_at', 'leads.tracking_number']);
    }

    /** @return array<int, string> shipping group label by lead id (newest counted parcel, as Riwayat Pembeli) */
    private static function groups(Collection $leads): array
    {
        $parcels = Shipment::query()->withoutGlobalScope('tenant')->whereIn('lead_id', $leads->modelKeys())
            ->whereNotIn('state', [Shipment::CANCELLED, Shipment::FAILED])->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', ShipmentStatus::CANCELLED))
            ->orderBy('id')->get(['id', 'lead_id', 'status'])->groupBy('lead_id');

        return $leads->mapWithKeys(function (Lead $lead) use ($parcels) {
            $newest = ($parcels->get($lead->getKey()) ?? collect())->last();
            $group = match (true) {
                $newest === null => filled($lead->tracking_number) ? BuyerHistory::PROCESS : BuyerHistory::NOT_SENT,
                $newest->status === ShipmentStatus::DELIVERED => BuyerHistory::SUCCESS,
                in_array($newest->status, BuyerHistory::RETURN_STATUSES, true) => BuyerHistory::RETURNED,
                default => BuyerHistory::PROCESS,
            };

            return [$lead->getKey() => BuyerHistory::GROUPS[$group]];
        })->all();
    }
}
