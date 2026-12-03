<?php

namespace App\Shipping\Buyers;

use App\Models\BuyerRiskOverride;
use App\Models\Lead;
use App\Models\Shipment;
use App\Shipping\Carriers\ShipmentStatus;
use App\Support\CurrentTenant;
use Illuminate\Support\Collection;

/**
 * Peringatan risiko retur (Prompt W): how a buyer's earlier parcels went, for CS only. Read live from this agency's
 * leads and shipments (never another agency's, never sent to an outside service, never shown to the AI or the buyer).
 *
 * - high ("Tinggi"): at least one return caused by the buyer, or two returns of any cause;
 * - attention ("Perhatian"): a failed delivery or one return, or the address is like that of another buyer who had a
 *   return (similar address only ever gives "Perhatian");
 * - good ("Baik"): received a parcel without returns.
 *
 * A failure or return the courier caused (shipments.return_cause = courier) never counts against the buyer. Each
 * reason names the parcel (resi) and date; a return without a recorded cause says "alasan belum dicatat". The area
 * line (returns of the kecamatan, from 10 final parcels and at 20%) is information about the area, not a mark on the
 * buyer. An admin can correct or remove a buyer's level (BuyerRiskOverride, by phone, logged).
 */
final class BuyerRisk
{
    public const HIGH = 'high';

    public const ATTENTION = 'attention';

    public const GOOD = 'good';

    public const LABELS = [self::HIGH => 'Tinggi', self::ATTENTION => 'Perhatian', self::GOOD => 'Baik'];

    public const COLORS = [self::HIGH => 'danger', self::ATTENTION => 'warning', self::GOOD => 'success'];

    public const AREA_MIN_PARCELS = 10;

    public const AREA_MIN_RATE = 0.2;

    /** Per request (scoped binding, App\Providers\AppServiceProvider): area lines and the returned addresses. */
    private static function cache(): \ArrayObject
    {
        return app(self::class.'.cache');
    }

    public static function flush(): void
    {
        self::cache()->exchangeArray([]);
    }

    /**
     * The assessment of $lead, computed together with $batch (e.g. the page of a table) once per request.
     *
     * @param  Collection<int, Lead>  $batch
     */
    public static function cached(Lead $lead, Collection $batch): RiskAssessment
    {
        $key = 'lead:'.$lead->getKey();

        if (! self::cache()->offsetExists($key)) {
            foreach (self::forLeads($batch->push($lead)) as $id => $risk) {
                self::cache()['lead:'.$id] = $risk;
            }
        }

        return self::cache()[$key];
    }

    public static function forLead(Lead $lead): RiskAssessment
    {
        return self::forLeads(collect([$lead]))[$lead->getKey()];
    }

    /**
     * @param  Collection<int, Lead>  $leads
     * @return array<int, RiskAssessment> by lead id
     */
    public static function forLeads(Collection $leads): array
    {
        $leads = $leads->filter()->unique(fn ($l) => $l->getKey())->values();
        $phones = $leads->pluck('phone')->filter()->unique()->values()->all();

        $siblings = $phones === [] ? collect() : Lead::query()->whereIn('phone', $phones)
            ->get(['id', 'name', 'phone', 'shipping_address', 'shipping_address_parts', 'deal_value', 'order_items', 'shipping_cost']);
        $all = $siblings->merge($leads)->unique(fn ($l) => $l->getKey());
        $parcels = BuyerHistory::parcelsOf($all->pluck('id')->all());
        $overrides = $phones === [] ? collect() : BuyerRiskOverride::query()->with('user:id,name')->whereIn('phone', $phones)->get()->keyBy('phone');

        $out = [];

        foreach ($leads as $lead) {
            $own = filled($lead->phone) ? $all->where('phone', $lead->phone) : collect([$lead]);
            $mine = $own->flatMap(fn (Lead $l) => ($parcels->get($l->getKey()) ?? collect())->each(fn (Shipment $s) => $s->setRelation('lead', $l)))->sortBy('id')->values();

            $out[$lead->getKey()] = self::assess($lead, $mine, $overrides->get((string) $lead->phone));
        }

        return $out;
    }

    /** @param  Collection<int, Shipment>  $parcels  every parcel of the buyer (all their leads) */
    public static function assess(Lead $lead, Collection $parcels, ?BuyerRiskOverride $override = null): RiskAssessment
    {
        $counted = $parcels->filter(fn (Shipment $s) => $s->return_cause !== Shipment::CAUSE_COURIER);
        $returns = $counted->filter(fn (Shipment $s) => in_array($s->status, BuyerHistory::RETURN_STATUSES, true));
        $buyerReturns = $returns->filter(fn (Shipment $s) => $s->return_cause === Shipment::CAUSE_BUYER);
        $failures = $counted->filter(fn (Shipment $s) => ! in_array($s->status, BuyerHistory::RETURN_STATUSES, true) && BuyerHistory::everFailed($s));
        $delivered = $parcels->filter(fn (Shipment $s) => $s->status === ShipmentStatus::DELIVERED);

        $reasons = [
            ...$returns->map(fn (Shipment $s) => 'Retur: '.BuyerHistory::returnReason($s)),
            ...$failures->map(fn (Shipment $s) => 'Gagal antar '.max(1, $s->deliveryAttempts()).'x ('.BuyerHistory::evidence($s).')'),
        ];

        $level = match (true) {
            $buyerReturns->isNotEmpty() || $returns->count() >= 2 => self::HIGH,
            $returns->isNotEmpty() || $failures->isNotEmpty() => self::ATTENTION,
            default => null,
        };

        if ($level === null && ($similar = self::similarAddress($lead)) !== null) {
            $level = self::ATTENTION;
            $reasons[] = $similar;
        }

        if ($level === null && $delivered->isNotEmpty()) {
            $level = self::GOOD;
            $reasons[] = 'Pernah menerima '.$delivered->count().' paket tanpa retur (terakhir '.BuyerHistory::evidence($delivered->last()).')';
        }

        return new RiskAssessment(
            level: $override !== null ? $override->level : $level,
            reasons: array_values($reasons),
            area: self::area($lead),
            computed: $level,
            override: $override,
        );
    }

