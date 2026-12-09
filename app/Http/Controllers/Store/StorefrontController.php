<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Models\CustomerReview;
use App\Models\Property;
use App\Models\Store;
use App\Models\TrackingSetting;
use App\Reviews\ReviewSettings;
use App\Reviews\ReviewText;
use App\Store\Affiliates\AffiliateLinks;
use App\Store\Catalog;
use App\Store\PageCache;
use App\Store\StoreSettings;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * The store's public pages (Prompt AA): home, all products, a category, a product, and the static pages. Rendered
 * once per store version and kept in the cache (App\Store\PageCache), with CDN-friendly headers.
 */
class StorefrontController extends Controller
{
    public function home(Request $request): BaseResponse
    {
        return $this->cached($request, 'home', function (Store $store) {
            $low = $store->settings()->lowStock();
            $all = Catalog::query()->latest('id')->limit(Catalog::PER_PAGE)->get()->map(fn ($p) => Catalog::card($p, $low));
            $featured = Catalog::query()->where('store_featured', true)->latest('id')->limit(12)->get()->map(fn ($p) => Catalog::card($p, $low));

            return view('store.home', [
                'title' => $store->settings()->brand(),
                'categories' => $this->withPictures(Catalog::categories(), $featured->concat($all)),
                'featured' => $featured->all(),
                'products' => $all->all(),
                'perks' => $this->perks($store),
            ] + $this->common())->render();
        });
    }

    /** GET /kategori: every category as a tile (the "Kategori" tab of the bottom bar). */
    public function categories(Request $request): BaseResponse
    {
        return $this->cached($request, 'categories', function (Store $store) {
            $categories = Catalog::categories()->map(function (array $c) use ($store) {
                $first = Catalog::query()->whereRaw('trim(property_type) = ?', [$c['name']])->latest('id')->first();

                return $c + ['image' => $first === null ? null : (Catalog::card($first, $store->settings()->lowStock())['images'][0]['thumb'] ?? null)];
            });

            return view('store.categories', ['title' => 'Kategori', 'categories' => $categories, 'category' => null, 'active' => 'cats'] + $this->common())->render();
        });
    }

    public function products(Request $request): BaseResponse
    {
        $q = mb_substr(trim((string) $request->query('q', '')), 0, 60);
        $sort = in_array($request->query('urut'), ['murah', 'mahal', 'baru'], true) ? (string) $request->query('urut') : 'baru';
        $page = max(1, min(200, (int) $request->query('hal', 1)));

        return $this->cached($request, 'products|'.$q.'|'.$sort.'|'.$page, fn (Store $store) => $this->list($store, null, $q, $sort, $page));
    }

    public function category(Request $request, string $slug): BaseResponse
    {
        $sort = in_array($request->query('urut'), ['murah', 'mahal', 'baru'], true) ? (string) $request->query('urut') : 'baru';
        $page = max(1, min(200, (int) $request->query('hal', 1)));

        return $this->cached($request, 'category|'.$slug.'|'.$sort.'|'.$page, function (Store $store) use ($slug, $sort, $page) {
            $category = Catalog::categoryBySlug($slug);
            abort_if($category === null, 404);

            return $this->list($store, $category, '', $sort, $page);
        });
    }

    public function product(Request $request, string $slug): BaseResponse
    {
        return $this->cached($request, 'product|'.$slug, function (Store $store) use ($slug) {
            $product = Catalog::query()->where('slug', $slug)->first();
            abort_if($product === null, 404);
            $low = $store->settings()->lowStock();
            $card = Catalog::card($product, $low);
            $related = Catalog::query()->whereKeyNot($product->getKey())
                ->when(filled($product->property_type), fn ($q) => $q->where('property_type', $product->property_type))
                ->latest('id')->limit(4)->get()->map(fn ($p) => Catalog::card($p, $low))->all();

            return view('store.product', [
                'title' => $product->name, 'product' => $card, 'related' => $related, 'reviews' => $this->reviews($product),
                'payments' => $store->settings()->payments(), 'codConfirm' => $store->settings()->codNeedsConfirmation(),
            ] + $this->common())->render();
        });
    }

