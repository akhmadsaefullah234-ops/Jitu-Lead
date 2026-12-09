@extends('store.layout')
@section('content')
    @include('store.affiliate.style')
    @php $tiers = $settings->tiers(); $name = $brand->brand().' Partner'; $max = collect($products)->max('commission'); @endphp
    <div class="aff">
        <section class="aff-hero">
            <h1>{{ $name }}: bagikan tautan, dapat komisi tiap paket diterima</h1>
            <p>Gratis, tanpa wajib beli. Cocok untuk pemain badminton, admin komunitas, reseller kecil, dan kreator konten.
                @if ($max) Komisi sampai {{ $rupiah($max + (end($tiers)['extra'] ?? 0)) }} per paket.@endif</p>
            <a class="btn" href="/afiliasi/gabung">Gabung gratis</a>
        </section>

        <section class="box">
            <h2>Cara kerjanya</h2>
            <ol class="aff-steps">
                <li><b>Daftar</b> dengan nomor WhatsApp (kode masuk dikirim lewat WhatsApp), isi nama panggilan dan rekening.</li>
                <li><b>Bagikan</b> tautan atau kode QR Anda ke teman, grup, atau media sosial.@if ($settings->buyerDiscount() > 0) Pembeli lewat tautan Anda dapat potongan {{ $rupiah($settings->buyerDiscount()) }}.@endif</li>
                <li><b>Terima komisi</b> setelah paket diterima pembeli dan lewat masa retur {{ $settings->holdDays() }} hari. Dibayar tiap {{ $settings->payoutDay() }}.</li>
            </ol>
        </section>

        <section class="box">
            <h2>Komisi per paket diterima</h2>
            <table class="t">
                <thead><tr><th>Produk</th><th class="n">Komisi</th></tr></thead>
                <tbody>
                @forelse ($products as $p)
                    <tr><td><a href="/produk/{{ $p['slug'] }}">{{ $p['name'] }}</a></td><td class="n"><b>{{ $rupiah($p['commission']) }}</b></td></tr>
                @empty
                    <tr><td colspan="2" class="muted">Daftar produk segera diumumkan.</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>

        <section class="box">
            <h2>Naik tingkat tiap bulan</h2>
            <p class="muted" style="font-size:14px;margin-top:0">Tingkat dihitung dari jumlah paket diterima dalam satu bulan kalender dan berlaku untuk semua paket bulan itu. Bulan berikutnya mulai lagi; komisi yang sudah sah tidak berkurang.</p>
            <table class="t">
                <thead><tr><th>Tingkat</th><th>Paket diterima / bulan</th><th class="n">Tambahan per paket</th></tr></thead>
                <tbody>
                @foreach ($tiers as $i => $t)
                    <tr><td><b>{{ $t['name'] }}</b></td><td>{{ $t['min'] }}{{ isset($tiers[$i + 1]) ? '–'.($tiers[$i + 1]['min'] - 1) : '+' }}</td><td class="n">+{{ $rupiah($t['extra']) }}</td></tr>
                @endforeach
                </tbody>
            </table>
            @if ($settings->firstSaleBonus() > 0 || $settings->monthlyBonusAmount() > 0)
                <h3 style="margin:14px 0 6px;font-size:16px">Bonus</h3>
                <ul style="margin:0;padding-left:20px;font-size:14px">
                    @if ($settings->firstSaleBonus() > 0)<li>Penjualan pertama yang sah: +{{ $rupiah($settings->firstSaleBonus()) }}</li>@endif
                    @if ($settings->monthlyBonusAmount() > 0)<li>{{ $settings->monthlyBonusPackages() }} paket diterima dalam satu bulan: +{{ $rupiah($settings->monthlyBonusAmount()) }} (sekali per bulan)</li>@endif
                    @if ($settings->sampleAfter() > 0)<li>Satu paket contoh gratis setelah {{ $settings->sampleAfter() }} penjualan diterima</li>@endif
                </ul>
            @endif
        </section>

        <section class="box">
            <h2>Yang Anda dapat</h2>
            <ul style="margin:0;padding-left:20px;font-size:14px;line-height:1.7">
                <li>Tautan dan kode unik per produk, tautan pendek, dan kode QR</li>
                <li>Foto produk resmi dan contoh caption siap pakai</li>
                <li>Dasbor: klik, pesanan, paket diterima, komisi menunggu / sah / dibayar, tingkat bulan ini</li>
                <li>Pembayaran tiap {{ $settings->payoutDay() }} untuk komisi sah minimal {{ $rupiah($settings->minPayout()) }}; sisanya terbawa ke minggu berikutnya</li>
            </ul>
        </section>

        @if ($leaders !== [])
            <section class="box">
                <h2>Peringkat bulan ini</h2>
                <table class="t">
                    <thead><tr><th>#</th><th>Nama panggilan</th><th class="n">Paket diterima</th></tr></thead>
                    <tbody>@foreach ($leaders as $l)<tr><td>{{ $l['rank'] }}</td><td>{{ $l['nickname'] }}</td><td class="n">{{ $l['packages'] }}</td></tr>@endforeach</tbody>
                </table>
            </section>
        @endif

        <section style="display:grid;gap:8px">
            <h2 style="margin:6px 0 0">Tanya jawab</h2>
            <details class="faq"><summary>Apakah ada biaya atau wajib beli?</summary><p>Tidak. Gabung gratis dan tidak ada kewajiban membeli.</p></details>
            <details class="faq"><summary>Kapan komisi saya sah?</summary><p>Setelah paket diterima pembeli dan lewat {{ $settings->holdDays() }} hari tanpa retur. Pesanan batal, paket gagal antar, atau retur tidak mendapat komisi.</p></details>
            <details class="faq"><summary>Bagaimana pesanan dihitung milik saya?</summary><p>Tautan afiliasi terakhir yang dibuka pembeli dalam {{ \App\Store\Affiliates\ProgramSettings::attributionDays() }} hari yang dihitung.</p></details>
            <details class="faq"><summary>Boleh beli lewat tautan sendiri?</summary><p>Tidak. Pesanan dengan nomor, alamat, atau perangkat yang sama dengan Anda tidak mendapat komisi.</p></details>
            <details class="faq"><summary>Boleh pasang iklan?</summary><p>Boleh beriklan atas nama Anda sendiri, tetapi tidak boleh memakai nama merek {{ $brand->brand() }} sebagai kata kunci iklan berbayar, membuat iklan merek, atau berpura-pura sebagai toko resmi.</p></details>
            <details class="faq"><summary>Bagaimana kalau mau berhenti?</summary><p>Bisa kapan saja dari dasbor. Komisi yang sudah sah tetap dibayar.</p></details>
        </section>

        <p style="text-align:center;margin:6px 0 0"><a class="btn" href="/afiliasi/gabung">Gabung gratis</a></p>
        <p class="muted" style="text-align:center;font-size:13px;margin:0">Dengan bergabung Anda menyetujui <a href="/afiliasi/syarat">syarat program afiliasi</a>.</p>
    </div>
@endsection
