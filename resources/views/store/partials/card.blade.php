@php $off = $p['compare'] ? (int) round(100 - $p['price'] * 100 / $p['compare']) : 0; @endphp
<a class="card" href="/produk/{{ $p['slug'] }}">
    <div class="ph">
        @if ($p['images'] !== [])
            <img src="{{ $p['images'][0]['thumb'] }}" alt="{{ $p['images'][0]['alt'] }}" loading="lazy" decoding="async" width="480" height="480">
        @endif
        @if ($p['state'] === 'out')<span class="tag out">Habis</span>@elseif ($off >= 1)<span class="tag">-{{ $off }}%</span>@endif
    </div>
    <div class="bd">
        <div class="nm">{{ $p['name'] }}</div>
        <div><span class="price">{{ $rupiah($p['price']) }}{{ $p['price_max'] > $p['price'] ? '+' : '' }}</span>@if ($p['compare'])<span class="was">{{ $rupiah($p['compare']) }}</span>@endif</div>
        @if ($p['state'] === 'low')<div class="st low">Stok menipis</div>@endif
    </div>
</a>
