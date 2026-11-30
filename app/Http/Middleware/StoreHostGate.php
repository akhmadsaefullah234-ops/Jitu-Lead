<?php

namespace App\Http\Middleware;

use App\Store\StoreHosts;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Global, before routing (Prompt AA). On a store host every path is served from the store's own routes
 * (routes/store.php, under the internal prefix), so the CRM, admin, login, Livewire and webhook routes simply do not
 * exist there. On the app's hosts the internal prefix is refused, so store pages never answer on the app domain.
 * A host that is neither is refused.
 */
class StoreHostGate
{
    public function handle(Request $request, Closure $next): Response
    {
        $host = StoreHosts::normalize($request->getHost());
        $path = '/'.ltrim($request->getPathInfo(), '/');
        $internal = $path === '/'.StoreHosts::PREFIX || str_starts_with($path, '/'.StoreHosts::PREFIX.'/');

        if (StoreHosts::isAppHost($host)) {
            abort_if($internal, 404);

            return $next($request);
        }

        $store = StoreHosts::find($host);

        if ($store === null) {
            abort_if(config('store.reject_unknown_hosts') || $internal, 404);

            return $next($request);
        }

        $server = $request->server->all();
        $query = $request->getQueryString();
        $server['REQUEST_URI'] = '/'.StoreHosts::PREFIX.($path === '/' ? '' : $path).($query !== null ? '?'.$query : '');
        // The front controller is the site root on every host (nginx try_files … /index.php).
        $server['SCRIPT_NAME'] = '/index.php';
        $server['PHP_SELF'] = '/index.php';

        $store->setRelation('tenant', $store->tenant()->first());
        $rewritten = $request->duplicate(server: $server);
        $rewritten->attributes->set('store', $store);
        $rewritten->setRouteResolver($request->getRouteResolver());
        $rewritten->setUserResolver($request->getUserResolver());
        app()->instance('request', $rewritten);

        return $next($rewritten);
    }
}
