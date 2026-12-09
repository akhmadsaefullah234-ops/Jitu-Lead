<?php

namespace App\Providers;

use App\Ai\Transcriber;
use App\Ai\WhisperTranscriber;
use App\Models\BuyerRiskOverride;
use App\Models\CustomerReview;
use App\Models\Lead;
use App\Shipping\Buyers\BuyerRisk;
use App\Support\CurrentTenant;
use App\Tutorials\CaptureFakes;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\BasePage;
use Filament\Tables\Table;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(CurrentTenant::class);
        // Per-request memo of App\Shipping\Buyers\BuyerRisk (area lines, returned addresses).
        $this->app->scoped(BuyerRisk::class.'.cache', fn () => new \ArrayObject);
        $this->app->bind(Transcriber::class, WhisperTranscriber::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Deleting a buyer's last lead (privacy) also deletes an admin's correction of their delivery-risk level.
        // A deleted buyer's reviews (and their files) go with them (Review Pelanggan, Prompt AG).
        Lead::forceDeleting(function (Lead $lead) {
            CustomerReview::query()->withoutGlobalScopes()->where('lead_id', $lead->getKey())->get()->each->delete();
        });

        Lead::forceDeleted(function (Lead $lead) {
            if (filled($lead->phone) && ! Lead::withTrashed()->withoutGlobalScope('tenant')->where('tenant_id', $lead->tenant_id)->where('phone', $lead->phone)->exists()) {
                BuyerRiskOverride::query()->withoutGlobalScopes()->where('tenant_id', $lead->tenant_id)->where('phone', $lead->phone)->delete();
            }
        });

        if (CaptureFakes::enabled()) {
            CaptureFakes::register();
        }

        // Password::sendResetLink (e.g. the super admin's "send reset link" action) has no web route of its own: point it at the app panel's reset page.
        ResetPassword::createUrlUsing(fn ($user, string $token) => Filament::getPanel('app')->getResetPasswordUrl($token, $user));

        // On phones every table row becomes a card with its fields stacked, so no table needs sideways scrolling.
        // The filter button is labelled "Filter" (not a bare funnel), so search and filters read as one short row on phones.
        Table::configureUsing(fn (Table $table) => $table->stackedOnMobile()
            ->filtersTriggerAction(fn (Action $action, Table $table) => $action->button()->label('Filter')
                // The button's count badge would read "0" with no filter on; responsive.css hides it then.
                ->extraAttributes(['data-active-filters' => $table->getActiveFiltersCount()])));

        // Save and cancel stay in reach at the bottom of the screen while a long form is scrolled
        // (create and edit pages, settings pages); responsive.css lifts the bar above the phone tab bar.
        BasePage::stickyFormActions();

        RateLimiter::for('webhooks', fn (Request $request) => Limit::perMinute(300)->by($request->route('token') ?? $request->ip()));
        RateLimiter::for('ipaymu-notify', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));
        RateLimiter::for('public-pages', fn (Request $request) => Limit::perMinute(120)->by($request->ip()));
        RateLimiter::for('regions', fn (Request $request) => Limit::perMinute(300)->by($request->ip()));
        RateLimiter::for('form-submit', fn (Request $request) => Limit::perMinute(10)->by($request->route('tenant').'|'.$request->route('form').'|'.$request->ip()));
        // Toko online (config/store.php limits), per store and visitor.
        $store = fn (Request $request) => ($request->attributes->get('store')?->getKey() ?? '-').'|'.$request->ip();
        RateLimiter::for('store-pages', fn (Request $request) => Limit::perMinute((int) config('store.limits.pages_per_minute', 240))->by($store($request)));
        RateLimiter::for('store-cart', fn (Request $request) => Limit::perMinute((int) config('store.limits.cart_per_minute', 60))->by($store($request)));
        RateLimiter::for('store-checkout', fn (Request $request) => Limit::perMinute((int) config('store.limits.checkout_per_minute', 5))->by($store($request)));
        // Prompt AX: sign-in requests and code checks of store accounts, per store and visitor.
        RateLimiter::for('store-login', fn (Request $request) => Limit::perMinute((int) config('store.customers.login_per_minute', 10))->by($store($request)));
        RateLimiter::for('proof-upload', fn (Request $request) => [
            Limit::perHour(10)->by('proof-link|'.$request->route('token')),
            Limit::perHour(20)->by('proof-ip|'.$request->ip()),
        ]);
        RateLimiter::for('capture', fn (Request $request) => Limit::perMinute(10)->by($request->route('token').'|'.$request->ip()));
    }
}