    /** "Alamat mirip pembeli lain yang pernah retur (resi ..., tgl)" or null. Other buyers of this agency only. */
    public static function similarAddress(Lead $lead): ?string
    {
        $parts = (array) $lead->shipping_address_parts;
        $street = self::street((string) ($parts['street'] ?? $lead->shipping_address));
        $kecamatan = mb_strtolower(trim((string) ($parts['kecamatan'] ?? '')));

        if (mb_strlen($street) < 8 || $kecamatan === '') {
            return null;
        }

        $match = collect(self::returnedAddresses()[$kecamatan] ?? [])->first(fn (array $other) => $other['lead_id'] !== $lead->getKey()
            && ($other['phone'] === null || $other['phone'] !== $lead->phone) && self::similar($street, $other['street']));

        return $match === null ? null : 'Alamat mirip pembeli lain yang pernah retur ('.$match['evidence'].')';
    }

    /**
     * Streets of this agency's buyers whose parcel came back (not the courier's fault), by lowercase kecamatan; read
     * once per request.
     *
     * @return array<string, list<array{lead_id: int, phone: ?string, street: string, evidence: string}>>
     */
    private static function returnedAddresses(): array
    {
        $key = 'returned:'.(app(CurrentTenant::class)->id() ?? 0);

        if (isset(self::cache()[$key])) {
            return self::cache()[$key];
        }

        $parcels = Shipment::query()->whereIn('status', BuyerHistory::RETURN_STATUSES)
            ->where(fn ($q) => $q->whereNull('return_cause')->orWhere('return_cause', '!=', Shipment::CAUSE_COURIER))
            ->with('lead:id,phone,shipping_address,shipping_address_parts')->latest('id')->limit(5000)->get(['id', 'lead_id', 'awb', 'delivery_failed_at', 'final_at', 'created_at']);

        $out = [];

        foreach ($parcels as $parcel) {
            $lead = $parcel->lead;
            $parts = (array) $lead?->shipping_address_parts;
            $kec = mb_strtolower(trim((string) ($parts['kecamatan'] ?? '')));

            if ($lead === null || $kec === '') {
                continue;
            }

            $out[$kec][] = ['lead_id' => $lead->getKey(), 'phone' => $lead->phone, 'street' => self::street((string) ($parts['street'] ?? $lead->shipping_address)), 'evidence' => BuyerHistory::evidence($parcel)];
        }

        return self::cache()[$key] = $out;
    }

    /** Lowercase street without punctuation, "jalan" as "jl", single spaces. */
    public static function street(string $text): string
    {
        $text = mb_strtolower($text);
        $text = preg_replace('/\bjalan\b|\bjln\b/u', 'jl', $text);
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text);

        return trim(preg_replace('/\s+/', ' ', $text));
    }

    public static function similar(string $a, string $b): bool
    {
        if ($a === '' || $b === '') {
            return false;
        }

        if ($a === $b) {
            return true;
        }

        // The numbers (house, RT/RW, block) must be the same: "No. 5" and "No. 9" on one street are two houses.
        preg_match_all('/\d+/', $a, $na);
        preg_match_all('/\d+/', $b, $nb);

        if ($na[0] !== $nb[0]) {
            return false;
        }

        similar_text($a, $b, $percent);

        return $percent >= 85;
    }

    /**
     * "Kecamatan Klojen: 3 dari 12 paket retur (25%)" when the area has AREA_MIN_PARCELS final parcels and at least
     * AREA_MIN_RATE of them came back. Information on the area only.
     */
    public static function area(Lead $lead): ?string
    {
        $parts = (array) $lead->shipping_address_parts;
        $kecamatan = trim((string) ($parts['kecamatan'] ?? ''));
        $kota = trim((string) ($parts['kota'] ?? ''));

        if ($kecamatan === '') {
            return null;
        }

        $key = mb_strtolower($kecamatan.'|'.$kota);

        if (self::cache()->offsetExists($key)) {
            return self::cache()[$key];
        }

        $leads = Lead::query()->where('shipping_address_parts->kecamatan', $kecamatan)->when($kota !== '', fn ($q) => $q->where('shipping_address_parts->kota', $kota))->select('id');
        $counts = Shipment::query()->whereIn('lead_id', $leads)->whereIn('status', [ShipmentStatus::DELIVERED, ShipmentStatus::RETURNED])
            ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        $final = (int) $counts->sum();
        $returned = (int) ($counts[ShipmentStatus::RETURNED] ?? 0);

        return self::cache()[$key] = $final >= self::AREA_MIN_PARCELS && $returned / $final >= self::AREA_MIN_RATE
            ? 'Info wilayah: Kecamatan '.$kecamatan.' '.$returned.' dari '.$final.' paket retur ('.(int) round($returned / $final * 100).'%)'
            : null;
    }

    /** "⚠ Risiko retur Tinggi: Retur: ... · ..." for a notification line, or null when there is nothing to warn about. */
    public static function line(RiskAssessment $risk): ?string
    {
        if (! in_array($risk->level, [self::HIGH, self::ATTENTION], true)) {
            return null;
        }

        return '⚠ Riwayat kirim '.self::LABELS[$risk->level].': '.implode('; ', array_slice($risk->reasons, 0, 2));
    }
}
