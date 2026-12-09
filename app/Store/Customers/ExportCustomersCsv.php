<?php

namespace App\Store\Customers;

use App\Models\StoreCustomer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Pelanggan toko as CSV (Prompt AX), for the agency's admins only: what the list shows, search and filters applied.
 * UTF-8 with BOM; a value that a spreadsheet would read as a formula is quoted.
 */
final class ExportCustomersCsv
{
    public const HEADER = ['Nama', 'WhatsApp', 'Email', 'Setuju promo', 'Waktu setuju promo', 'Jumlah pesanan', 'Total belanja', 'Pesanan terakhir', 'Alamat utama', 'Daftar'];

    /**
     * @param  Builder<StoreCustomer>  $query  with the orders_count, orders_total and last_order_at of StoreCustomerResource
     * @param  resource  $out
     */
    public function __invoke(Builder $query, $out): int
    {
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, self::HEADER, ',', '"', '');
        $count = 0;
        $tz = config('app.timezone');

        $query->with('primaryAddress')->reorder('store_customers.id')->chunkById(200, function ($rows) use ($out, &$count, $tz) {
            foreach ($rows as $c) {
                fputcsv($out, array_map($this->safe(...), [
                    $c->name, $c->phone, $c->email,
                    $c->promo_opt_in ? 'Ya' : 'Tidak',
                    $c->promo_opt_in_at?->timezone($tz)->format('Y-m-d H:i'),
                    (int) $c->orders_count, (int) $c->orders_total,
                    $c->last_order_at ? Carbon::parse($c->last_order_at)->timezone($tz)->format('Y-m-d H:i') : null,
                    $c->primaryAddress?->summary,
                    $c->created_at?->timezone($tz)->format('Y-m-d H:i'),
                ]), ',', '"', '');
                $count++;
            }
        }, 'store_customers.id', 'id');

        return $count;
    }

    private function safe(mixed $value): mixed
    {
        if (! is_string($value) || $value === '' || preg_match('/^\+\d+$/', $value)) {
            return $value;
        }

        return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }
}
