<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Store\StoreSettings;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * An agency's online store (Prompt AA). One per agency. `enabled` is the switch only the platform owner turns on
 * (/admin > Agensi > Toko online); while it is off no store page, cart or checkout answers on any host.
 * Must run inside the tenant, except App\Store\StoreHosts, which finds a store by its host before any tenant is set.
 */
#[Fillable(['settings', 'pages'])]
class Store extends Model
{
    use BelongsToTenant;

    protected $attributes = ['enabled' => false, 'cache_version' => 1];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'settings' => 'array', 'pages' => 'array', 'cache_version' => 'integer'];
    }

    public function settings(): StoreSettings
    {
        return new StoreSettings($this);
    }

    /** The host buyers are sent to: the agency's own domain once set, else the default subdomain. */
    public function primaryHost(): ?string
    {
        if (filled($this->domain)) {
            return $this->domain;
        }

        return filled($this->subdomain) && filled(config('store.base_domain')) ? $this->subdomain.'.'.config('store.base_domain') : null;
    }

    public function url(string $path = '/'): ?string
    {
        $host = $this->primaryHost();

        return $host === null ? null : 'https://'.$host.'/'.ltrim($path, '/');
    }

    /** The store of the current tenant, or null when the platform owner has not made one. */
    public static function current(): ?self
    {
        return static::query()->first();
    }
}
