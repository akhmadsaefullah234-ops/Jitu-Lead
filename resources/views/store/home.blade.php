@extends('store.layout', ['description' => $brand->get('hero_text'), 'tab' => 'home'])
@section('content')
    @php
        $icons = [
            'truck' => '<path d="M3 6h11v10H3z"/><path d="M14 9h4l3 3.5V16h-7"/><circle cx="7" cy="17.5" r="1.8"/><circle cx="17.5" cy="17.5" r="1.8"/>',
            'cash' => '<rect x="2.5" y="6" width="19" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/><path d="M6 9.5v5M18 9.5v5"/>',
            'bank' => '<path d="M3 9.5 12 4l9 5.5"/><path d="M5 10v7M9.5 10v7M14.5 10v7M19 10v7"/><path d="M3 20h18"/>',
            'chat' => '<path d="M20 11.5a8 8 0 0 1-11.6 7.1L4 20l1.4-4.2A8 8 0 1 1 20 11.5z"/>',
        ];
    @endphp
    <style>
        .hero { border-radius: 14px; overflow: hidden; position: relative; color: #fff; background: var(--p); background: linear-gradient(120deg, var(--p), color-mix(in srgb, var(--p) 55%, var(--a))); }
        .hero img { width: 100%; height: auto; aspect-ratio: 2 / 1; object-fit: cover; }
        .hero .tx { padding: 22px 18px; position: relative; }
        .hero.pic .tx { position: absolute; inset: auto 0 0 0; padding: 40px 16px 14px; background: linear-gradient(transparent, rgba(0,0,0,.6)); }
        .hero h1 { font-size: 21px; margin: 0 0 4px; }
        .hero p { margin: 0 0 12px; font-size: 14px; opacity: .95; max-width: 520px; }
        .hero .btn { min-height: 38px; padding: 8px 14px; font-size: 14px; background: #fff; color: var(--ink); }
        .perks { display: grid; grid-auto-flow: column; grid-auto-columns: minmax(150px, 1fr); gap: 8px; overflow-x: auto; margin-top: 10px; scrollbar-width: none; }
        .perks::-webkit-scrollbar { display: none; }
        .perk { display: flex; gap: 10px; align-items: center; background: #fff; border-radius: 10px; padding: 10px 12px; }
        .perk svg { color: var(--p); }
        .perk b { display: block; font-size: 13px; line-height: 1.25; }
        .perk span { font-size: 11.5px; color: var(--muted); line-height: 1.25; display: block; }
        .shortcuts { display: grid; grid-auto-flow: column; grid-auto-columns: 72px; gap: 8px; overflow-x: auto; scrollbar-width: none; background: #fff; border-radius: var(--r); padding: 12px; }
        .shortcuts::-webkit-scrollbar { display: none; }
        .shortcuts a { text-decoration: none; text-align: center; font-size: 12px; line-height: 1.25; }
        .shortcuts .ci { width: 56px; height: 56px; margin: 0 auto 6px; border-radius: 16px; background: #f1f5f9; overflow: hidden; display: grid; place-items: center; font-weight: 700; font-size: 20px; color: var(--p); }
        .shortcuts .ci img { width: 100%; height: 100%; object-fit: contain; }
        .shortcuts .nm { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; overflow-wrap: anywhere; }
        @media (min-width: 720px) { .hero img { aspect-ratio: 16 / 5; } .hero h1 { font-size: 28px; } .hero .tx { padding: 36px 32px; } .hero.pic .tx { padding: 60px 32px 24px; } .shortcuts { grid-auto-columns: 88px; } }
    </style>

    <section class="hero {{ $brand->heroImageUrl() ? 'pic' : '' }}">
        @if ($brand->heroImageUrl())<img src="{{ $brand->heroImageUrl() }}" alt="" width="1600" height="800" fetchpriority="high">@endif
        <div class="tx">
            <h1>{{ $brand->get('hero_title') ?: $brand->brand() }}</h1>
            @if (filled($brand->get('hero_text')))<p>{{ $brand->get('hero_text') }}</p>@endif
            <a class="btn" href="/produk">Belanja sekarang</a>
        </div>
    </section>

    @if ($perks !== [])
        <div class="perks">
            @foreach ($perks as $perk)
                <div class="perk"><svg class="i" viewBox="0 0 24 24" aria-hidden="true">{!! $icons[$perk['icon']] !!}</svg><div><b>{{ $perk['title'] }}</b><span>{{ $perk['text'] }}</span></div></div>
            @endforeach
        </div>
    @endif

    @if ($categories->isNotEmpty())
        <section class="sec">
            <div class="sec-h"><h2>Kategori</h2><a href="/kategori">Lihat semua</a></div>
            <div class="shortcuts">
                @foreach ($categories as $c)
                    <a href="/kategori/{{ $c['slug'] }}"><span class="ci">@if ($c['image'])<img src="{{ $c['image'] }}" alt="" loading="lazy" width="56" height="56">@else{{ mb_strtoupper(mb_substr($c['name'], 0, 1)) }}@endif</span><span class="nm">{{ $c['name'] }}</span></a>
                @endforeach
            </div>
        </section>
    @endif

    @if ($products === [])
        <div class="box empty sec">
            <svg class="i" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8h16l-1.5 12h-13z"/><path d="M8.5 8a3.5 3.5 0 0 1 7 0"/></svg>
            <h2>Produk segera hadir</h2>
            <p class="muted">Toko sedang menyiapkan katalognya. Tanyakan produk lewat WhatsApp.</p>
        </div>
    @else
        @if ($featured !== [])
            <section class="sec">
                <div class="sec-h"><h2>Produk pilihan</h2></div>
                <div class="rail">@foreach ($featured as $p) @include('store.partials.card') @endforeach</div>
            </section>
        @endif
        <section class="sec">
            <div class="sec-h"><h2>Semua produk</h2><a href="/produk">Lihat semua</a></div>
            <div class="grid">@foreach ($products as $p) @include('store.partials.card') @endforeach</div>
            @if (count($products) >= \App\Store\Catalog::PER_PAGE)
                <p style="text-align:center;margin-top:16px"><a class="btn line" href="/produk?hal=2">Muat lebih banyak</a></p>
            @endif
        </section>
    @endif
@endsection
