<?php

namespace App\Ai;

use App\Models\Lead;
use App\Models\LeadActivity;
use App\Push\Alerts;
use App\Support\PhoneNumber;
use Throwable;

/**
 * A second lead from another number with the same form name and shipping address as a recent lead (Prompt AB,
 * lead #1252): it is marked "Kemungkinan ganda" (activity possible_duplicate) and the AI does not handle its
 * order until CS looks ("Serahkan kembali ke AI", the same release as App\Ai\CsHold). Leads are never merged.
 * Must run inside the tenant.
 */
final class DuplicateOrder
{
    public const FLAGGED = 'possible_duplicate';

    public const LABEL = 'Kemungkinan ganda';

    /** How far back another lead counts. */
    public const DAYS = 14;

    /** Address words that say nothing on their own. */
    private const FILLERS = ['jl', 'jln', 'jalan', 'no', 'nomor', 'rt', 'rw', 'kel', 'kelurahan', 'desa', 'ds', 'kec', 'kecamatan', 'kota', 'kab', 'kabupaten',
        'prov', 'provinsi', 'gg', 'gang', 'dusun', 'dsn', 'kode', 'pos', 'blok', 'perum', 'rumah', 'dekat', 'depan', 'samping'];

    /** The older lead this one repeats, or null. */
    public static function of(Lead $lead): ?Lead
    {
        $name = self::name((string) $lead->name);
        $address = self::addressWords((string) $lead->shipping_address);

        if ($lead->getKey() === null || mb_strlen($name) < 3 || in_array($name, ['tanpa nama', 'pembeli', 'customer'], true) || count($address) < 3) {
            return null;
        }

        $phone = PhoneNumber::normalize($lead->phone);

        return Lead::query()->where('id', '<', $lead->getKey())->whereNotNull('shipping_address')
            ->where('created_at', '>=', ($lead->created_at ?? now())->copy()->subDays(self::DAYS))
            ->whereRaw('lower(trim(name)) = ?', [mb_strtolower(trim((string) $lead->name))])
            ->orderByDesc('id')->limit(50)->get()
            ->first(fn (Lead $other) => PhoneNumber::normalize($other->phone) !== $phone && self::name((string) $other->name) === $name
                && self::sameAddress($address, self::addressWords((string) $other->shipping_address)));
    }

    /** Marks the lead once (and tells CS) when it repeats another lead; the mark, or null. */
    public static function flag(Lead $lead): ?LeadActivity
    {
        if (($mark = self::mark($lead)) !== null) {
            return $mark;
        }

        $other = self::of($lead);

        if ($other === null) {
            return null;
        }

        $mark = $lead->activities()->create(['type' => self::FLAGGED, 'meta' => ['lead_id' => $other->getKey()],
            'body' => self::LABEL.' dengan lead #'.$other->getKey().' ('.$other->name.', nomor '.$other->phone.'): nama dan alamat formulir sama dari nomor lain. '
                .'AI tidak memproses pesanan ini tanpa CS; lead tidak digabung. Tekan "Serahkan kembali ke AI" bila memang pesanan terpisah.']);

        try {
            app(Alerts::class)->possibleDuplicate($lead, $other);
        } catch (Throwable $e) {
            report($e);
        }

        return $mark;
    }

    /** The lead's mark while CS has not released it. */
    public static function blocking(Lead $lead): ?LeadActivity
    {
        $mark = self::mark($lead);

        if ($mark === null) {
            return null;
        }

        return LeadActivity::query()->where('lead_id', $lead->getKey())->where('type', CsHold::RELEASED)->where('id', '>', $mark->getKey())->exists() ? null : $mark;
    }

    /** @return array<int, string> lead id => mark, for the Inbox list */
    public static function marks(iterable $leadIds): array
    {
        $ids = collect($leadIds)->filter()->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $flags = LeadActivity::query()->whereIn('lead_id', $ids)->where('type', self::FLAGGED)->selectRaw('lead_id, max(id) as id')->groupBy('lead_id')->pluck('id', 'lead_id');
        $released = LeadActivity::query()->whereIn('lead_id', $flags->keys())->where('type', CsHold::RELEASED)->selectRaw('lead_id, max(id) as id')->groupBy('lead_id')->pluck('id', 'lead_id');

        return $flags->filter(fn ($id, $leadId) => (int) ($released[$leadId] ?? 0) < (int) $id)->map(fn () => self::LABEL)->all();
    }

    private static function mark(Lead $lead): ?LeadActivity
    {
        return LeadActivity::query()->where('lead_id', $lead->getKey())->where('type', self::FLAGGED)->latest('id')->first();
    }

    /** Two addresses with the same words (any order, without fillers), or one holding every word of the other. */
    private static function sameAddress(array $a, array $b): bool
    {
        if (count($b) < 3) {
            return false;
        }

        $small = count($a) <= count($b) ? $a : $b;
        $large = count($a) <= count($b) ? $b : $a;

        return array_diff($small, $large) === [] && count($small) >= max(3, (int) ceil(count($large) * 0.7));
    }

    /** @return list<string> */
    private static function addressWords(string $address): array
    {
        $words = preg_split('/\s+/u', trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($address))), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_diff(array_unique($words), self::FILLERS));
    }

    private static function name(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\p{L}\s]+/u', ' ', mb_strtolower($name))));
    }
}
