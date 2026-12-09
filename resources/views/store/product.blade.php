@extends('store.layout', ['description' => $product['description'] ?: $product['promo'], 'noBottomNav' => true, 'bodyClass' => 'has-bar', 'chatText' => 'Halo '.$brand->brand().', saya mau tanya tentang produk "'.$product['name'].'".'])
@push('head')
    @if ($product['images'] !== [])<meta property="og:image" content="{{ $product['images'][0]['url'] }}">@endif
    <meta property="og:title" content="{{ $product['name'] }}">
@endpush
@section('content')
    @php
        $showCount = $brand->showsStockCount();
        $off = $product['compare'] ? (int) round(100 - $product['price'] * 100 / $product['compare']) : 0;
        $wa = $brand->whatsapp();
        $ask = $wa !== '' ? 'https://wa.me/'.$wa.'?text='.rawurlencode('Halo '.$brand->brand().', saya mau tanya tentang produk "'.$product['name'].'".') : null;
        $images = $product['images'];
    @endphp
    <style>
        .pd { display: grid; gap: 12px; }
        .gal-wrap { background: #fff; border-radius: var(--r); overflow: hidden; position: relative; }
        .gal { display: flex; overflow-x: auto; scroll-snap-type: x mandatory; scrollbar-width: none; }
        .gal::-webkit-scrollbar { display: none; }
        .gal .ph { flex: none; width: 100%; aspect-ratio: 1 / 1; scroll-snap-align: center; position: relative; background: #f1f5f9; }
        .gal img { width: 100%; height: auto; aspect-ratio: 1 / 1; object-fit: contain; position: relative; }
        .gal-n { position: absolute; right: 10px; bottom: 10px; background: rgba(17,24,39,.7); color: #fff; font-size: 12px; border-radius: 999px; padding: 2px 10px; }
        .dots { position: absolute; left: 0; right: 0; bottom: 12px; display: flex; justify-content: center; gap: 5px; pointer-events: none; }
        .dots i { width: 6px; height: 6px; border-radius: 999px; background: rgba(17,24,39,.25); transition: width .2s; }
        .dots i.on { width: 16px; background: var(--p); }
        .thumbs { display: flex; gap: 8px; overflow-x: auto; padding: 8px; scrollbar-width: none; }
        .thumbs button { flex: none; width: 56px; height: 56px; padding: 0; border: 2px solid transparent; border-radius: 8px; overflow: hidden; background: #f1f5f9; cursor: pointer; }
        .thumbs button.on { border-color: var(--p); }
        .thumbs img { width: 100%; height: 100%; object-fit: contain; }
        .pbox h1 { font-size: 18px; margin: 0 0 8px; overflow-wrap: anywhere; }
        .pprice { display: flex; flex-wrap: wrap; align-items: baseline; gap: 6px 8px; }
        .pprice .price { font-size: 26px; color: var(--a); }
        .opts { margin-top: 4px; }
        .vs { display: flex; flex-wrap: wrap; gap: 8px; }
        .vs label { position: relative; border: 1px solid #d1d5db; border-radius: 8px; padding: 8px 14px; cursor: pointer; background: #fff; font-size: 14px; min-height: 40px; display: inline-flex; align-items: center; }
        .vs input { position: absolute; opacity: 0; pointer-events: none; }
        .vs label:has(input:checked) { border-color: var(--p); box-shadow: 0 0 0 1px var(--p); color: var(--p); font-weight: 600; background: color-mix(in srgb, var(--p) 6%, #fff); }
        .vs label:has(input:focus-visible) { outline: 2px solid var(--p); outline-offset: 2px; }
        .vs label.out { color: #9ca3af; background: #f9fafb; border-style: dashed; cursor: not-allowed; }
        .vs label.out small { margin-left: 6px; font-size: 11px; }
        .facts { display: grid; gap: 0; }
        .fact { display: flex; gap: 12px; padding: 10px 0; border-bottom: 1px solid var(--line); font-size: 14px; }
        .fact:last-child { border-bottom: 0; }
        .fact svg { color: var(--p); margin-top: 1px; }
        .fact b { display: block; font-size: 13px; }
        .fact div div { color: var(--muted); font-size: 13px; }
        .fact a { color: var(--p); }
        .specs { width: 100%; border-collapse: collapse; font-size: 14px; }
        .specs td { padding: 7px 0; border-bottom: 1px solid var(--line); vertical-align: top; }
        .specs td:first-child { color: var(--muted); width: 40%; padding-right: 12px; }
        .revs { display: grid; grid-auto-flow: column; grid-auto-columns: 78%; gap: 8px; align-items: start; overflow-x: auto; scrollbar-width: none; }
        .rev { background: #fff; border-radius: var(--r); padding: 12px; display: flex; flex-direction: column; gap: 8px; }
        .rev .media { aspect-ratio: 1 / 1; background: #f1f5f9; border-radius: 8px; overflow: hidden; position: relative; }
        .rev .media img, .rev .media video { width: 100%; height: 100%; object-fit: contain; }
        .rev blockquote { margin: 0; font-size: 14px; white-space: pre-line; overflow-wrap: anywhere; }
        .rev .who { font-size: 12px; color: var(--muted); margin-top: auto; }
        .toast { position: fixed; left: 50%; bottom: calc(90px + env(safe-area-inset-bottom)); transform: translateX(-50%); background: rgba(17,24,39,.92); color: #fff; padding: 10px 16px; border-radius: 10px; font-size: 14px; z-index: 50; display: flex; gap: 12px; align-items: center; white-space: nowrap; }
        .toast a { color: #fff; font-weight: 700; }
        .buybar .ask { width: 48px; min-width: 48px; padding: 0; flex: none; }
        .buybar .btn:not(.ask) { flex: 1; }
        @media (min-width: 720px) { .revs { grid-auto-columns: 32%; } }
        @media (min-width: 960px) {
            .pd { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 20px; align-items: start; }
            .pd-gal { position: sticky; top: 90px; }
            .pbox h1 { font-size: 22px; }
            .revs { grid-auto-flow: row; grid-template-columns: repeat(4, minmax(0, 1fr)); }
            .toast { bottom: 24px; }
        }
    </style>

    <p class="crumb muted"><a href="/">Beranda</a> ›
        @if ($product['category'])<a href="/kategori/{{ $product['category_slug'] }}">{{ $product['category'] }}</a> ›@endif
        {{ $product['name'] }}</p>

    <div class="pd">
        <div class="pd-gal">
            <div class="gal-wrap">
                @if ($images === [])
                    <div class="gal"><div class="ph"><span class="none" aria-hidden="true"><svg class="i" viewBox="0 0 24 24"><rect x="3.5" y="4.5" width="17" height="15" rx="2"/><circle cx="9" cy="10" r="1.8"/><path d="m4 18 5.5-5 4 3.5 2.5-2 4 3.5"/></svg></span></div></div>
                @else
                    <div class="gal" data-gal>
                        @foreach ($images as $i => $img)
                            <div class="ph load"><img src="{{ $img['url'] }}" srcset="{{ $img['thumb'] }} 480w, {{ $img['url'] }} 1200w" sizes="(min-width:960px) 560px, 100vw" alt="{{ $img['alt'] }}" width="1200" height="1200" @if ($i > 0) loading="lazy" @else fetchpriority="high" @endif decoding="async"></div>
                        @endforeach
                    </div>
                    @if (count($images) > 1)
                        <div class="dots" aria-hidden="true">@foreach ($images as $i => $img)<i class="{{ $i === 0 ? 'on' : '' }}"></i>@endforeach</div>
                        <span class="gal-n" data-gal-n>1/{{ count($images) }}</span>
                    @endif
                @endif
            </div>
            @if (count($images) > 1)
                <div class="thumbs" data-thumbs>
                    @foreach ($images as $i => $img)
                        <button type="button" class="{{ $i === 0 ? 'on' : '' }}" data-to="{{ $i }}" aria-label="Foto {{ $i + 1 }}"><img src="{{ $img['thumb'] }}" alt="" loading="lazy" width="56" height="56"></button>
                    @endforeach
                </div>
            @endif
        </div>

        <div style="display:grid;gap:12px;min-width:0">
            <div class="box pbox">
                <h1>{{ $product['name'] }}</h1>
                <div class="pprice">
                    <span class="price" data-price>{{ $rupiah($product['price']) }}</span>
                    <span class="was" data-was @if (! $product['compare']) hidden @endif>{{ $product['compare'] ? $rupiah($product['compare']) : '' }}</span>
                    <span class="off" data-off @if ($off < 1) hidden @endif>{{ $off >= 1 ? '-'.$off.'%' : '' }}</span>
                </div>
                @if ($product['promo'])<p style="margin:8px 0 0;color:var(--a);font-weight:600;font-size:14px">{{ $product['promo'] }}</p>@endif
                <div class="st" data-stock style="margin-top:6px"></div>

                <div class="opts">
                    @if ($product['variants'] !== [])
                        <label class="l">Pilih varian <span class="muted" style="font-weight:400" data-vname></span></label>
                        <div class="vs" role="radiogroup" aria-label="Varian">
                            @foreach ($product['variants'] as $v)
                                <label class="{{ $v['state'] === 'out' ? 'out' : '' }}"><input type="radio" name="v" value="{{ $v['id'] }}" @disabled($v['state'] === 'out')><span>{{ $v['name'] }}</span>@if ($v['state'] === 'out')<small>Habis</small>@endif</label>
                            @endforeach
                        </div>
                    @endif

                    <label class="l">Jumlah</label>
                    <div class="qty"><button type="button" data-q="-1" aria-label="Kurangi">−</button><input type="number" min="1" max="99" value="1" inputmode="numeric" data-qty aria-label="Jumlah"><button type="button" data-q="1" aria-label="Tambah">+</button></div>
                    <div class="err" data-msg role="alert"></div>
                </div>

                <div class="buybar">
                    @if ($ask)<a class="btn line ask" href="{{ $ask }}" rel="noopener" aria-label="Tanya lewat WhatsApp" title="Tanya lewat WhatsApp"><svg class="i" viewBox="0 0 24 24" aria-hidden="true" style="color:#16a34a"><path d="M20 11.5a8 8 0 0 1-11.6 7.1L4 20l1.4-4.2A8 8 0 1 1 20 11.5z"/></svg></a>@endif
                    <button class="btn ghost" type="button" data-add>+ Keranjang</button>
                    <button class="btn alt" type="button" data-buy>Beli sekarang</button>
                </div>
                @if ($ask)<p style="margin:12px 0 0"><a href="{{ $ask }}" rel="noopener" style="color:#15803d;font-weight:600;font-size:14px;text-decoration:none">Tanya produk ini lewat WhatsApp ›</a></p>@endif
            </div>

            <div class="box facts">
                <div class="fact"><svg class="i" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h11v10H3z"/><path d="M14 9h4l3 3.5V16h-7"/><circle cx="7" cy="17.5" r="1.8"/><circle cx="17.5" cy="17.5" r="1.8"/></svg>
                    <div><b>Pengiriman</b>
                        @forelse ($product['ship_promos'] as $promo)<div style="color:#166534">{{ $promo }}</div>@empty<div>Ongkir dihitung otomatis dari alamat saat checkout.</div>@endforelse
                    </div></div>
                <div class="fact"><svg class="i" viewBox="0 0 24 24" aria-hidden="true"><rect x="2.5" y="6" width="19" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/></svg>
                    <div><b>Pembayaran</b><div>{{ \Illuminate\Support\Str::ucfirst(implode(' atau ', array_map(fn ($p) => $p === 'cod' ? 'COD (bayar di tempat)' : 'transfer bank', $payments))) }}</div></div></div>
                <div class="fact"><svg class="i" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 12a8 8 0 1 0 2.3-5.6"/><path d="M4 4v4h4"/></svg>
                    <div><b>Pengembalian</b><div><a href="/pengembalian">Lihat ketentuan pengembalian</a></div></div></div>
            </div>
        </div>
    </div>

    @if ($product['description'] || $product['details'] !== [])
        <section class="box sec">
            @if ($product['description'])<h2 style="margin-bottom:8px">Deskripsi</h2><div class="rich" style="white-space:pre-line;overflow-wrap:anywhere">{{ $product['description'] }}</div>@endif
            @if ($product['details'] !== [])
                <h2 style="margin:{{ $product['description'] ? '16px' : '0' }} 0 8px">Rincian</h2>
                <table class="specs">@foreach ($product['details'] as $k => $v)<tr><td>{{ $k }}</td><td>{{ is_scalar($v) ? $v : '' }}</td></tr>@endforeach</table>
            @endif
        </section>
    @endif

    @if ($reviews['items'] !== [])
        <section class="sec" id="ulasan">
            <div class="sec-h"><h2>Ulasan pembeli <span class="muted" style="font-weight:400;font-size:14px">({{ $reviews['count'] }})</span></h2></div>
            <div class="revs">
                @foreach ($reviews['items'] as $r)
                    <figure class="rev" style="margin:0">
                        @if ($r['file'] && $r['kind'] === 'video')
                            <div class="media"><video src="{{ $r['file'] }}" controls preload="none" playsinline></video></div>
                        @elseif ($r['file'])
                            <div class="media ph load"><img src="{{ $r['file'] }}" alt="Ulasan pembeli" loading="lazy" decoding="async"></div>
                        @endif
                        @if ($r['quote'])<blockquote>“{{ $r['quote'] }}”</blockquote>@endif
                        <figcaption class="who">{{ $r['by'] }}{{ $r['variant'] ? ' · '.$r['variant'] : '' }}{{ $r['date'] ? ' · '.$r['date'] : '' }}</figcaption>
                    </figure>
                @endforeach
            </div>
        </section>
    @endif

    @if ($related !== [])
        <section class="sec">
            <div class="sec-h"><h2>Produk lainnya</h2>@if ($product['category'])<a href="/kategori/{{ $product['category_slug'] }}">Lihat semua</a>@endif</div>
            <div class="grid">@foreach ($related as $p) @include('store.partials.card') @endforeach</div>
        </section>
    @endif
    <div class="toast" data-toast hidden role="status"><span>Masuk keranjang</span><a href="/keranjang">Lihat</a></div>
@endsection
@push('scripts')
<script>
(function () {
    var P = {!! json_encode(\Illuminate\Support\Arr::only($product, ['id', 'name', 'price', 'compare', 'stock', 'state', 'variants']), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) !!};
    var showCount = @json($showCount);
    var $ = function (s) { return document.querySelector(s); };
    var qty = $('[data-qty]'), msg = $('[data-msg]');
    function current() { var r = document.querySelector('input[name=v]:checked'); return r ? P.variants.find(function (v) { return String(v.id) === r.value; }) : null; }
    function stockText(state, n) { if (state === 'out') return ['out', 'Stok habis']; if (state === 'low') return ['low', showCount && n !== null ? 'Sisa ' + n : 'Stok menipis']; if (state === 'ok') return ['ok', 'Tersedia']; return ['ok', 'Tersedia']; }
    function paint() {
        var v = current(), price = v ? v.price : P.price, was = v ? v.compare : P.compare, st = v ? stockText(v.state, v.stock) : (P.variants.length ? ['', ''] : stockText(P.state, P.stock));
        $('[data-price]').textContent = Toko.rupiah(price);
        var w = $('[data-was]'); w.hidden = !was; w.textContent = was ? Toko.rupiah(was) : '';
        var o = $('[data-off]'), pct = was ? Math.round(100 - price * 100 / was) : 0; o.hidden = pct < 1; o.textContent = pct >= 1 ? '-' + pct + '%' : '';
        var vn = $('[data-vname]'); if (vn) { vn.textContent = v ? '· ' + v.name : ''; }
        var s = $('[data-stock]'); s.className = 'st ' + st[0]; s.textContent = st[1];
        var out = v ? v.state === 'out' : (!P.variants.length && P.state === 'out');
        document.querySelectorAll('[data-add],[data-buy]').forEach(function (b) { b.disabled = out || (P.variants.length && P.variants.every(function (x) { return x.state === 'out'; })); });
    }
    document.querySelectorAll('input[name=v]').forEach(function (r) { r.addEventListener('change', function () { msg.textContent = ''; paint(); }); });
    document.querySelectorAll('[data-q]').forEach(function (b) { b.addEventListener('click', function () { qty.value = Math.max(1, Math.min(99, (parseInt(qty.value, 10) || 1) + parseInt(b.dataset.q, 10))); }); });
    function put() {
        var v = current(), q = Math.max(1, Math.min(99, parseInt(qty.value, 10) || 1));
        if (P.variants.length && !v) { msg.textContent = 'Pilih varian dulu.'; document.querySelector('.vs').scrollIntoView({ behavior: 'smooth', block: 'center' }); return false; }
        var max = v ? v.stock : P.stock;
        if (max !== null && max !== undefined && q > max) { msg.textContent = max > 0 ? 'Stok tinggal ' + max + '.' : 'Stok habis.'; return false; }
        Toko.add(P.id, v ? v.id : null, q);
        Toko.px('AddToCart', { content_ids: [String(P.id)], content_type: 'product', value: (v ? v.price : P.price) * q, currency: 'IDR' });
        return true;
    }
    var toast = $('[data-toast]'), tt = null;
    $('[data-add]').addEventListener('click', function () { if (put()) { toast.hidden = false; clearTimeout(tt); tt = setTimeout(function () { toast.hidden = true; }, 2500); } });
    $('[data-buy]').addEventListener('click', function () { if (put()) { location.href = '/checkout'; } });
    // Gallery: dots, counter and thumbnails follow the swipe; a thumbnail scrolls to its photo.
    var gal = $('[data-gal]');
    if (gal) {
        var dots = document.querySelectorAll('.dots i'), thumbs = document.querySelectorAll('[data-thumbs] button'), n = $('[data-gal-n]');
        gal.addEventListener('scroll', function () {
            var i = Math.round(gal.scrollLeft / gal.clientWidth);
            dots.forEach(function (d, k) { d.classList.toggle('on', k === i); });
            thumbs.forEach(function (t, k) { t.classList.toggle('on', k === i); });
            if (n) { n.textContent = (i + 1) + '/' + gal.children.length; }
        }, { passive: true });
        thumbs.forEach(function (t) { t.addEventListener('click', function () { gal.scrollTo({ left: gal.clientWidth * +t.dataset.to, behavior: 'smooth' }); }); });
    }
    paint();
    Toko.px('ViewContent', { content_ids: [String(P.id)], content_type: 'product', content_name: P.name, value: P.price, currency: 'IDR' });
})();
</script>
@endpush
