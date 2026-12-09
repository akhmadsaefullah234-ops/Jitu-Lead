<?php

namespace App\Store\Customers;

use App\Enums\WaChannelType;
use App\Models\Lead;
use App\Models\Store;
use App\Models\StoreCustomer;
use App\Models\StoreLoginCode;
use App\Models\WaChannel;
use App\Store\OrderGuard;
use App\WhatsApp\Providers;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Store sign-in with a WhatsApp number and a one-time code (Prompt AX). Signing up and signing in are the same step:
 * the first proven code makes the account. Nothing tells whether a number already has an account.
 *
 * - The code: 6 digits, 5 minutes, 5 tries, kept only as an HMAC; a new code ends the earlier ones of that number.
 * - Sending limits per number, per visitor (IP) and per store in 24 hours, plus a short wait between two codes to one
 *   number (config store.customers). The route has its own per-minute limit and the page the robot trap of SpamGuard.
 * - The code goes out straight from the agency's connected WhatsApp gateway number: it is not a chat message, so it
 *   never reaches the Inbox, the AI or a follow-up, makes no lead, and is not logged. A number echoed back by the
 *   gateway is dropped too (App\Actions\HandleInboundWhatsApp, self::isCodeMessage). Without a connected gateway number
 *   signing in is not offered, and buying without an account works as always.
 *
 * Runs inside the store's tenant.
 */
final class CustomerLogin
{
    public const UNAVAILABLE = 'Masuk dengan WhatsApp sedang tidak tersedia di toko ini. Anda tetap bisa belanja tanpa daftar.';

    public const WRONG = 'Kode salah atau sudah tidak berlaku.';

    private const PREFIX = 'Kode masuk akun ';

    public function __construct(private Providers $providers) {}

    /** Whether a code can be sent at all: the agency has a connected WhatsApp gateway number. */
    public function available(): bool
    {
        return $this->gateways() !== [];
    }

