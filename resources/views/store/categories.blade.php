@extends('store.layout', ['tab' => 'cats'])
@section('content')
    <h1>Kategori</h1>
    <style>
        .ctiles { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; }
        .ctile { background: #fff; border-radius: var(--r); padding: 12px 8px; text-align: center; text-decoration: none; box-shadow: 0 1px 2px rgba(0,0,0,.05); }
        .ctile .ci { width: 64px; height: 64px; margin: 0 auto 8px; border-radius: 16px; background: #f1f5f9; overflow: hidden; display: grid; place-items: center; font-weight: 700; font-size: 22px; color: var(--p); }
        .ctile .ci img { width: 100%; height: 100%; object-fit: contain; }
        .ctile b { display: block; font-size: 13px; font-weight: 600; line-height: 1.3; overflow-wrap: anywhere; }
        .ctile span { font-size: 12px; color: var(--muted); }
        @media (min-width: 720px) { .ctiles { grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 12px; } }
    </style>
    @if ($categories->isEmpty())
        <div class="box empty">
            <svg class="i" viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="4" width="6.5" height="6.5" rx="1.5"/><rect x="13.5" y="4" width="6.5" height="6.5" rx="1.5"/><rect x="4" y="13.5" width="6.5" height="6.5" rx="1.5"/><rect x="13.5" y="13.5" width="6.5" height="6.5" rx="1.5"/></svg>
            <h2>Belum ada kategori</h2>
            <p class="muted">Semua produk toko ada di satu daftar.</p>
            <a class="btn" href="/produk">Lihat semua produk</a>
        </div>
    @else
        <div class="ctiles">
            <a class="ctile" href="/produk"><span class="ci"><svg class="i" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8h16l-1.5 12h-13z"/><path d="M8.5 8a3.5 3.5 0 0 1 7 0"/></svg></span><b>Semua produk</b></a>
            @foreach ($categories as $c)
                <a class="ctile" href="/kategori/{{ $c['slug'] }}"><span class="ci">@if ($c['image'])<img src="{{ $c['image'] }}" alt="" loading="lazy" width="64" height="64">@else{{ mb_strtoupper(mb_substr($c['name'], 0, 1)) }}@endif</span><b>{{ $c['name'] }}</b><span>{{ $c['count'] }} produk</span></a>
            @endforeach
        </div>
    @endif
@endsection
