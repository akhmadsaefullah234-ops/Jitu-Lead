<?php

use App\Auth\VerificationLinkProblem;
use App\Http\Middleware\ResolveStore;
use App\Http\Middleware\StoreHostGate;
use App\Store\StoreHosts;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            Route::middleware([])->group(base_path('routes/webhooks.php'));
            Route::middleware([])->group(base_path('routes/public.php'));
            // Toko online: only reachable through a store host (App\Http\Middleware\StoreHostGate).
            Route::middleware([])->prefix(StoreHosts::PREFIX)->group(base_path('routes/store.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // One-click unsubscribe from mail apps carries no CSRF token; the signed URL is the proof.
        $middleware->preventRequestForgery(except: ['email/berhenti/*']);
        // Which host is the app and which is an agency's store; unknown hosts are refused (Prompt AA).
        $middleware->append(StoreHostGate::class);
        $middleware->alias(['store' => ResolveStore::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A wrong or expired email verification link gets a page that explains it, not a bare 403.
        $exceptions->render(fn (Throwable $e, Request $request) => VerificationLinkProblem::render($e, $request));
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