    public function page(Request $request, string $page): BaseResponse
    {
        return $this->cached($request, 'page|'.$page, fn (Store $store) => view('store.page', [
            'key' => $page, 'page' => $store->settings()->page($page), 'title' => $store->settings()->page($page)['title'],
        ] + $this->common())->render());
    }

    private function list(Store $store, ?array $category, string $q, string $sort, int $page): string
    {
        $low = $store->settings()->lowStock();
        $query = Catalog::query()
            ->when($category !== null, fn ($query) => $query->whereRaw('trim(property_type) = ?', [$category['name']]))
            ->when($q !== '', fn ($query) => $query->whereRaw('lower(name) like ?', ['%'.addcslashes(mb_strtolower($q), '%_\\').'%']));
        $query = match ($sort) {
            'murah' => $query->orderBy('price_from'), 'mahal' => $query->orderByDesc('price_from'), default => $query->latest('id'),
        };
        $total = (clone $query)->count();
        $items = $query->forPage($page, Catalog::PER_PAGE)->get();

        return view('store.list', [
            'title' => $category['name'] ?? ($q !== '' ? 'Cari "'.$q.'"' : 'Semua produk'),
            'category' => $category, 'q' => $q, 'sort' => $sort, 'page' => $page, 'pageCount' => max(1, (int) ceil($total / Catalog::PER_PAGE)), 'total' => $total,
            'products' => $items->map(fn ($p) => Catalog::card($p, $low))->all(),
            'categories' => Catalog::categories(),
        ] + $this->common())->render();
    }

    /**
     * GET /ulasan/{id}: the picture or video of a review, only when the agency's Review Pelanggan is on, an admin
     * approved it, its buyer allowed it, and its product is on this store (Prompt AW). Anything else is 404, so a
     * review without permission can never be opened or downloaded. Pictures are re-encoded (no photo metadata).
     */
    public function reviewFile(Request $request, int $review): BaseResponse
    {
        $row = ReviewSettings::enabled() ? CustomerReview::query()->sendable()->whereKey($review)
            ->whereIn('kind', [CustomerReview::PHOTO, CustomerReview::CHAT, CustomerReview::VIDEO])->first() : null;
        $path = (string) $row?->path;
        $disk = Storage::disk('local');

        abort_if($row === null || $path === '' || ! str_starts_with($path, 'reviews/'.$row->tenant_id.'/') || ! $disk->exists($path), 404);
        abort_unless(Catalog::query()->whereKey($row->property_id)->exists(), 404);

        $headers = [
            'Cache-Control' => 'public, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Content-Disposition' => 'inline',
            'X-Robots-Tag' => 'noindex',
        ];
        $mime = (string) $disk->mimeType($path);

        if (str_starts_with($mime, 'video/')) {
            return response()->file($disk->path($path), $headers + ['Content-Type' => $mime]);
        }

        abort_unless(str_starts_with($mime, 'image/'), 404);
        $image = function_exists('imagecreatefromstring') ? @imagecreatefromstring((string) $disk->get($path)) : false;
        abort_if($image === false, 404);

        ob_start();
        imagejpeg($image, null, 85);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return response($bytes, 200, $headers + ['Content-Type' => 'image/jpeg']);
    }