    /**
     * Sends a code to the number. The answer for a number with an account and one without is the same.
     *
     * @return array{ok: true, token: string}|array{ok: false, error: string}
     */
    public function request(Store $store, string $phone, string $ip): array
    {
        $gateways = $this->gateways();

        if ($gateways === []) {
            return ['ok' => false, 'error' => self::UNAVAILABLE];
        }

        $limits = (array) config('store.customers');
        $phoneHash = OrderGuard::hash($phone);
        $ipHash = OrderGuard::hash($ip);
        $since = now()->subDay();
        StoreLoginCode::query()->where('created_at', '<', now()->subDays(2))->delete();
        $recent = StoreLoginCode::query()->where('created_at', '>=', $since)->where('sent', true);

        $last = (clone $recent)->where('phone_hash', $phoneHash)->latest('id')->value('created_at');

        if ($last !== null && now()->diffInSeconds($last, true) < (int) ($limits['resend_seconds'] ?? 60)) {
            return ['ok' => false, 'error' => 'Tunggu sebentar sebelum meminta kode baru.'];
        }

        if ((clone $recent)->where('phone_hash', $phoneHash)->count() >= (int) ($limits['codes_per_phone_per_day'] ?? 5)) {
            return ['ok' => false, 'error' => 'Kode untuk nomor ini sudah diminta beberapa kali hari ini. Coba lagi besok, atau belanja tanpa daftar.'];
        }

        if ((clone $recent)->where('ip_hash', $ipHash)->count() >= (int) ($limits['codes_per_ip_per_day'] ?? 10)) {
            return ['ok' => false, 'error' => 'Terlalu banyak permintaan kode dari perangkat ini hari ini. Coba lagi besok, atau belanja tanpa daftar.'];
        }

        if ((clone $recent)->count() >= (int) ($limits['codes_per_store_per_day'] ?? 300)) {
            return ['ok' => false, 'error' => 'Masuk dengan WhatsApp sedang ramai. Coba lagi nanti, atau belanja tanpa daftar.'];
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $token = Str::random(40);
        $row = StoreLoginCode::query()->create([
            'token' => $token, 'phone' => $phone, 'phone_hash' => $phoneHash, 'ip_hash' => $ipHash, 'code_hash' => self::hash($token, $code),
            'expires_at' => now()->addMinutes((int) ($limits['code_minutes'] ?? 5)),
        ]);

        if (! $this->send($gateways, $phone, $this->message($store, $code))) {
            $row->delete();

            return ['ok' => false, 'error' => 'Kode belum bisa dikirim ke WhatsApp nomor ini. Periksa nomornya lalu coba lagi, atau belanja tanpa daftar.'];
        }

        // Only the newest code of a number works.
        StoreLoginCode::query()->where('phone_hash', $phoneHash)->whereKeyNot($row->getKey())->whereNull('used_at')->update(['expires_at' => now()]);
        $row->forceFill(['sent' => true])->save();

        return ['ok' => true, 'token' => $token];
    }

    /** The waiting request named in the code page's address, or null when it is unknown, used, or out of tries. */
    public function pending(string $token): ?StoreLoginCode
    {
        $row = StoreLoginCode::query()->where('token', $token)->where('sent', true)->first();

        return $row !== null && $row->used_at === null && $row->expires_at->isFuture() && $row->attempts < (int) config('store.customers.code_attempts', 5) ? $row : null;
    }

    /**
     * Checks a typed code. The right code signs the number in, making its account on first use.
     *
     * @return array{ok: true, customer: StoreCustomer, created: bool}|array{ok: false, error: string, ended: bool}
     */
    public function verify(string $token, string $code): array
    {
        $row = $this->pending($token);

        if ($row === null) {
            return ['ok' => false, 'error' => 'Kode sudah tidak berlaku. Minta kode baru.', 'ended' => true];
        }

        // One try is counted before the comparison, atomically, so parallel guesses cannot go past the limit.
        $max = (int) config('store.customers.code_attempts', 5);
        $counted = StoreLoginCode::query()->whereKey($row->getKey())->whereNull('used_at')->where('attempts', '<', $max)->increment('attempts');

        if ($counted === 0) {
            return ['ok' => false, 'error' => 'Kode sudah tidak berlaku. Minta kode baru.', 'ended' => true];
        }

        $code = preg_replace('/\D+/', '', $code);

        if (strlen((string) $code) !== 6 || ! hash_equals((string) $row->code_hash, self::hash($token, (string) $code))) {
            $left = $max - ($row->attempts + 1);

            return $left > 0
                ? ['ok' => false, 'error' => self::WRONG.' Sisa '.$left.' percobaan.', 'ended' => false]
                : ['ok' => false, 'error' => 'Kode salah 5 kali. Minta kode baru.', 'ended' => true];
        }

        if (StoreLoginCode::query()->whereKey($row->getKey())->whereNull('used_at')->update(['used_at' => now()]) === 0) {
            return ['ok' => false, 'error' => 'Kode sudah tidak berlaku. Minta kode baru.', 'ended' => true];
        }

        $phone = (string) $row->phone;
        $customer = StoreCustomer::query()->where('phone', $phone)->first();
        $created = $customer === null;
        $customer ??= new StoreCustomer(['phone' => $phone]);
        // The buyer's lead, when there is one (the same lookup as App\Actions\RegisterLead). A lead is made only by an order.
        $lead = $customer->lead_id === null ? Lead::query()->where('phone', $phone)->latest('id')->first() : null;
        $customer->forceFill(array_filter([
            'verified_at' => now(), 'last_login_at' => now(),
            'lead_id' => $lead?->getKey(),
            'name' => $created && $lead !== null ? mb_substr((string) $lead->name, 0, 120) : null,
        ], fn ($v) => $v !== null && $v !== ''))->save();

        return ['ok' => true, 'customer' => $customer, 'created' => $created];
    }

    /** A message the gateway reports back as the account's own: a sign-in code, which is never stored. */
    public static function isCodeMessage(?string $text): bool
    {
        return $text !== null && str_starts_with(ltrim($text), self::PREFIX) && preg_match('/\b\d{6}\b/', $text) === 1;
    }

    private function message(Store $store, string $code): string
    {
        return self::PREFIX.$store->settings()->brand().': '.$code."\n"
            .'Berlaku '.(int) config('store.customers.code_minutes', 5).' menit. Jangan berikan kode ini kepada siapa pun, termasuk penjual. '
            .'Abaikan pesan ini bila Anda tidak sedang masuk ke toko kami.';
    }

    private static function hash(string $token, string $code): string
    {
        return hash_hmac('sha256', 'store-login:'.$token.':'.$code, (string) config('app.key'));
    }

    /** @return list<WaChannel> connected gateway numbers, in the agency's order */
    private function gateways(): array
    {
        return WaChannel::query()->connected()->ofType(WaChannelType::Gateway)->orderBy('position')->orderBy('id')->get()->all();
    }

    /** @param  list<WaChannel>  $gateways */
    private function send(array $gateways, string $phone, string $text): bool
    {
        foreach ($gateways as $channel) {
            try {
                if ($this->providers->for($channel)->sendText($phone, $text)->ok) {
                    return true;
                }
            } catch (Throwable $e) {
                // Never the message itself in a log: it holds the code.
                report(new RuntimeException('Kode masuk toko gagal dikirim lewat nomor #'.$channel->getKey().' ('.$e::class.')'));
            }
        }

        return false;
    }
}
