<?php

namespace App\Http\Middleware;

use App\Models\Store;
use App\Support\CurrentTenant;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

/** Store routes: the store StoreHostGate found for this host becomes the request's tenant. Nothing else gets here. */
class ResolveStore
{
    public function __construct(private CurrentTenant $current) {}

    public function handle(Request $request, Closure $next): Response
    {
        $store = $request->attributes->get('store');
        abort_unless($store instanceof Store && $store->enabled, 404);

        $this->current->set($store->tenant);
        View::share('store', $store);
        View::share('brand', $store->settings());
        View::share('rupiah', fn ($n) => 'Rp'.number_format((int) $n, 0, ',', '.'));

        return $next($request);
    }
}
