@extends('store.layout', ['noindex' => true])
@section('content')
    @include('store.affiliate.style')
    @php
        $s = $stats;
        $tierProgress = $s['next'] ? min(100, (int) round(($s['month_packages'] - $s['tier']['min']) / max(1, $s['next']['min'] - $s['tier']['min']) * 100)) : 100;
        $statusPill = ['active' => 'ok', 'pending' => 'wait', 'suspended' => 'bad', 'stopped' => 'bad'][$affiliate->status] ?? 'wait';
    @endphp
    <div class="aff">
        <div class="row" style="justify-content:space-between;flex-wrap:wrap;gap:6px">
            <h1 style="margin:4px 0 0">Halo, {{ $affiliate->nickname }}</h1>
            <span class="pill {{ $statusPill }}">{{ \App\Models\Affiliate::STATUSES[$affiliate->status] ?? $affiliate->status }}</span>
        </div>
        @if ($notice)<div class="note ok">{{ $notice }}</div>@endif
        @if ($affiliate->status === 'pending')<div class="note info">Pendaftaran Anda sedang ditinjau admin {{ $brand->brand() }}. Tautan mulai menghitung setelah disetujui.</div>@endif
        @if ($affiliate->status === 'suspended')<div class="note bad">Akun afiliasi Anda ditangguhkan. Tautan tidak dihitung. Hubungi {{ $brand->brand() }} lewat WhatsApp untuk penjelasan.</div>@endif
        @if ($affiliate->status === 'stopped')<div class="note info">Anda sudah berhenti dari program. Tautan tidak dihitung lagi; komisi yang sudah sah tetap dibayar.</div>@endif

        <section class="box">
            <h2>Tautan Anda</h2>
            <p class="muted" style="font-size:13px;margin:0">Kode: <b style="color:var(--ink);letter-spacing:.05em">{{ $affiliate->code }}</b>@if ($settings->buyerDiscount() > 0) · pembeli lewat tautan ini dapat potongan {{ $rupiah($settings->buyerDiscount()) }}@endif</p>
            <label class="l" for="l-short">Tautan pendek</label>
            <div class="copy"><input class="f" id="l-short" value="{{ $short }}" readonly><button class="btn" type="button" data-copy="#l-short">Salin</button><a class="btn wa" href="https://wa.me/?text={{ rawurlencode($short) }}" rel="noopener">Bagikan</a></div>
            <label class="l" for="l-home">Tautan toko</label>
            <div class="copy"><input class="f" id="l-home" value="{{ $home }}" readonly><button class="btn" type="button" data-copy="#l-home">Salin</button></div>
            @foreach ($products as $i => $p)
                <label class="l" for="l-p{{ $i }}">{{ $p['name'] }} <span class="muted" style="font-weight:400">· komisi {{ $rupiah($p['commission']) }}/paket</span></label>
                <div class="copy"><input class="f" id="l-p{{ $i }}" value="{{ $p['link'] }}" readonly><button class="btn" type="button" data-copy="#l-p{{ $i }}">Salin</button></div>
            @endforeach
        </section>

        <div class="stats">
            <div class="stat"><small>Klik tautan</small><b>{{ number_format($s['clicks'], 0, ',', '.') }}</b></div>
            <div class="stat"><small>Pesanan</small><b>{{ number_format($s['orders'], 0, ',', '.') }}</b></div>
            <div class="stat"><small>Paket diterima</small><b>{{ number_format($s['delivered'], 0, ',', '.') }}</b></div>
            <div class="stat"><small>Komisi menunggu</small><b>{{ $rupiah($s['pending']) }}</b></div>
            <div class="stat"><small>Komisi sah (belum dibayar)</small><b>{{ $rupiah($s['approved']) }}</b></div>
            <div class="stat"><small>Sudah dibayar</small><b>{{ $rupiah($s['paid']) }}</b></div>
        </div>

        <section class="box">
            <div class="row" style="justify-content:space-between"><h2>Tingkat bulan ini</h2><span class="pill main">{{ $s['tier']['name'] }}</span></div>
            <p style="margin:6px 0 0;font-size:14px">{{ $s['month_packages'] }} paket diterima bulan ini · tambahan +{{ $rupiah($s['tier']['extra']) }}/paket</p>
            <div class="bar-p" role="progressbar" aria-valuenow="{{ $tierProgress }}" aria-valuemin="0" aria-valuemax="100"><i style="width:{{ $tierProgress }}%"></i></div>
            <p class="muted" style="font-size:13px;margin:0">{{ $s['next'] ? 'Kurang '.$s['to_next'].' paket lagi menuju '.$s['next']['name'].' (+'.$rupiah($s['next']['extra']).'/paket untuk semua paket bulan ini).' : 'Anda di tingkat tertinggi. Pertahankan!' }}</p>
            <p class="muted" style="font-size:13px;margin:6px 0 0">Komisi sah dibayar tiap {{ $settings->payoutDay() }} bila minimal {{ $rupiah($settings->minPayout()) }}. Masa tahan retur {{ $settings->holdDays() }} hari setelah paket diterima.</p>
        </section>

        <section class="box">
            <h2>Perlengkapan</h2>
            <div class="row" style="align-items:flex-start;flex-wrap:wrap">
                <img src="{{ $qr }}" alt="Kode QR tautan {{ $affiliate->code }}" width="140" height="140" style="border:1px solid var(--line);border-radius:10px">
                <div style="flex:1;min-width:200px;font-size:14px">
                    <p style="margin-top:0">Kode QR tautan pendek Anda. Tekan lama untuk menyimpan, lalu pasang di story, poster, atau tas.</p>
                    <a class="btn line" href="{{ $qr }}" download="qr-{{ $affiliate->code }}.svg">Unduh kode QR</a>
                </div>
            </div>
            @if (collect($products)->contains(fn ($p) => filled($p['image'])))
                <h3 style="margin:14px 0 6px;font-size:16px">Foto produk resmi</h3>
                <div class="kit">@foreach ($products as $p)@if ($p['image'])<a href="{{ $p['image'] }}" target="_blank" rel="noopener" download><img src="{{ $p['thumb'] ?? $p['image'] }}" alt="{{ $p['name'] }}" loading="lazy"><span>{{ $p['name'] }}</span></a>@endif @endforeach</div>
            @endif
            @foreach ($settings->captions() as $i => $caption)
                @php $text = str_replace('{link}', $short, $caption); @endphp
                @if ($i === 0)<h3 style="margin:14px 0 0;font-size:16px">Contoh caption</h3>@endif
                <div class="cap" id="cap{{ $i }}">{{ $text }}</div>
                <button class="btn line" type="button" data-copy-text="#cap{{ $i }}">Salin caption</button>
            @endforeach
            @if ($settings->sampleAfter() > 0)
                <p class="muted" style="font-size:13px;margin:14px 0 0">
                    @if ($affiliate->sample_sent_at) Paket contoh gratis sudah dikirim. Terima kasih!
                    @elseif ($s['sample_due']) Selamat, Anda berhak satu paket contoh gratis. Admin {{ $brand->brand() }} akan menghubungi Anda lewat WhatsApp.
                    @else Paket contoh gratis setelah {{ $settings->sampleAfter() }} penjualan diterima ({{ min($s['earned_orders'], $settings->sampleAfter()) }}/{{ $settings->sampleAfter() }}).
                    @endif
                </p>
            @endif
        </section>

        <section class="box">
            <h2>Riwayat pembayaran</h2>
            @if ($payouts->isEmpty())
                <p class="muted" style="font-size:14px;margin:6px 0 0">Belum ada pembayaran.</p>
            @else
                <table class="t"><thead><tr><th>Tanggal</th><th class="n">Jumlah</th></tr></thead><tbody>
                    @foreach ($payouts as $p)<tr><td>{{ $p->paid_on->translatedFormat('j M Y') }}</td><td class="n">{{ $rupiah($p->amount) }}</td></tr>@endforeach
                </tbody></table>
            @endif
            <p class="muted" style="font-size:13px;margin:8px 0 0">Dibayar ke: {{ $affiliate->maskedPayout() }}. Untuk mengganti rekening, hubungi {{ $brand->brand() }} lewat WhatsApp.</p>
        </section>

        @if ($leaders !== [])
            <section class="box">
                <h2>Peringkat bulan ini</h2>
                <table class="t"><thead><tr><th>#</th><th>Nama panggilan</th><th class="n">Paket</th></tr></thead><tbody>
                    @foreach ($leaders as $l)<tr @if ($l['nickname'] === $affiliate->nickname) style="font-weight:700" @endif><td>{{ $l['rank'] }}</td><td>{{ $l['nickname'] }}</td><td class="n">{{ $l['packages'] }}</td></tr>@endforeach
                </tbody></table>
            </section>
        @endif

        <details class="faq">
            <summary>Panduan singkat</summary>
            <p>1. Salin tautan pendek atau tautan produk di atas, lalu bagikan di grup WhatsApp, story, bio, atau komunitas badminton Anda.<br>
                2. Pakai foto resmi dan contoh caption; ceritakan pengalaman Anda sendiri dengan produknya.<br>
                3. Pesanan lewat tautan Anda muncul di "Pesanan". Komisi menunggu sampai paket diterima dan lewat masa retur, lalu sah.<br>
                4. Komisi sah dibayar tiap {{ $settings->payoutDay() }} ke rekening Anda.<br>
                5. Jangan beli lewat tautan sendiri dan jangan pakai nama merek di iklan berbayar; pesanan seperti itu tidak dihitung.</p>
        </details>

        @if ($affiliate->status !== 'stopped')
            <form method="post" action="/afiliasi/berhenti" onsubmit="return confirm('Berhenti dari program afiliasi? Tautan Anda tidak dihitung lagi.')" style="text-align:right">
                <button class="linkbtn" type="submit" style="color:var(--bad);font-size:14px">Berhenti dari program</button>
            </form>
        @endif
    </div>
    <script>
        document.querySelectorAll('[data-copy],[data-copy-text]').forEach(function (b) {
            b.addEventListener('click', function () {
                var el = document.querySelector(b.dataset.copy || b.dataset.copyText); var text = el.value !== undefined ? el.value : el.textContent;
                (navigator.clipboard ? navigator.clipboard.writeText(text) : Promise.reject()).catch(function () { if (el.select) { el.select(); document.execCommand('copy'); } });
                var t = b.textContent; b.textContent = 'Tersalin'; setTimeout(function () { b.textContent = t; }, 1500);
            });
        });
    </script>
@endsection
