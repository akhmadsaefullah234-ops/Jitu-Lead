<?php

namespace App\Store\Affiliates;

use App\Models\Affiliate;
use App\Models\AffiliateProgram;
use App\Models\StoreCustomer;
use App\Store\OrderGuard;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Joining the affiliate programme (Prompt AY) with a store account (Prompt AX: the number is proven by a WhatsApp
 * code). Free, nothing to buy. One affiliate per number per agency. Active at once when the number is verified and
 * nothing looks like abuse, unless the owner turned on "setujui manual"; then it waits.
 */
final class Signup
{
    public const PROVIDERS = ['BCA', 'BRI', 'BNI', 'Mandiri', 'BSI', 'CIMB Niaga', 'Permata', 'Bank Jago', 'SeaBank', 'DANA', 'OVO', 'GoPay', 'ShopeePay', 'LinkAja', 'Lainnya'];

    /** @return array{ok: bool, errors?: array<string, string>, affiliate?: Affiliate} */
    public static function join(AffiliateProgram $program, StoreCustomer $customer, array $input, string $ip, string $device): array
    {
        $errors = [];
        $nickname = trim(preg_replace('/\s+/', ' ', (string) ($input['nickname'] ?? '')));
        $channel = (string) ($input['channel'] ?? '');
        $provider = trim((string) ($input['provider'] ?? ''));
        $number = preg_replace('/[\s.-]/', '', (string) ($input['number'] ?? ''));
        $holder = trim(preg_replace('/\s+/', ' ', (string) ($input['holder'] ?? '')));

        if (mb_strlen($nickname) < 3 || mb_strlen($nickname) > 24 || preg_match('/^[\pL\pN ._-]+$/u', $nickname) !== 1) {
            $errors['nickname'] = 'Nama panggilan 3 sampai 24 huruf atau angka.';
        } elseif (Affiliate::query()->whereRaw('lower(nickname) = ?', [mb_strtolower($nickname)])->exists()) {
            $errors['nickname'] = 'Nama panggilan ini sudah dipakai. Pilih yang lain.';
        }

        if ($channel !== '' && ! array_key_exists($channel, Affiliate::CHANNELS)) {
            $errors['channel'] = 'Pilih kanal dari daftar.';
        }

        if (! in_array($provider, self::PROVIDERS, true)) {
            $errors['provider'] = 'Pilih bank atau e-wallet.';
        }

        if (preg_match('/^\d{6,20}$/', (string) $number) !== 1) {
            $errors['number'] = 'Nomor rekening atau e-wallet 6 sampai 20 angka.';
        }

        if (mb_strlen($holder) < 3 || mb_strlen($holder) > 80) {
            $errors['holder'] = 'Isi nama pemilik rekening sesuai buku tabungan atau aplikasi.';
        }

        if (($input['terms'] ?? null) !== '1') {
            $errors['terms'] = 'Centang persetujuan syarat program.';
        }

        if (Affiliate::query()->where('phone_hash', $customer->phone_hash)->exists()) {
            $errors['form'] = 'Nomor ini sudah terdaftar sebagai afiliasi.';
        }

        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors];
        }

        // Sign-ups per visitor per day, besides the route's rate limit.
        $key = 'affiliate-join.'.$program->tenant_id.'.'.OrderGuard::hash($ip).'.'.now()->format('Ymd');

        Cache::add($key, 0, now()->endOfDay());

        if (Cache::increment($key) > max(1, (int) config('store.affiliates.joins_per_ip_per_day', 5))) {
            return ['ok' => false, 'errors' => ['form' => 'Terlalu banyak pendaftaran dari jaringan ini hari ini. Coba lagi besok.']];
        }

        $suspicious = self::suspicious($customer, $number);
        $active = ! $program->manual_approval && $customer->verified_at !== null && $suspicious === null;

        $affiliate = Affiliate::query()->create([
            'store_customer_id' => $customer->getKey(), 'phone_hash' => $customer->phone_hash, 'code' => self::code($nickname),
            'nickname' => $nickname, 'channel' => $channel ?: null, 'payout_provider' => $provider, 'payout_number' => $number, 'payout_holder' => $holder,
            'status' => $active ? Affiliate::ACTIVE : Affiliate::PENDING, 'status_note' => $suspicious, 'terms_accepted_at' => now(),
            'approved_at' => $active ? now() : null, 'device_hashes' => [$device],
        ]);

        return ['ok' => true, 'affiliate' => $affiliate];
    }

    /** Why a sign-up waits for the owner even without "setujui manual": the same payout account as another affiliate. */
    private static function suspicious(StoreCustomer $customer, string $number): ?string
    {
        foreach (Affiliate::query()->get(['id', 'payout_number']) as $other) {
            if ($other->payout_number === $number) {
                return 'Rekening sama dengan afiliasi #'.$other->getKey();
            }
        }

        return null;
    }

    /** A short code from the nickname plus random letters: SARI7KQ. Unique per agency. */
    public static function code(string $nickname): string
    {
        $base = Str::upper(substr(preg_replace('/[^A-Za-z0-9]/', '', Str::ascii($nickname)), 0, 6)) ?: 'QP';

        do {
            $code = $base.Str::upper(Str::random(3));
            $code = preg_replace('/[^A-Z0-9]/', '7', $code);
        } while (Affiliate::query()->where('code', $code)->exists());

        return $code;
    }

    /** Remembers a device the affiliate uses (for the self-referral check); the last 10. */
    public static function rememberDevice(Affiliate $affiliate, string $device): void
    {
        $list = (array) $affiliate->device_hashes;

        if (! in_array($device, $list, true)) {
            $affiliate->forceFill(['device_hashes' => array_slice([...$list, $device], -10)])->save();
        }
    }
}
