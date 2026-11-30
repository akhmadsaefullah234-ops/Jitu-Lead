<?php

namespace App\Store;

use App\Models\Store;
use App\Models\Tenant;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;

/**
 * /admin > Agensi > "Toko online": the platform owner's switch per agency (off for everyone until turned on), its
 * default subdomain and its own domain. Turning it on changes no DNS or server: docs/store-domain.md says what the
 * agency points (an A record only; MX stays).
 */
final class StoreAdmin
{
    public static function action(): Action
    {
        return Action::make('store')->label('Toko online')->icon(Heroicon::OutlinedShoppingBag)
            ->visible(fn (Tenant $t) => $t->industry()->key === 'retail')
            ->fillForm(function (Tenant $record) {
                $store = self::of($record);

                return ['enabled' => (bool) $store?->enabled, 'subdomain' => $store?->subdomain ?? $record->slug, 'domain' => $store?->domain];
            })
            ->schema([
                Toggle::make('enabled')->label('Toko online aktif')
                    ->helperText('Mati: tidak ada halaman toko, keranjang, atau checkout di domain mana pun. Hanya pengelola yang bisa menyalakan.'),
                TextInput::make('subdomain')->label('Subdomain bawaan')->required()->maxLength(63)
                    ->suffix(fn () => filled(config('store.base_domain')) ? '.'.config('store.base_domain') : ' (STORE_BASE_DOMAIN belum diisi)')
                    ->helperText('Huruf kecil, angka, dan tanda hubung.'),
                TextInput::make('domain')->label('Domain sendiri (opsional)')->maxLength(253)->placeholder('quicker.id')
                    ->helperText('Tanpa https://. www. ikut otomatis. Arahkan A record domain ini ke server (lihat docs/store-domain.md); MX tidak diubah.'),
                Text::make('Menyalakan toko tidak mengubah DNS atau server. SSL untuk domain sendiri dipasang di server sesuai panduan.'),
            ])
            ->action(function (Tenant $record, array $data) {
                $sub = mb_strtolower(trim((string) $data['subdomain']));
                $domain = filled($data['domain'] ?? null) ? StoreHosts::normalize((string) preg_replace(['#^https?://#i', '#[/?\#:].*$#'], '', trim((string) $data['domain']))) : null;
                $domain = $domain !== null && str_starts_with($domain, 'www.') ? substr($domain, 4) : $domain;

                if (! StoreHosts::validSubdomain($sub)) {
                    throw ValidationException::withMessages(['mountedActions.0.data.subdomain' => 'Subdomain tidak valid atau dipakai sistem.']);
                }

                if ($domain !== null && ! StoreHosts::validDomain($domain)) {
                    throw ValidationException::withMessages(['mountedActions.0.data.domain' => 'Domain tidak valid.']);
                }

                $taken = fn (string $column, string $value) => Store::query()->withoutGlobalScopes()->where($column, $value)->where('tenant_id', '!=', $record->getKey())->exists();

                if ($taken('subdomain', $sub)) {
                    throw ValidationException::withMessages(['mountedActions.0.data.subdomain' => 'Subdomain sudah dipakai agensi lain.']);
                }

                if ($domain !== null && $taken('domain', $domain)) {
                    throw ValidationException::withMessages(['mountedActions.0.data.domain' => 'Domain sudah dipakai agensi lain.']);
                }

                $store = self::of($record) ?? (new Store)->forceFill(['tenant_id' => $record->getKey()]);
                $store->forceFill(['enabled' => (bool) $data['enabled'], 'subdomain' => $sub, 'domain' => $domain]);
                $store->cache_version = (int) $store->cache_version + 1;
                $store->save();

                Notification::make()->title($store->enabled ? 'Toko online aktif' : 'Toko online mati')
                    ->body($store->enabled ? 'Alamat: '.($store->url() ?? '(isi STORE_BASE_DOMAIN atau domain sendiri)') : 'Tidak ada rute toko yang menjawab.')->success()->send();
            });
    }

    public static function of(Tenant $tenant): ?Store
    {
        return Store::query()->withoutGlobalScopes()->where('tenant_id', $tenant->getKey())->first();
    }
}
