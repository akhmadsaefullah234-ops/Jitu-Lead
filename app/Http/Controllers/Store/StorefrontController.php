<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Models\TrackingSetting;
use App\Store\Catalog;
use App\Store\PageCache;
use App\Store\StoreSettings;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The store's public pages (Prompt AA): home, all products, a category, a product, and the static pages. Rendered
 * once per store version and kept in the cache (App\Store\PageCache), with CDN-friendly headers.
 */
class StorefrontController extends Controller
{
    public function home(Request $request): Response
    {
        return $this->cached($request, 'home', function (Store $store) {
            $low = $store->settings()->lowStock();
            $all = Catalog::query()->orderByDesc('store_featured')->latest('id')->limit(Catalog::PER_PAGE)->get();

            return view('store.home', [
                'title' => $store->settings()->brand(),
                'categories' => Catalog::categories(),
                'products' => $all->map(fn ($p) => Catalog::card($p, $low))->all(),
            ] + $this->common())->render();
        });
    }

    public function products(Request $request): Response
    {
        $q = mb_substr(trim((string) $request->query('q', '')), 0, 60);
        $sort = in_array($request->query('urut'), ['murah', 'mahal', 'baru'], true) ? (string) $request->query('urut') : 'baru';
        $page = max(1, min(200, (int) $request->query('hal', 1)));

        return $this->cached($request, 'products|'.$q.'|'.$sort.'|'.$page, fn (Store $store) => $this->list($store, null, $q, $sort, $page));
    }

    public function category(Request $request, string $slug): Response
    {
        $sort = in_array($request->query('urut'), ['murah', 'mahal', 'baru'], true) ? (string) $request->query('urut') : 'baru';
        $page = max(1, min(200, (int) $request->query('hal', 1)));

        return $this->cached($request, 'category|'.$slug.'|'.$sort.'|'.$page, function (Store $store) use ($slug, $sort, $page) {
            $category = Catalog::categoryBySlug($slug);
            abort_if($category === null, 404);

            return $this->list($store, $category, '', $sort, $page);
        });
    }

    public function product(Request $request, string $slug): Response
    {
        return $this->cached($request, 'product|'.$slug, function (Store $store) use ($slug) {
            $product = Catalog::query()->where('slug', $slug)->first();
            abort_if($product === null, 404);
            $low = $store->settings()->lowStock();
            $card = Catalog::card($product, $low);
            $related = Catalog::query()->whereKeyNot($product->getKey())
                ->when(filled($product->property_type), fn ($q) => $q->where('property_type', $product->property_type))
                ->latest('id')->limit(4)->get()->map(fn ($p) => Catalog::card($p, $low))->all();

            return view('store.product', ['title' => $product->name, 'product' => $card, 'related' => $related] + $this->common())->render();
        });
    }

    public function page(Request $request, string $page): Response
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

    /** @return array<string, mixed> */
    private function common(): array
    {
        return ['tracking' => TrackingSetting::active(), 'pages' => StoreSettings::PAGES];
    }

    /** @param  Closure(Store): string  $render */
    private function cached(Request $request, string $key, Closure $render): Response
    {
        $store = $request->attributes->get('store');

        return PageCache::publicHeaders(response(PageCache::remember($store, $key, fn () => $render($store))));
    }
}
