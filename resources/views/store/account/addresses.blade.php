@extends('store.layout', ['noindex' => true])
@section('content')
    <div class="acc">
        <h1 style="margin:4px 0 0">Alamat saya</h1>
        @include('store.account.nav', ['on' => 'alamat'])
        @if ($notice)<div class="note ok">{{ $notice }}</div>@endif
        @forelse ($addresses as $a)
            <div class="box">
                <div class="row" style="justify-content:space-between;align-items:flex-start">
                    <p style="margin:0;min-width:0"><strong>{{ $a->recipient }}</strong>@if ($a->label) <span class="muted">· {{ $a->label }}</span>@endif<br>
                        <span class="muted" style="font-size:14px;overflow-wrap:anywhere">{{ $a->summary }}</span></p>
                    @if ($a->is_primary)<span class="pill main">Utama</span>@endif
                </div>
                <div class="actions">
                    <a class="btn line" href="/akun/alamat/{{ $a->id }}" style="min-height:38px;padding:7px 14px">Ubah</a>
                    @unless ($a->is_primary)
                        <form method="post" action="/akun/alamat/{{ $a->id }}/utama"><button class="btn line" type="submit" style="min-height:38px;padding:7px 14px">Jadikan utama</button></form>
                    @endunless
                    <form method="post" action="/akun/alamat/{{ $a->id }}/hapus"><button class="btn line" type="submit" style="min-height:38px;padding:7px 14px;color:var(--bad)">Hapus</button></form>
                </div>
            </div>
        @empty
            <div class="box empty">
                <h2>Belum ada alamat</h2>
                <p class="muted">Simpan alamat agar checkout berikutnya terisi otomatis.</p>
            </div>
        @endforelse
        @if ($addresses->count() < $max)
            <a class="btn block" href="/akun/alamat/baru">Tambah alamat</a>
        @else
            <p class="muted" style="font-size:13px;text-align:center">Maksimal {{ $max }} alamat. Hapus satu untuk menambah.</p>
        @endif
    </div>
@endsection
