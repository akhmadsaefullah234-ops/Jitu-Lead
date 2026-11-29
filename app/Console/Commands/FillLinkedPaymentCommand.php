<?php

namespace App\Console\Commands;

use App\Models\Shipment;
use App\Models\Tenant;
use App\Shipping\Carriers\CarrierException;
use App\Shipping\CourierChoice;
use App\Shipping\Shipments\LinkPayment;
use App\Shipping\Shipments\Shipments;
use App\Support\CurrentTenant;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Parcels linked by hand before their way of paying was kept (no request.payment_source) all say "Transfer". This
 * fills in the way of paying, COD total and, when the provider's order says so, the courier: from Everpro's order
 * list (by order number or tracking number), else the lead. Only the parcel changes: no message to anyone, no
 * stage, no event to Meta, the lead stays as it is. Rows with no source are left alone and listed.
 * A dry run unless --apply.
 */
#[Signature('shipping:fill-linked-payment {--tenant= : Hanya agensi ini (id)} {--apply : Simpan perubahan; tanpa ini hanya menampilkan} {--pages=20 : Halaman daftar order Everpro yang dibaca (50 order per halaman)}')]
#[Description('Isi ulang cara bayar (COD/transfer), total COD dan kurir resi yang dihubungkan manual')]
class FillLinkedPaymentCommand extends Command
{
    public function handle(CurrentTenant $current): int
    {
        $apply = (bool) $this->option('apply');
        $pages = max(1, (int) $this->option('pages'));
        $unfilled = fn ($q) => $q->where('source', Shipment::MANUAL)->whereNull('request->payment_source');
        $tenants = Shipment::query()->withoutGlobalScopes()->where($unfilled)
            ->when($this->option('tenant'), fn ($q, $id) => $q->where('tenant_id', (int) $id))->distinct()->pluck('tenant_id');
        $totals = ['changed' => 0, 'same' => 0, 'skipped' => 0];

        foreach (Tenant::query()->whereKey($tenants)->orderBy('id')->get() as $tenant) {
            $current->run($tenant, function () use ($tenant, $apply, $pages, $unfilled, &$totals) {
                $service = app(Shipments::class);
                $this->line("Agensi #{$tenant->id} {$tenant->name}:");

                foreach (Shipment::query()->where($unfilled)->with('lead')->orderBy('id')->get() as $shipment) {
                    try {
                        $known = $service->linkedPaymentFor($shipment, $pages);
                    } catch (CarrierException $e) {
                        $known = ['reason' => 'daftar order Everpro tidak bisa dibaca ('.$e->getMessage().')'];
                    }

                    $was = LinkPayment::label((bool) $shipment->is_cod, $shipment->cod_amount);

                    if (isset($known['reason'])) {
                        $this->line("  #{$shipment->id} {$shipment->awb}: dilewati, {$known['reason']} (tetap {$was}).");
                        $totals['skipped']++;

                        continue;
                    }

                    // The courier only when Everpro names another brand ("JNE Reguler" for "JNE" is the same one).
                    $courier = $known['courier'] !== null && CourierChoice::brand($known['courier']) !== CourierChoice::brand($shipment->courier) ? $known['courier'] : null;
                    $oldCourier = $shipment->courier;
                    $now = LinkPayment::label($known['cod'], $known['total']);
                    $same = $now === $was && $courier === null;
                    $warn = ($brand = LinkPayment::awbBrand((string) $shipment->awb)) !== null && $courier === null
                        && CourierChoice::brand($shipment->courier) !== $brand ? " Periksa kurir: resi ini biasanya {$brand}, tercatat {$shipment->courier}." : '';
                    $this->line("  #{$shipment->id} {$shipment->awb}: ".($same ? "tetap {$was}" : "{$was} → {$now}").($courier !== null ? ", kurir {$shipment->courier} → {$courier}" : '')
                        .' ('.LinkPayment::SOURCES[$known['source']].').'.$warn);
                    $totals[$same ? 'same' : 'changed']++;

                    if (! $apply) {
                        continue;
                    }

                    $shipment->forceFill(['is_cod' => $known['cod'], 'cod_amount' => $known['total']] + ($courier !== null ? ['courier' => $courier] : [])
                        + ['request' => ['payment_source' => $known['source'], 'payment_filled_at' => now()->toIso8601String()] + (array) $shipment->request])->save();

                    if (! $same) {
                        $shipment->lead?->activities()->create(['type' => 'note', 'body' => 'Data kiriman resi '.$shipment->awb.' diisi ulang dari '.LinkPayment::SOURCES[$known['source']].': '
                            .$was.' → '.$now.($courier !== null ? ', kurir '.$oldCourier.' → '.$courier : '').'. Tanpa pesan ke pembeli.']);
                    }
                }
            });
        }

        // Counts only.
        Log::info('Linked parcels payment filled', $totals + ['apply' => $apply]);
        $this->info(($apply ? 'Disimpan' : 'Mode periksa, tidak ada yang diubah (tambahkan --apply untuk menyimpan)')
            .": {$totals['changed']} diubah, {$totals['same']} sudah benar, {$totals['skipped']} dilewati tanpa sumber.");

        return self::SUCCESS;
    }
}
