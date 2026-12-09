<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Models\Affiliate;
use App\Models\AffiliateProgram;
use App\Models\Property;
use App\Models\Store;
use App\Models\StoreCustomer;
use App\Store\Affiliates\AffiliateLinks;
use App\Store\Affiliates\AffiliateStats;
use App\Store\Affiliates\Leaderboard;
use App\Store\Affiliates\ProgramSettings;
use App\Store\Affiliates\Signup;
use App\Store\Catalog;
use App\Store\Customers\CustomerSession;
use App\Store\PageCache;
use App\Store\StoreHosts;
use App\Store\StoreSettings;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * "Quicker Partner", the affiliate programme of the store (Prompt AY).
 *
 * - /afiliasi and /afiliasi/syarat: public, cached like the other public pages, no cookie.
 * - /afiliasi/gabung, /afiliasi/dasbor, /afiliasi/berhenti: only with the store account of Prompt AX (WhatsApp number
 *   + code), no-store and noindex. Nothing of the CRM is reachable from here; the dashboard shows counts and amounts,
 *   never a buyer's name, number or address, and never the full payout account once saved.
 * - /a/KODE: the short affiliate link (App\Store\Affiliates\AffiliateLinks).
 *
 * Every one of these answers 404 while the agency's programme is off (or its amounts were never saved).
 */
class AffiliateController extends Controller
{
    private const NOTICES = ['gabung' => 'Selamat bergabung! Bagikan tautan Anda di bawah. Komisi muncul di sini setelah ada pesanan lewat tautan Anda.'];

    public function landing(Request $request): BaseResponse
    {
        $program = $this->program();
        $store = $this->store($request);

        return PageCache::publicHeaders(response(PageCache::remember($store, 'afiliasi|'.$program->updated_at?->timestamp.'|'.now()->format('YmdH'), fn () => view('store.affiliate.landing', [
            'title' => 'Program afiliasi', 'settings' => $program->settings(), 'products' => $this->products($program->settings()),
            'leaders' => Leaderboard::month(), 'tracking' => null, 'pages' => StoreSettings::PAGES,
        ])->render())));
    }

    public function terms(Request $request): BaseResponse
    {
        $program = $this->program();

        return PageCache::publicHeaders(response(PageCache::remember($this->store($request), 'afiliasi-syarat|'.$program->updated_at?->timestamp, fn () => view('store.affiliate.terms', [
            'title' => 'Syarat program afiliasi', 'settings' => $program->settings(), 'tracking' => null, 'pages' => StoreSettings::PAGES,
        ])->render())));
    }

    /** GET /a/KODE: the short link to the home page. A code that does not count goes home without a cookie. */
    public function short(Request $request, string $code): BaseResponse
    {
        $this->program();

        return AffiliateLinks::visit($request, $code, '/') ?? $this->go('/');
    }

    public function joinForm(Request $request): BaseResponse
    {
        $program = $this->program();
        $me = CustomerSession::customer($request);

        if ($me !== null && $this->affiliateOf($me) !== null) {
            return $this->go('/afiliasi/dasbor');
        }

        return $this->page('store.affiliate.join', ['title' => 'Gabung program afiliasi', 'me' => $me, 'errors' => [], 'settings' => $program->settings()]);
    }

    public function join(Request $request): BaseResponse
    {
        abort_unless($this->sameOrigin($request), 403);
        $program = $this->program();
        $me = CustomerSession::customer($request);

        if ($me === null) {
            return $this->go('/masuk?lanjut=afiliasi');
        }

        // One affiliate per number: a second sign-up goes to the dashboard.
        if ($this->affiliateOf($me) !== null) {
            return $this->go('/afiliasi/dasbor');
        }

        $input = array_map(fn ($v) => is_scalar($v) ? mb_substr((string) $v, 0, 100) : '', $request->only(['nickname', 'channel', 'provider', 'number', 'holder', 'terms']));
        $result = Signup::join($program, $me, $input, (string) $request->ip(), AffiliateLinks::device($request));

        if (! $result['ok']) {
            return $this->page('store.affiliate.join', ['title' => 'Gabung program afiliasi', 'me' => $me, 'errors' => $result['errors'], 'settings' => $program->settings()], 422);
        }

        return $this->go('/afiliasi/dasbor?ok=gabung');
    }

