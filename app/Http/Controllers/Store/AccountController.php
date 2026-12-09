<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\LeadForms\SpamGuard;
use App\Models\Store;
use App\Models\StoreCustomer;
use App\Models\StoreCustomerAddress;
use App\Models\StoreLoginCode;
use App\Store\CheckoutForm;
use App\Store\Customers\CustomerAddresses;
use App\Store\Customers\CustomerLogin;
use App\Store\Customers\CustomerOrders;
use App\Store\Customers\CustomerSession;
use App\Store\PageCache;
use App\Store\StoreHosts;
use App\Store\StoreSettings;
use App\Support\PhoneNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * Optional customer accounts of the online store (Prompt AX): sign in with a WhatsApp number and a one-time code,
 * "Akun saya" (name, email, promo consent), saved addresses, "Pesanan saya", sign out, delete the account.
 *
 * Every answer here is no-store and noindex. A form sent from another site (or another store on the same base
 * domain) is refused: the cookie is SameSite=Lax and the Origin / Sec-Fetch-Site of each POST must be this host.
 * Plain HTML forms, no JavaScript needed except for the region dropdowns of the address form.
 */
class AccountController extends Controller
{
    private const NOTICES = [
        'masuk' => 'Anda sudah masuk.',
        'baru' => 'Akun Anda sudah dibuat. Lengkapi nama Anda, lalu simpan alamat agar checkout terisi otomatis.',
        'data' => 'Data Anda disimpan.',
        'alamat' => 'Alamat disimpan.',
        'utama' => 'Alamat utama diganti.',
        'alamat-dihapus' => 'Alamat dihapus.',
    ];

    public function __construct(private CustomerLogin $login) {}

    public function login(Request $request): BaseResponse
    {
        if (CustomerSession::customer($request) !== null) {
            return $this->go($this->next($request) ?? '/akun');
        }

        return $this->page('store.account.login', [
            'title' => 'Masuk atau daftar',
            'available' => $this->login->available(),
            'spam' => SpamGuard::fields(),
            'phone' => '',
            'error' => null,
            'notice' => match ($request->query('dari')) {
                'keluar' => 'Anda sudah keluar.', 'hapus' => 'Akun Anda sudah dihapus. Catatan pesanan yang sudah dibuat tetap ada di penjual.', default => null,
            },
            'next' => $this->nextKey($request),
        ]);
    }

    /** POST /masuk: sends the code. A number with an account and one without get the same answer. */
    public function sendCode(Request $request): BaseResponse
    {
        abort_unless($this->sameOrigin($request), 403);
        $store = $this->store($request);
        $typed = is_scalar($request->input('whatsapp')) ? mb_substr((string) $request->input('whatsapp'), 0, 30) : '';
        $again = fn (string $error, int $status = 422) => $this->page('store.account.login', [
            'title' => 'Masuk atau daftar', 'available' => $this->login->available(), 'spam' => SpamGuard::fields(), 'phone' => $typed,
            'error' => $error, 'notice' => null, 'next' => $this->nextKey($request),
        ], $status);

        $digits = PhoneNumber::whatsapp($typed);

        if ($digits === null) {
            return $again('Nomor WhatsApp tidak valid. Contoh: 0812xxxxxxxx.');
        }

        $phone = (string) PhoneNumber::normalize($digits);
        $spam = SpamGuard::check($request, $phone);
        $seconds = SpamGuard::secondsSinceLoad($request);

        // A filled robot trap is enough here (a form keeps a suspect lead; a sign-in has nothing to keep).
        if ($spam['verdict'] !== SpamGuard::OK || $seconds === null || $seconds < SpamGuard::MIN_SECONDS) {
            SpamGuard::reject($request, $store->tenant_id, null, 'store-login', $spam['reasons'] ?: ['Waktu halaman masuk tidak valid']);

            return $again('Kode belum bisa dikirim. Muat ulang halaman lalu coba lagi.');
        }

        $result = $this->login->request($store, $phone, (string) $request->ip());

        if (! $result['ok']) {
            return $again($result['error'], 429);
        }

        return $this->go('/masuk/kode/'.$result['token'].$this->nextQuery($request));
    }

    public function codeForm(Request $request, string $token): BaseResponse
    {
        $pending = $this->login->pending($token);

        return $this->page('store.account.code', [
            'title' => 'Masukkan kode', 'token' => $token, 'ended' => $pending === null, 'error' => null,
            'masked' => $pending ? self::mask((string) $pending->phone) : null, 'next' => $this->nextKey($request),
            'minutes' => (int) config('store.customers.code_minutes', 5),
        ]);
    }

    /** POST /masuk/kode/{token}: the right code signs this browser in (and makes the account the first time). */
    public function verify(Request $request, string $token): BaseResponse
    {
        abort_unless($this->sameOrigin($request), 403);
        $result = $this->login->verify($token, is_scalar($request->input('kode')) ? (string) $request->input('kode') : '');

        if (! $result['ok']) {
            $pending = $result['ended'] ? null : $this->login->pending($token);

            return $this->page('store.account.code', [
                'title' => 'Masukkan kode', 'token' => $token, 'ended' => $pending === null, 'error' => $result['error'],
                'masked' => $pending ? self::mask((string) $pending->phone) : null, 'next' => $this->nextKey($request),
                'minutes' => (int) config('store.customers.code_minutes', 5),
            ], 422);
        }

        $customer = $result['customer'];
        $cookie = CustomerSession::start($request, $customer);
        $to = $this->next($request) ?? ($result['created'] ? '/akun?ok=baru' : '/akun?ok=masuk');

        return $this->go($to)->withCookie($cookie);
    }

