<?php

namespace App\Privacy;

use App\Models\DataConsent;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * "Izinkan pengelola platform mengunduh data lead" (Prompt Z). The agency is the controller of its leads and the
 * platform a processor acting on its instructions (privacy policy), so the platform's lead download only takes the
 * agencies whose admin switched this on. Off by default (no row), only the agency's admin changes it (Data & privasi),
 * every change is a new row with the time, the person and the version of the text they saw. Revoking applies at once.
 * The platform owner's own agency goes through the same switch.
 */
final class PlatformLeadConsent
{
    public const KIND = 'platform_lead_export';

    public const VERSION = '2026-12-03';

    public const TEXT = 'Saya mengizinkan pengelola platform JITU LEAD mengunduh data lead agensi ini (nama, nomor HP, kota/kecamatan, sumber, '
        .'tahap, produk/minat, nilai, tanggal, dan status kiriman) untuk analisis pasar per kategori bisnis dan peningkatan layanan JITU LEAD. '
        .'Isi chat, bukti bayar, data rekening, dan kunci integrasi tidak ikut. Data tidak dipakai untuk menghubungi pembeli, tidak diimpor ke '
        .'agensi lain, dan tidak dikirim ke layanan luar. Setiap unduhan tercatat dan terlihat di halaman ini. Izin bisa dicabut kapan saja dan '
        .'berlaku seketika untuk unduhan berikutnya.';

    public static function current(Tenant $tenant): ?DataConsent
    {
        return DataConsent::query()->with('user:id,name')->where('tenant_id', $tenant->getKey())->where('kind', self::KIND)->latest('id')->first();
    }

    public static function granted(Tenant $tenant): bool
    {
        return (bool) self::current($tenant)?->granted;
    }

    public static function set(Tenant $tenant, bool $granted, User $by): DataConsent
    {
        return DataConsent::query()->create([
            'tenant_id' => $tenant->getKey(), 'kind' => self::KIND, 'granted' => $granted, 'text_version' => self::VERSION, 'text' => self::TEXT,
            'user_id' => $by->getKey(), 'ip' => request()?->ip(),
        ]);
    }

    /** @return Collection<int, int> ids of the agencies whose newest choice is "granted" */
    public static function grantedTenantIds(): Collection
    {
        $latest = DataConsent::query()->where('kind', self::KIND)->selectRaw('max(id)')->groupBy('tenant_id');

        return DataConsent::query()->whereIn('id', $latest)->where('granted', true)->pluck('tenant_id')->map(fn ($id) => (int) $id);
    }
}
