<?php

namespace App\Store\Customers;

use App\LeadForms\FormFields;
use App\Leads\AddressCheck;
use App\Models\StoreCustomer;
use App\Models\StoreCustomerAddress;
use App\Store\CheckoutForm;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Saved addresses of a store customer (Prompt AX). An address is read and checked with the checkout's own fields
 * (App\Store\CheckoutForm: the same parts, the same rules, App\Leads\AddressCheck), and kept as the raw parts the
 * checkout sends, so the checkout fills them back in and the order passes the same checks as a typed address.
 * One address is the primary one; the first saved address is.
 */
final class CustomerAddresses
{
    public const MAX = 10;

    /** The checkout's address parts (App\Store\CheckoutForm), whichever way the regions are picked. */
    private const PARTS = ['street', 'rt_rw', 'dusun', 'landmark', 'kelurahan', 'kecamatan', 'kota', 'provinsi', 'kode_pos', 'rt_kind'];

    /**
     * @param  array<string, mixed>  $input  nama (recipient), alamat (the parts), label
     * @return array{ok: true, recipient: string, parts: array<string, string>, summary: string, label: ?string}|array{ok: false, errors: array<string, list<string>>}
     */
    public static function read(array $input): array
    {
        $fields = array_values(array_filter(CheckoutForm::fields(), fn (array $f) => in_array($f['key'], ['nama', 'alamat'], true)));
        $raw = ['nama' => is_scalar($input['nama'] ?? null) ? (string) $input['nama'] : '', 'alamat' => self::clean($input['alamat'] ?? [])];
        $prepared = FormFields::prepare($fields, $raw);
        $validator = Validator::make(['f' => $prepared, 'label' => $input['label'] ?? null], [
            ...FormFields::rules($fields),
            'label' => ['nullable', 'string', 'max:40'],
        ], [], FormFields::attributes($fields) + ['label' => 'label']);

        if ($validator->fails()) {
            return ['ok' => false, 'errors' => $validator->errors()->toArray()];
        }

        $data = $validator->validated();
        $answers = FormFields::answers($fields, $data['f']);
        $parts = (array) ($answers['lead']['shipping_address_parts'] ?? []);
        $summary = (string) ($answers['lead']['shipping_address'] ?? '');

        if (($problem = AddressCheck::problem($parts, $summary)) !== null) {
            return ['ok' => false, 'errors' => ['f.alamat' => [$problem]]];
        }

        return [
            'ok' => true,
            'recipient' => mb_substr(trim((string) $data['f']['nama']), 0, 120),
            'parts' => self::clean($data['f']['alamat'] ?? []),
            'summary' => mb_substr($summary, 0, 1000),
            'label' => filled($data['label'] ?? null) ? trim((string) $data['label']) : null,
        ];
    }

    /** @param  array{recipient: string, parts: array, summary: string, label: ?string}  $data */
    public static function save(StoreCustomer $customer, array $data, ?StoreCustomerAddress $address = null, bool $primary = false): StoreCustomerAddress
    {
        return DB::transaction(function () use ($customer, $data, $address, $primary) {
            $address ??= new StoreCustomerAddress(['store_customer_id' => $customer->getKey()]);
            $first = ! $customer->addresses()->whereKeyNot($address->getKey() ?? 0)->exists();
            $address->fill(['recipient' => $data['recipient'], 'parts' => $data['parts'], 'summary' => $data['summary'], 'label' => $data['label']])->save();

            if ($first || $primary) {
                self::makePrimary($customer, $address);
            }

            if (blank($customer->name)) {
                $customer->forceFill(['name' => $data['recipient']])->save();
            }

            return $address;
        });
    }

    public static function makePrimary(StoreCustomer $customer, StoreCustomerAddress $address): void
    {
        DB::transaction(function () use ($customer, $address) {
            StoreCustomerAddress::query()->where('store_customer_id', $customer->getKey())->whereKeyNot($address->getKey())->update(['is_primary' => false]);
            $address->forceFill(['is_primary' => true])->save();
        });
    }

    public static function delete(StoreCustomer $customer, StoreCustomerAddress $address): void
    {
        DB::transaction(function () use ($customer, $address) {
            $wasPrimary = $address->is_primary;
            $address->delete();
            $next = $wasPrimary ? StoreCustomerAddress::query()->where('store_customer_id', $customer->getKey())->orderBy('id')->first() : null;

            if ($next !== null) {
                $next->forceFill(['is_primary' => true])->save();
            }
        });
    }

    /**
     * What the checkout fills in: the recipient and the raw parts of an address.
     *
     * @return array{id: int, nama: string, alamat: array<string, string>, ringkas: string, utama: bool, label: ?string}
     */
    public static function forCheckout(StoreCustomerAddress $address): array
    {
        return ['id' => $address->getKey(), 'nama' => $address->recipient, 'alamat' => self::clean($address->parts), 'ringkas' => (string) $address->summary, 'utama' => $address->is_primary, 'label' => $address->label];
    }

    /** @return array<string, string> only the checkout's address parts, as short strings */
    private static function clean(mixed $parts): array
    {
        $allowed = self::PARTS;
        $out = [];

        foreach (is_array($parts) ? $parts : [] as $key => $value) {
            if (in_array($key, $allowed, true) && is_scalar($value) && trim((string) $value) !== '') {
                $out[$key] = mb_substr(trim((string) $value), 0, 100);
            }
        }

        return $out;
    }
}
