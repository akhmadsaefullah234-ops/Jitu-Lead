{{-- A product card (Prompt AW): square photo never cropped, name on two lines, price, struck price, discount,
     shipping promo and stock marks only from the product's own data. --}}
@php $off = $p['compare'] ? (int) round(100 - $p['price'] * 100 / $p['compare']) : 0; @endphp
<a class="card" href="/produk/{{ $p['slug'] }}">
    <div class="ph {{ $p['images'] !== [] ? 'load' : '' }}">
        @if ($p['images'] !== [])
            <img src="{{ $p['images'][0]['thumb'] }}" alt="{{ $p['images'][0]['alt'] }}" loading="lazy" decoding="async" width="480" height="480">
        @else
            <span class="none" aria-hidden="true"><svg class="i" viewBox="0 0 24 24"><rect x="3.5" y="4.5" width="17" height="15" rx="2"/><circle cx="9" cy="10" r="1.8"/><path d="m4 18 5.5-5 4 3.5 2.5-2 4 3.5"/></svg></span>
        @endif
        @if ($p['state'] === 'out')<span class="soldout"><span>Stok habis</span></span>@endif
    </div>
    <div class="bd">
        <div class="nm">{{ $p['name'] }}</div>
        <div class="price">{{ $rupiah($p['price']) }}{{ $p['price_max'] > $p['price'] ? '+' : '' }}</div>
        @if ($p['compare'])<div><span class="was">{{ $rupiah($p['compare']) }}</span>@if ($off >= 1) <span class="off">-{{ $off }}%</span>@endif</div>@endif
        @if (! empty($p['ship_badge']) || $p['state'] === 'low')
            <div class="meta">
                @if (! empty($p['ship_badge']))<span class="chip ship">{{ $p['ship_badge'] }}</span>@endif
                @if ($p['state'] === 'low')<span class="chip low">Stok menipis</span>@endif
            </div>
        @endif
    </div>
</a>
