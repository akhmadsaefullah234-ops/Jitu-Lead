@extends('store.layout')
@section('nav') @include('store.partials.cats', ['active' => 'all']) @endsection
@section('content')
    <h1>{{ $title }}</h1>
    <form class="row" method="get" style="margin-bottom:12px;flex-wrap:wrap">
        @if ($q !== '')<input type="hidden" name="q" value="{{ $q }}">@endif
        <span class="muted">{{ $total }} produk</span><span style="flex:1"></span>
        <select class="f" name="urut" onchange="this.form.submit()" style="width:auto" aria-label="Urutkan">
            <option value="baru" @selected($sort === 'baru')>Terbaru</option>
            <option value="murah" @selected($sort === 'murah')>Harga terendah</option>
            <option value="mahal" @selected($sort === 'mahal')>Harga tertinggi</option>
        </select>
    </form>
    @if ($products === [])
        <p class="muted">Belum ada produk di sini.</p>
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
