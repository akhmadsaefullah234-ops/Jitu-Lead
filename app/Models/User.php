<?php

namespace App\Models;

use App\Enums\Role;
use App\Support\PhoneNumber;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasAvatar;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery, HasAvatar, HasTenants, MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    // Two-step verification (authenticator app) of the platform panel, required before the lead download (Prompt Z).
    use HasFactory, InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery, Notifiable;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_super_admin' => 'boolean',
            'notify_leads' => 'boolean',
            'notify_messages' => 'boolean',
            'contact_consent_at' => 'datetime',
            'whatsapp_prompt_dismissed_at' => 'datetime',
            'trial_emails_unsubscribed_at' => 'datetime',
            'whatsapp_verified_at' => 'datetime',
        ];
    }

    /** Stores a WhatsApp number as 62812..., or null when it is not an Indonesian mobile number. */
    public function setWhatsapp(?string $number): void
    {
        $this->whatsapp = PhoneNumber::whatsapp($number);
    }

    /** Whether the WhatsApp number on the profile is the one confirmed with a code (App\Reports\WhatsAppVerification). */
    public function hasVerifiedWhatsapp(): bool
    {
        return filled($this->whatsapp) && $this->whatsapp_verified_at !== null && $this->whatsapp_verified_number === $this->whatsapp;
    }

    /** The photo set on Profil saya (public disk, avatars/{user id}/...), or null for the initials. */
    public function getFilamentAvatarUrl(): ?string
    {
        $path = (string) $this->avatar_path;

        if (! preg_match('#^avatars/'.$this->getKey().'/[A-Za-z0-9._-]+$#', $path)) {
            return null;
        }

        $url = Storage::disk('public')->url($path);

        return str_starts_with($url, '/') ? url($url) : $url;
    }

    public function pushSubscriptions(): HasMany
    {
        return $this->hasMany(PushSubscription::class);
    }

    public function tenants(): BelongsToMany
    {
        return $this->belongsToMany(Tenant::class)
            ->using(Membership::class)
            ->withPivot(['role', 'status', 'takes_leads', 'lead_share'])
            ->withTimestamps();
    }

    public function activeTenants(): BelongsToMany
    {
        return $this->tenants()->wherePivot('status', 'active');
    }

    public function canAccessPanel(Panel $panel): bool
    {
        // The owner's panel is for super admins only. In the agency panel, tenant
        // access is checked per tenant in canAccessTenant(); a new user with no
        // tenant yet still needs the panel to register their agency.
        return $panel->getId() === 'admin' ? (bool) $this->is_super_admin : true;
    }

    public function getTenants(Panel $panel): Collection
    {
        return $this->activeTenants()->orderBy('name')->get();
    }

    public function canAccessTenant(Model $tenant): bool
    {
        // A suspended agency is locked out by the platform owner.
        return $tenant->status !== 'suspended' && $this->activeTenants()->whereKey($tenant->getKey())->exists();
    }

    /**
     * The user's role in a tenant, or null when they are not an active member.
     */
    public function roleIn(?Tenant $tenant): ?Role
    {
        if ($tenant === null) {
            return null;
        }

        $membership = $this->activeTenants()->whereKey($tenant->getKey())->first()?->pivot;

        return $membership?->role;
    }
}
