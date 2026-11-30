@extends('store.layout', ['description' => $brand->get('hero_text')])
@section('nav') @include('store.partials.cats', ['active' => '']) @endsection
@section('content')
    <section class="hero">
        @if ($brand->heroImageUrl())<img src="{{ $brand->heroImageUrl() }}" alt="" width="1600" height="700" fetchpriority="high">@endif
        <div class="tx">
            <h1>{{ $brand->get('hero_title') ?: $brand->brand() }}</h1>
            @if (filled($brand->get('hero_text')))<p style="margin:0 0 12px">{{ $brand->get('hero_text') }}</p>@endif
            <a class="btn alt" href="/produk">Lihat semua produk</a>
        </div>
    </section>
    @if ($products === [])
        <p class="muted">Produk segera hadir.</p>
    @else
        <h2>Produk pilihan</h2>
        <div class="grid">@foreach ($products as $p) @include('store.partials.card') @endforeach</div>
        <p style="text-align:center;margin-top:20px"><a class="btn line" href="/produk">Semua produk</a></p>
    @endif
@endsection