    public function logout(Request $request): BaseResponse
    {
        abort_unless($this->sameOrigin($request), 403);

        return $this->go('/masuk?dari=keluar')->withCookie(CustomerSession::end($request));
    }

    public function account(Request $request): BaseResponse
    {
        return $this->signedIn($request, fn (StoreCustomer $me) => $this->page('store.account.home', [
            'title' => 'Akun saya', 'me' => $me, 'errors' => [], 'notice' => self::NOTICES[$request->query('ok')] ?? null,
            'primary' => $me->primaryAddress, 'orderCount' => $me->orders()->count(),
        ]));
    }

    public function update(Request $request): BaseResponse
    {
        abort_unless($this->sameOrigin($request), 403);

        return $this->signedIn($request, function (StoreCustomer $me) use ($request) {
            $validator = Validator::make($request->only(['nama', 'email', 'promo']), [
                'nama' => ['required', 'string', 'max:120'],
                'email' => ['nullable', 'email:rfc', 'max:190'],
                'promo' => ['nullable', 'in:1'],
            ], [], ['nama' => 'nama', 'email' => 'email']);

            if ($validator->fails()) {
                return $this->page('store.account.home', [
                    'title' => 'Akun saya', 'me' => $me, 'errors' => $validator->errors()->toArray(), 'notice' => null,
                    'primary' => $me->primaryAddress, 'orderCount' => $me->orders()->count(),
                ], 422);
            }

            $data = $validator->validated();
            $me->forceFill(['name' => trim((string) $data['nama']), 'email' => filled($data['email'] ?? null) ? mb_strtolower(trim((string) $data['email'])) : null]);
            $me->setPromo(($data['promo'] ?? null) === '1');
            $me->save();

            return $this->go('/akun?ok=data');
        });
    }

    public function addresses(Request $request): BaseResponse
    {
        return $this->signedIn($request, fn (StoreCustomer $me) => $this->page('store.account.addresses', [
            'title' => 'Alamat saya', 'me' => $me, 'addresses' => $me->addresses()->get(), 'notice' => self::NOTICES[$request->query('ok')] ?? null,
            'max' => CustomerAddresses::MAX,
        ]));
    }

    public function addressForm(Request $request, ?int $address = null): BaseResponse
    {
        return $this->signedIn($request, function (StoreCustomer $me) use ($address, $request) {
            $row = $address === null ? null : ($this->ownAddress($me, $address) ?? abort(404));

            if ($row === null && $me->addresses()->count() >= CustomerAddresses::MAX) {
                return $this->go('/akun/alamat');
            }

            return $this->addressPage($me, $row, $row ? CustomerAddresses::forCheckout($row) : ['nama' => (string) $me->name, 'alamat' => [], 'label' => null], [], $request->query('simpan') === '1');
        });
    }

    public function storeAddress(Request $request): BaseResponse
    {
        abort_unless($this->sameOrigin($request), 403);

        return $this->signedIn($request, fn (StoreCustomer $me) => $this->saveAddress($request, $me, null));
    }

    public function updateAddress(Request $request, int $address): BaseResponse
    {
        abort_unless($this->sameOrigin($request), 403);

        return $this->signedIn($request, fn (StoreCustomer $me) => $this->saveAddress($request, $me, $this->ownAddress($me, $address) ?? abort(404)));
    }

    public function primary(Request $request, int $address): BaseResponse
    {
        abort_unless($this->sameOrigin($request), 403);

        return $this->signedIn($request, function (StoreCustomer $me) use ($address) {
            CustomerAddresses::makePrimary($me, $this->ownAddress($me, $address) ?? abort(404));

            return $this->go('/akun/alamat?ok=utama');
        });
    }

    public function deleteAddress(Request $request, int $address): BaseResponse
    {
        abort_unless($this->sameOrigin($request), 403);

        return $this->signedIn($request, function (StoreCustomer $me) use ($address) {
            CustomerAddresses::delete($me, $this->ownAddress($me, $address) ?? abort(404));

            return $this->go('/akun/alamat?ok=alamat-dihapus');
        });
    }

    public function orders(Request $request): BaseResponse
    {
        return $this->signedIn($request, fn (StoreCustomer $me) => $this->page('store.account.orders', [
            'title' => 'Pesanan saya', 'me' => $me, 'orders' => CustomerOrders::of($me),
        ]));
    }

    public function deleteForm(Request $request): BaseResponse
    {
        return $this->signedIn($request, fn (StoreCustomer $me) => $this->page('store.account.delete', ['title' => 'Hapus akun', 'me' => $me, 'error' => null]));
    }

