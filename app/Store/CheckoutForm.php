<?php

namespace App\Store;

use App\LeadForms\FormFields;
use App\Models\Region;

/**
 * The checkout's buyer fields, built from the same field definitions as the order forms, so the address is read,
 * written and checked exactly the same way (App\LeadForms\FormFields, App\Leads\AddressCheck): RT/RW or dusun, and
 * without an RT/RW a house number or a landmark. Region dropdowns once the regions are imported, typing before.
 */
final class CheckoutForm
{
    /** @return list<array<string, mixed>> */
    public static function fields(?bool $regions = null): array
    {
        $regions ??= self::regionsReady();

        return FormFields::normalize([
            ['key' => 'nama', 'type' => 'text', 'label' => 'Nama penerima', 'required' => true, 'maps_to' => 'name', 'placeholder' => 'Nama lengkap'],
            ['key' => 'whatsapp', 'type' => 'phone', 'label' => 'Nomor WhatsApp', 'required' => true, 'maps_to' => 'phone', 'placeholder' => '0812xxxxxxxx'],
            ['key' => 'alamat', 'type' => 'address', 'label' => 'Alamat pengiriman', 'required' => true, 'maps_to' => 'shipping_address',
                'mode' => $regions ? 'region' : null,
                'parts' => ['street', 'rt_rw', 'dusun', 'landmark', 'kelurahan', 'kecamatan', 'kota', 'provinsi', 'kode_pos'],
                'required_parts' => $regions ? ['street', 'kelurahan', 'kecamatan', 'kota', 'provinsi'] : ['street', 'kecamatan', 'kota'],
                'rules' => FormFields::RETAIL_RULES,
                'address_options' => $regions ? ['hide_postal'] : []],
            ['key' => 'catatan', 'type' => 'textarea', 'label' => 'Catatan untuk penjual (opsional)', 'maps_to' => 'note'],
        ]);
    }

    public static function address(): array
    {
        return collect(self::fields())->firstWhere('key', 'alamat');
    }

    public static function regionsReady(): bool
    {
        try {
            return Region::query()->where('level', Region::PROVINCE)->exists();
        } catch (\Throwable) {
            return false;
        }
    }
}
