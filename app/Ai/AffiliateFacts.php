<?php

namespace App\Ai;

use App\Models\AffiliateProgram;
use App\Store\Catalog;

/**
 * What the shop AI may say about the store's affiliate programme (Prompt AY): only the numbers the owner saved, and
 * only while the programme is on. Anything else about it (special deals, other terms, payment problems, a buyer
 * asking about an affiliate's order) goes to CS. Nothing about any affiliate or their commission is ever given.
 */
final class AffiliateFacts
{
    public static function instructions(): ?string
    {
        $program = AffiliateProgram::live();

        if ($program === null) {
            return null;
        }

        $s = $program->settings();
        $rp = fn (int $n) => 'Rp'.number_format($n, 0, ',', '.');
        $products = Catalog::query()->whereIn('id', array_keys($s->commissions()))->get(['id', 'name', 'slug'])
            ->map(fn ($p) => $p->name.' '.$rp($s->commissionFor($p->getKey())))->implode(', ');
        $tiers = implode(', ', array_map(fn ($t) => $t['name'].' mulai '.$t['min'].' paket/bulan +'.$rp($t['extra']).'/paket', $s->tiers()));

        return "PROGRAM AFILIASI TOKO (hanya fakta ini yang boleh disebut bila pembeli bertanya soal afiliasi, komisi, atau jadi partner):\n"
            .'- Gabung gratis di halaman /afiliasi toko online (masuk dengan nomor WhatsApp + kode). Tanpa wajib beli.'."\n"
            .'- Komisi per paket diterima: '.($products !== '' ? $products : 'belum ada produk').".\n"
            .'- Tingkat bulanan: '.$tiers.".\n"
            .($s->firstSaleBonus() > 0 ? '- Bonus penjualan pertama '.$rp($s->firstSaleBonus()).".\n" : '')
            .($s->monthlyBonusAmount() > 0 ? '- Bonus '.$s->monthlyBonusPackages().' paket diterima dalam sebulan: '.$rp($s->monthlyBonusAmount()).".\n" : '')
            .($s->buyerDiscount() > 0 ? '- Pembeli lewat tautan afiliasi dapat potongan '.$rp($s->buyerDiscount()).".\n" : '')
            .'- Komisi sah setelah paket diterima + '.$s->holdDays().' hari tanpa retur; dibayar tiap '.$s->payoutDay().' bila minimal '.$rp($s->minPayout()).".\n"
            .'Jangan menjanjikan komisi, penghasilan pasti, syarat, atau pengecualian lain. Jangan menyebut data afiliasi siapa pun. Pertanyaan afiliasi selain fakta di atas (misalnya status komisi, pembayaran, kerja sama khusus): serahkan ke admin.';
    }
}