    /** POST /akun/hapus: the account, its addresses, sessions and codes go; store orders and the CRM stay. */
    public function destroy(Request $request): BaseResponse
    {
        abort_unless($this->sameOrigin($request), 403);

        return $this->signedIn($request, function (StoreCustomer $me) use ($request) {
            if ($request->input('setuju') !== '1') {
                return $this->page('store.account.delete', ['title' => 'Hapus akun', 'me' => $me, 'error' => 'Centang dulu bahwa Anda mengerti akun akan dihapus.'], 422);
            }

            DB::transaction(function () use ($me) {
                StoreLoginCode::query()->where('phone_hash', $me->phone_hash)->delete();
                $me->sessions()->delete();
                StoreCustomerAddress::query()->where('store_customer_id', $me->getKey())->delete();
                $me->delete();
            });

            return $this->go('/masuk?dari=hapus')->withCookie(CustomerSession::end($request));
        });
    }

    private function saveAddress(Request $request, StoreCustomer $me, ?StoreCustomerAddress $row): BaseResponse
    {
        if ($row === null && $me->addresses()->count() >= CustomerAddresses::MAX) {
            return $this->go('/akun/alamat');
        }

        $input = ['nama' => $request->input('nama'), 'alamat' => (array) $request->input('alamat', []), 'label' => $request->input('label')];
        $read = CustomerAddresses::read($input);

        if (! $read['ok']) {
            return $this->addressPage($me, $row, ['nama' => is_scalar($input['nama']) ? (string) $input['nama'] : '', 'alamat' => array_filter($input['alamat'], 'is_scalar'), 'label' => is_scalar($input['label']) ? (string) $input['label'] : null], $read['errors'], false, 422);
        }

        CustomerAddresses::save($me, $read, $row, $request->input('utama') === '1');

        return $this->go('/akun/alamat?ok=alamat');
    }

    private function addressPage(StoreCustomer $me, ?StoreCustomerAddress $row, array $values, array $errors, bool $fromOrder, int $status = 200): BaseResponse
    {
        return $this->page('store.account.address', [
            'title' => $row ? 'Ubah alamat' : 'Tambah alamat', 'me' => $me, 'row' => $row, 'values' => $values, 'errors' => $errors,
            'fromOrder' => $fromOrder, 'address' => CheckoutForm::address(), 'regions' => CheckoutForm::regionsReady(),
            'canPrimary' => $row === null ? $me->addresses()->exists() : ! $row->is_primary,
        ], $status);
    }

    private function ownAddress(StoreCustomer $me, int $id): ?StoreCustomerAddress
    {
        return StoreCustomerAddress::query()->where('store_customer_id', $me->getKey())->whereKey($id)->first();
    }

    /** @param  callable(StoreCustomer): BaseResponse  $then */
    private function signedIn(Request $request, callable $then): BaseResponse
    {
        $me = CustomerSession::customer($request);

        if ($me === null) {
            return $request->isMethod('GET') ? $this->go('/masuk') : PageCache::privateHeaders(response('Sesi Anda sudah berakhir. Masuk lagi.', 401));
        }

        return $then($me);
    }

    private function page(string $view, array $data, int $status = 200): Response
    {
        return PageCache::privateHeaders(response(view($view, $data + ['tracking' => null, 'pages' => StoreSettings::PAGES, 'noindex' => true]), $status));
    }

    private function go(string $to): RedirectResponse
    {
        $response = redirect($to, 303);
        PageCache::privateHeaders($response);

        return $response;
    }

    /** Only same-origin forms (or none, e.g. typed): not other sites, and not another store on the same base domain. */
    private function sameOrigin(Request $request): bool
    {
        $site = $request->headers->get('Sec-Fetch-Site');

        if ($site !== null && ! in_array($site, ['same-origin', 'none'], true)) {
            return false;
        }

        $origin = $request->headers->get('Origin');

        return $origin === null || StoreHosts::normalize((string) parse_url($origin, PHP_URL_HOST)) === StoreHosts::normalize($request->getHost());
    }

    /** Where to go after signing in: only places of this store. */
    private function next(Request $request): ?string
    {
        return match ($this->nextKey($request)) {
            'checkout' => '/checkout',
            'simpan' => '/akun/alamat/baru?simpan=1',
            'afiliasi' => '/afiliasi/gabung',
            default => null,
        };
    }

    private function nextKey(Request $request): ?string
    {
        $value = $request->input('lanjut', $request->query('lanjut'));

        return in_array($value, ['checkout', 'simpan', 'afiliasi'], true) ? $value : null;
    }

    private function nextQuery(Request $request): string
    {
        $key = $this->nextKey($request);

        return $key === null ? '' : '?lanjut='.$key;
    }

    private function store(Request $request): Store
    {
        return $request->attributes->get('store');
    }

    /** 0812****7890: enough for the buyer to recognise the number, not enough to read it off the screen. */
    private static function mask(string $phone): string
    {
        $digits = ltrim($phone, '+');
        $local = str_starts_with($digits, '62') ? '0'.substr($digits, 2) : $digits;

        return substr($local, 0, 4).str_repeat('•', max(0, strlen($local) - 8)).substr($local, -4);
    }
}
