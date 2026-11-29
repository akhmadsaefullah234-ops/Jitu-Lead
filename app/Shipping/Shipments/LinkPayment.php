<?php

namespace App\Shipping\Shipments;

use App\Models\Lead;
use App\Shipping\Carriers\RemoteOrder;
use App\Shipping\CourierChoice;

/**
 * How a parcel linked by hand ("Hubungkan resi", Impor resi, the repair commands) is paid and by which courier.
 * The provider's own order (Everpro's order list, matched by tracking number or TRD… order number) comes first,
 * then the lead (payment_type, deal_value or items + shipping). Nothing is assumed: an unknown way of paying is
 * never "transfer", a blank courier is never "JNE". Where the provider and the lead disagree, or the tracking
 * number does not look like the courier's, the person is warned before it is saved; the lead is never changed.
 */
final class LinkPayment
{
    /** Where the saved way of paying came from (shipments.request.payment_source). */
    public const EVERPRO = 'everpro';

    public const LEAD = 'lead';

    public const PERSON = 'cs';

    public const SOURCES = [self::EVERPRO => 'data order Everpro', self::LEAD => 'data lead', self::PERSON => 'dipilih CS'];

    /**
     * Tracking-number shapes that belong to one courier brand (CourierChoice::brand). Only shapes that are
     * unmistakable; any other number is never questioned.
     */
    private const AWB_BRANDS = [
        '/^SPXID\d+/' => 'Shopee Express',
        '/^J[PX]\d{10,12}$/' => 'J&T',
        '/^NLID[A-Z0-9]+$/' => 'Ninja',
        '/^IDE\d{9,}$/' => 'ID Express',
    ];

    /** What a provider order says, kept as plain data (a form's hidden state, a parcel's request). */
    public static function fromRemote(?RemoteOrder $remote): ?array
    {
        return $remote === null ? null : [
            'order' => $remote->orderNo, 'awb' => $remote->awb, 'cod' => $remote->cod,
            'total' => $remote->cod && $remote->totalCod > 0 ? $remote->totalCod : null,
            'courier' => filled($remote->courier) ? $remote->courier : null,
        ];
    }

    /** The lead's way of paying: true COD, false transfer (or QRIS, e-wallet), null when nobody knows. */
    public static function leadCod(Lead $lead): ?bool
    {
        return match ((string) $lead->payment_type) {
            'cod' => true,
            'transfer', 'other' => false,
            default => null,
        };
    }

    /** What the lead's order comes to: the recorded deal value, else items + shipping charged. Null when unknown. */
    public static function leadTotal(Lead $lead): ?int
    {
        if ((int) $lead->deal_value > 0) {
            return (int) $lead->deal_value;
        }

        $items = collect((array) $lead->order_items)->sum(fn ($i) => (int) ($i['price'] ?? 0) * max(1, (int) ($i['quantity'] ?? 1)));

        return $items > 0 ? $items + (int) $lead->shipping_cost : null;
    }

    /**
     * What the form starts with: the provider's order when found, else the lead.
     *
     * @return array{cod: ?bool, total: ?int, courier: ?string, source: ?string}
     */
    public static function suggest(Lead $lead, ?array $everpro): array
    {
        if ($everpro !== null) {
            return ['cod' => (bool) $everpro['cod'], 'total' => $everpro['total'] ?? null, 'courier' => $everpro['courier'] ?? (filled($lead->courier) ? (string) $lead->courier : null), 'source' => self::EVERPRO];
        }

        $cod = self::leadCod($lead);

        return ['cod' => $cod, 'total' => $cod ? self::leadTotal($lead) : null, 'courier' => filled($lead->courier) ? (string) $lead->courier : null, 'source' => $cod === null ? null : self::LEAD];
    }

