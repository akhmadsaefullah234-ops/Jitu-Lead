@extends('store.layout', ['tab' => $q === '' && empty($category) ? null : (empty($category) ? null : 'cats')])
@section('nav') @include('store.partials.cats', ['active' => 'all']) @endsection
@section('content')
    <div class="row" style="justify-content:space-between;flex-wrap:wrap;gap:8px;margin:4px 0 12px">
        <div style="min-width:0">
            <h1 style="margin:0">{{ $title }}</h1>
            <span class="muted" style="font-size:13px">{{ $total }} produk</span>
        </div>
        @if ($total > 0)
            <form method="get" style="margin:0">
                @if ($q !== '')<input type="hidden" name="q" value="{{ $q }}">@endif
                <select class="f" name="urut" onchange="this.form.submit()" style="width:auto;min-height:38px;padding:6px 10px;font-size:14px" aria-label="Urutkan">
                    <option value="baru" @selected($sort === 'baru')>Terbaru</option>
                    <option value="murah" @selected($sort === 'murah')>Harga terendah</option>
                    <option value="mahal" @selected($sort === 'mahal')>Harga tertinggi</option>
                </select>
            </form>
        @endif
    </div>
    @if ($products === [])
        <div class="box empty">
            <svg class="i" viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/><path d="M8.5 11h5"/></svg>
            @if ($q !== '')
                <h2>Tidak ada hasil untuk "{{ $q }}"</h2>
                <p class="muted">Coba kata lain yang lebih umum, periksa ejaan, atau lihat kategori di bawah.</p>
            @else
                <h2>Belum ada produk di sini</h2>
                <p class="muted">Lihat produk lain di toko ini.</p>
            @endif
            @if ($categories->isNotEmpty())
                <div class="chips" style="justify-content:center;flex-wrap:wrap;margin-bottom:16px">@foreach ($categories as $c)<a href="/kategori/{{ $c['slug'] }}">{{ $c['name'] }}</a>@endforeach</div>
            @endif
            <a class="btn" href="/produk">Lihat semua produk</a>
        </div>
    @else
        <div class="grid">@foreach ($products as $p) @include('store.partials.card') @endforeach</div>
    @endif
    @if ($pageCount > 1)
        <div class="pager">
            @if ($page > 1)<a class="btn line" href="?{{ http_build_query(array_filter(['q' => $q, 'urut' => $sort, 'hal' => $page - 1])) }}">Sebelumnya</a>@endif
            <span class="muted" style="align-self:center">{{ $page }} / {{ $pageCount }}</span>
            @if ($page < $pageCount)<a class="btn line" href="?{{ http_build_query(array_filter(['q' => $q, 'urut' => $sort, 'hal' => $page + 1])) }}">Berikutnya</a>@endif
        </div>
    @endif
@endsection
