@extends('store.layout', ['description' => $product['description'] ?: $product['promo']])
@push('head')
    @if ($product['images'] !== [])<meta property="og:image" content="{{ $product['images'][0]['url'] }}">@endif
    <meta property="og:title" content="{{ $product['name'] }}">
@endpush
@section('content')
    @php $showCount = $brand->showsStockCount(); @endphp
    <p class="muted" style="margin:0 0 8px;font-size:13px"><a href="/">Beranda</a> ›
        @if ($product['category'])<a href="/kategori/{{ $product['category_slug'] }}">{{ $product['category'] }}</a> ›@endif
        {{ $product['name'] }}</p>
    <div style="display:grid;gap:16px" class="pd">
        <style>@media (min-width:900px){.pd{grid-template-columns:1.1fr 1fr;align-items:start}}.gal{display:flex;overflow-x:auto;scroll-snap-type:x mandatory;gap:8px;border-radius:12px}.gal img{flex:none;width:100%;height:auto;aspect-ratio:1/1;object-fit:contain;scroll-snap-align:center;border-radius:12px;background:#f1f5f9}.vs{display:flex;flex-wrap:wrap;gap:8px}.vs label{border:1px solid var(--line);border-radius:8px;padding:8px 12px;cursor:pointer;background:#fff}.vs input{position:absolute;opacity:0}.vs input:checked+span{font-weight:700}.vs label:has(input:checked){border-color:var(--p);box-shadow:0 0 0 1px var(--p)}.vs label.out{opacity:.45;text-decoration:line-through}</style>
        <div>
            @if ($product['images'] === [])
                <div style="aspect-ratio:1/1;background:#f1f5f9;border-radius:12px"></div>
            @else
                <div class="gal">
                    @foreach ($product['images'] as $i => $img)
                        <img src="{{ $img['url'] }}" srcset="{{ $img['thumb'] }} 480w, {{ $img['url'] }} 1200w" sizes="(min-width:900px) 560px, 100vw" alt="{{ $img['alt'] }}" width="1200" height="1200" @if ($i > 0) loading="lazy" @else fetchpriority="high" @endif decoding="async">
                    @endforeach
                </div>
                @if (count($product['images']) > 1)<p class="muted" style="font-size:12px;margin:6px 0 0">Geser untuk melihat {{ count($product['images']) }} foto.</p>@endif
            @endif
        </div>
        <div>
            <h1>{{ $product['name'] }}</h1>
            <div style="font-size:22px"><span class="price" data-price>{{ $rupiah($product['price']) }}</span><span class="was" data-was @if (! $product['compare']) hidden @endif>{{ $product['compare'] ? $rupiah($product['compare']) : '' }}</span></div>
            @if ($product['promo'])<p style="margin:6px 0;color:var(--a);font-weight:600">{{ $product['promo'] }}</p>@endif
            <div class="st" data-stock style="margin:6px 0 12px"></div>

            @if ($product['variants'] !== [])
                <label class="l">Pilih varian</label>
                <div class="vs" role="radiogroup">
                    @foreach ($product['variants'] as $v)
                        <label class="{{ $v['state'] === 'out' ? 'out' : '' }}"><input type="radio" name="v" value="{{ $v['id'] }}" @disabled($v['state'] === 'out')><span>{{ $v['name'] }}</span></label>
                    @endforeach
                </div>
            @endif

            <label class="l">Jumlah</label>
            <div class="qty"><button type="button" data-q="-1" aria-label="Kurangi">−</button><input type="number" min="1" max="99" value="1" inputmode="numeric" data-qty aria-label="Jumlah"><button type="button" data-q="1" aria-label="Tambah">+</button></div>
            <div class="err" data-msg role="alert"></div>

            <div class="sticky-cta">
                <button class="btn line" style="flex:1" type="button" data-add>+ Keranjang</button>
                <button class="btn alt" style="flex:1" type="button" data-buy>Beli sekarang</button>
            </div>

            @if ($product['description'])<h2>Deskripsi</h2><div class="rich" style="white-space:pre-line">{{ $product['description'] }}</div>@endif
            @if ($product['details'] !== [])
                <h2>Rincian</h2>
                <table style="width:100%;border-collapse:collapse;font-size:14px">@foreach ($product['details'] as $k => $v)<tr><td class="muted" style="padding:6px 0;border-bottom:1px solid var(--line);width:40%">{{ $k }}</td><td style="padding:6px 0;border-bottom:1px solid var(--line)">{{ is_scalar($v) ? $v : '' }}</td></tr>@endforeach</table>
            @endif
        </div>
    </div>
    @if ($related !== [])
        <h2>Produk lainnya</h2>
        <div class="grid">@foreach ($related as $p) @include('store.partials.card') @endforeach</div>
    @endif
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
        var s = $('[data-stock]'); s.className = 'st ' + st[0]; s.textContent = st[1];
        var out = v ? v.state === 'out' : (!P.variants.length && P.state === 'out');
        document.querySelectorAll('[data-add],[data-buy]').forEach(function (b) { b.disabled = out || (P.variants.length && P.variants.every(function (x) { return x.state === 'out'; })); });
    }
    document.querySelectorAll('input[name=v]').forEach(function (r) { r.addEventListener('change', function () { msg.textContent = ''; paint(); }); });
    document.querySelectorAll('[data-q]').forEach(function (b) { b.addEventListener('click', function () { qty.value = Math.max(1, Math.min(99, (parseInt(qty.value, 10) || 1) + parseInt(b.dataset.q, 10))); }); });
    function put() {
        var v = current(), q = Math.max(1, Math.min(99, parseInt(qty.value, 10) || 1));
        if (P.variants.length && !v) { msg.textContent = 'Pilih varian dulu.'; return false; }
        var max = v ? v.stock : P.stock;
        if (max !== null && max !== undefined && q > max) { msg.textContent = max > 0 ? 'Stok tinggal ' + max + '.' : 'Stok habis.'; return false; }
        Toko.add(P.id, v ? v.id : null, q);
        Toko.px('AddToCart', { content_ids: [String(P.id)], content_type: 'product', value: (v ? v.price : P.price) * q, currency: 'IDR' });
        return true;
    }
    $('[data-add]').addEventListener('click', function () { if (put()) { msg.style.color = 'var(--ok)'; msg.textContent = 'Masuk keranjang.'; setTimeout(function () { msg.textContent = ''; msg.style.color = ''; }, 2500); } });
    $('[data-buy]').addEventListener('click', function () { if (put()) { location.href = '/checkout'; } });
    paint();
    Toko.px('ViewContent', { content_ids: [String(P.id)], content_type: 'product', content_name: P.name, value: P.price, currency: 'IDR' });
})();
</script>
@endpush
