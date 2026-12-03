<?php

namespace App\Shipping\Buyers;

use App\Models\Lead;
use App\Models\Shipment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** One buyer of App\Shipping\Buyers\BuyerHistory: their leads (same phone) and parcels, counted. */
final class BuyerRow
{
    /**
     * @param  list<int>  $leadIds
     * @param  list<string>  $returnReasons
     * @param  Collection<int, Shipment>  $shipments
     */
    public function __construct(
        public readonly string $key,
        public readonly string $name,
        public readonly ?string $phone,
        public readonly array $leadIds,
        public readonly Lead $latestLead,
        public readonly string $group,
        public readonly int $parcels,
        public readonly int $delivered,
        public readonly int $returned,
        public readonly int $failedAttempts,
        public readonly int $deliveredValue,
        public readonly string $address,
        public readonly string $kecamatan,
        public readonly string $kota,
        public readonly ?string $courier,
        public readonly array $returnReasons,
        public readonly ?Carbon $lastAt,
        public readonly Collection $shipments,
    ) {}

    public function groupLabel(): string
    {
        return BuyerHistory::GROUPS[$this->group];
    }

    /** "Klojen, Kota Malang" */
    public function area(): string
    {
        return implode(', ', array_filter([$this->kecamatan, $this->kota]));
    }
}