    public function dashboard(Request $request): BaseResponse
    {
        $program = $this->program();
        $me = CustomerSession::customer($request);

        if ($me === null) {
            return $this->go('/masuk?lanjut=afiliasi');
        }

        $affiliate = $this->affiliateOf($me);

        if ($affiliate === null) {
            return $this->go('/afiliasi/gabung');
        }

        // The devices the affiliate uses: an order from one of them never earns the affiliate's own commission.
        Signup::rememberDevice($affiliate, AffiliateLinks::device($request));
        $settings = $program->settings();
        $store = $this->store($request);
        $home = $store->url('/') ?? 'https://'.StoreHosts::normalize($request->getHost()).'/';
        $short = rtrim($home, '/').'/a/'.$affiliate->code;

        return $this->page('store.affiliate.dashboard', [
            'title' => 'Dasbor afiliasi', 'affiliate' => $affiliate, 'settings' => $settings, 'stats' => AffiliateStats::of($affiliate, $settings),
            'home' => $home.'?ref='.$affiliate->code, 'short' => $short,
            'qr' => (new QRCode(new QROptions(['outputType' => QRCode::OUTPUT_MARKUP_SVG, 'scale' => 5, 'addQuietzone' => true, 'outputBase64' => true])))->render($short),
            'products' => collect($this->products($settings))->map(fn (array $p) => $p + ['link' => rtrim($home, '/').'/produk/'.$p['slug'].'?ref='.$affiliate->code])->all(),
            'payouts' => $affiliate->payouts()->latest('paid_on')->limit(24)->get(),
            'leaders' => Leaderboard::month(),
            'notice' => self::NOTICES[$request->query('ok')] ?? null,
        ]);
    }

    /** POST /afiliasi/berhenti: the affiliate leaves. Links stop counting; approved commission is still paid. */
    public function stop(Request $request): BaseResponse
    {
        abort_unless($this->sameOrigin($request), 403);
        $this->program();
        $me = CustomerSession::customer($request);
        $affiliate = $me ? $this->affiliateOf($me) : null;
        abort_if($affiliate === null, 404);

        if ($affiliate->status !== Affiliate::STOPPED) {
            $affiliate->forceFill(['status' => Affiliate::STOPPED, 'stopped_at' => now(), 'status_note' => 'Berhenti atas permintaan sendiri'])->save();
        }

        return $this->go('/afiliasi/dasbor');
    }

    /** @return list<array{name: string, slug: string, commission: int, image: ?string, price: ?int}> the products of the programme */
    private function products(ProgramSettings $settings): array
    {
        $amounts = $settings->commissions();

        return Catalog::query()->whereIn('id', array_keys($amounts))->orderBy('name')->get()
            ->map(function (Property $p) use ($amounts) {
                $card = Catalog::card($p, 0);

                return ['name' => $p->name, 'slug' => (string) $p->slug, 'commission' => $amounts[$p->getKey()], 'image' => $card['images'][0]['url'] ?? null, 'thumb' => $card['images'][0]['thumb'] ?? null, 'price' => $card['price'] ?? null];
            })->all();
    }

    private function affiliateOf(StoreCustomer $customer): ?Affiliate
    {
        return Affiliate::query()->where('phone_hash', $customer->phone_hash)->first();
    }

    private function program(): AffiliateProgram
    {
        $program = AffiliateProgram::live();
        abort_if($program === null, 404);

        return $program;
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

    /** Only same-origin forms, as the account pages (Prompt AX). */
    private function sameOrigin(Request $request): bool
    {
        $site = $request->headers->get('Sec-Fetch-Site');

        if ($site !== null && ! in_array($site, ['same-origin', 'none'], true)) {
            return false;
        }

        $origin = $request->headers->get('Origin');

        return $origin === null || StoreHosts::normalize((string) parse_url($origin, PHP_URL_HOST)) === StoreHosts::normalize($request->getHost());
    }

    private function store(Request $request): Store
    {
        return $request->attributes->get('store');
    }
}