    /**
     * A product's reviews for its page: approved by an admin AND allowed by the buyer, of this product only, with
     * the buyer's name as initials and names, numbers, addresses and resi hidden in the words. Empty when the
     * agency's Review Pelanggan is off.
     *
     * @return array{count: int, items: list<array<string, mixed>>}
     */
    private function reviews(Property $product): array
    {
        if (! ReviewSettings::enabled()) {
            return ['count' => 0, 'items' => []];
        }

        $query = CustomerReview::query()->sendable()->where('property_id', $product->getKey())
            ->where(fn ($q) => $q->where(fn ($q) => $q->whereIn('kind', [CustomerReview::PHOTO, CustomerReview::CHAT, CustomerReview::VIDEO])->whereNotNull('path'))
                ->orWhere(fn ($q) => $q->where('kind', CustomerReview::QUOTE)->whereNotNull('quote')->where('quote', '!=', '')));

        $items = (clone $query)->with('lead')->latest('id')->limit(12)->get()->map(fn (CustomerReview $r) => [
            'id' => $r->getKey(),
            'kind' => $r->kind,
            'file' => $r->kind === CustomerReview::QUOTE ? null : '/ulasan/'.$r->getKey(),
            'quote' => $r->kind === CustomerReview::QUOTE ? ReviewText::mask(trim((string) $r->quote), $r->lead) : null,
            'by' => ReviewText::initials($r->lead?->name),
            'variant' => $r->variant,
            'date' => ($r->approved_at ?? $r->created_at)?->locale('id')->translatedFormat('F Y'),
        ])->all();

        return ['count' => $items === [] ? 0 : (clone $query)->count(), 'items' => $items];
    }

    /**
     * The strip under the banner: only what the store's settings and products really offer.
     *
     * @return list<array{icon: string, title: string, text: string}>
     */
    private function perks(Store $store): array
    {
        $payments = $store->settings()->payments();
        $badges = Property::query()->where('store_visible', true)->whereNotNull('slug')->whereNotNull('price_from')->whereNotNull('shipping_promos')
            ->get(['id', 'name', 'shipping_promos'])->map(fn (Property $p) => Catalog::shipBadge($p))->filter();
        $out = [];

        if ($badges->isNotEmpty()) {
            $free = $badges->contains(fn ($b) => str_starts_with($b, 'Gratis ongkir'));
            $out[] = ['icon' => 'truck', 'title' => $free ? 'Gratis ongkir' : 'Promo ongkir', 'text' => 'Untuk produk bertanda'];
        }

        if (in_array('cod', $payments, true)) {
            $out[] = ['icon' => 'cash', 'title' => 'Bisa COD', 'text' => 'Bayar saat paket diterima'];
        }

        if (in_array('transfer', $payments, true)) {
            $out[] = ['icon' => 'bank', 'title' => 'Transfer bank', 'text' => 'Rekening dikirim lewat WhatsApp'];
        }

        if ($store->settings()->whatsapp() !== '') {
            $out[] = ['icon' => 'chat', 'title' => 'Tanya lewat WhatsApp', 'text' => 'Tanya produk sebelum membeli'];
        }

        return $out;
    }

    /**
     * Categories with the first photo among the given cards, for the shortcuts on the home page.
     *
     * @param  Collection<int, array<string, mixed>>  $categories
     * @param  Collection<int, array<string, mixed>>  $cards
     */
    private function withPictures($categories, $cards)
    {
        return $categories->map(fn (array $c) => $c + ['image' => $cards->first(fn ($p) => $p['category_slug'] === $c['slug'] && $p['images'] !== [])['images'][0]['thumb'] ?? null]);
    }

    /** @return array<string, mixed> */
    private function common(): array
    {
        return ['tracking' => TrackingSetting::active(), 'pages' => StoreSettings::PAGES];
    }

    /** @param  Closure(Store): string  $render */
    private function cached(Request $request, string $key, Closure $render): BaseResponse
    {
        $store = $request->attributes->get('store');

        // Prompt AY: an affiliate link (?ref=KODE) is counted, gets the attribution cookie, and comes back here without
        // ?ref=. The page itself, its cache and its headers never depend on the link.
        if ($request->query->has('ref')) {
            $slug = $request->route('slug');
            $product = $request->route()?->getName() === 'store.product' && is_string($slug) ? AffiliateLinks::productId($slug) : null;

            if (($redirect = AffiliateLinks::visit($request, $request->query('ref'), AffiliateLinks::publicPath($request), $product)) !== null) {
                return $redirect;
            }
        }

        return PageCache::publicHeaders(response(PageCache::remember($store, $key, fn () => $render($store))));
    }
}