    /** Where what is saved came from: the provider's order or the lead when it matches them, else the person. */
    public static function source(Lead $lead, ?array $everpro, bool $cod, ?int $total): string
    {
        $same = fn (?bool $c, ?int $t) => $c === $cod && (! $cod || $t === null || $t === $total);

        return match (true) {
            $everpro !== null && $same((bool) $everpro['cod'], $everpro['total'] ?? null) => self::EVERPRO,
            $everpro === null && $same(self::leadCod($lead), self::leadTotal($lead)) => self::LEAD,
            default => self::PERSON,
        };
    }

    /** The courier brand a tracking number's shape gives away, if any. */
    public static function awbBrand(string $awb): ?string
    {
        foreach (self::AWB_BRANDS as $pattern => $brand) {
            if (preg_match($pattern, Shipments::normalizeAwb($awb))) {
                return $brand;
            }
        }

        return null;
    }

    /**
     * What the person should look at before saving: the provider's order and the lead disagreeing with what is about
     * to be saved, or a tracking number that does not look like the courier's.
     *
     * @return list<string>
     */
    public static function warnings(Lead $lead, ?array $everpro, ?bool $cod, ?int $total, ?string $courier, string $awb): array
    {
        $out = [];
        $way = fn (?bool $c) => $c ? 'COD' : 'Transfer';
        $leadCod = self::leadCod($lead);
        $leadTotal = self::leadTotal($lead);

        if ($everpro !== null) {
            if ($leadCod !== null && $leadCod !== (bool) $everpro['cod']) {
                $out[] = 'Cara bayar di Everpro '.$way((bool) $everpro['cod']).', di lead '.$way($leadCod).'. Data lead tidak diubah.';
            } elseif ($everpro['cod'] && $leadCod && ($everpro['total'] ?? null) !== null && $leadTotal !== null && $everpro['total'] !== $leadTotal) {
                $out[] = 'Total COD di Everpro '.self::rp($everpro['total']).', total pesanan di lead '.self::rp($leadTotal).' (selisih '.self::rp(abs($everpro['total'] - $leadTotal)).', mis. biaya COD). Data lead tidak diubah.';
            }

            if ($cod !== null && $cod !== (bool) $everpro['cod']) {
                $out[] = 'Anda memilih '.$way($cod).', padahal order Everpro '.$everpro['order'].' tercatat '.$way((bool) $everpro['cod']).'.';
            } elseif ($cod && ($everpro['total'] ?? null) !== null && $total !== null && $total !== $everpro['total']) {
                $out[] = 'Total COD isian '.self::rp($total).' berbeda dari order Everpro ('.self::rp($everpro['total']).').';
            }

            if (filled($courier) && filled($everpro['courier'] ?? null) && ($a = CourierChoice::brand($courier)) !== null
                && ($b = CourierChoice::brand($everpro['courier'])) !== null && $a !== $b) {
                $out[] = 'Kurir isian '.$courier.', di order Everpro '.$everpro['courier'].'.';
            }
        } elseif ($cod !== null && $leadCod !== null && $cod !== $leadCod) {
            $out[] = 'Anda memilih '.$way($cod).', padahal cara bayar di lead '.$way($leadCod).'. Data lead tidak diubah.';
        } elseif ($cod && $leadCod && $total !== null && $leadTotal !== null && $total !== $leadTotal) {
            $out[] = 'Total COD isian '.self::rp($total).' berbeda dari total pesanan di lead ('.self::rp($leadTotal).').';
        }

        if (filled($courier) && ($expected = self::awbBrand($awb)) !== null && CourierChoice::brand($courier) !== $expected) {
            $out[] = 'Resi '.Shipments::normalizeAwb($awb).' biasanya milik '.$expected.', tetapi kurirnya '.$courier.'. Periksa kurirnya.';
        }

        return $out;
    }

    /** "COD Rp310.000" or "Transfer". */
    public static function label(bool $cod, ?int $total): string
    {
        return $cod ? 'COD '.self::rp((int) $total) : 'Transfer';
    }

    public static function rp(int $value): string
    {
        return 'Rp'.number_format($value, 0, ',', '.');
    }
}
