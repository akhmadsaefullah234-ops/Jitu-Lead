@extends('store.layout', ['noindex' => true])
@section('content')
    @php $err = fn ($k) => $errors[$k][0] ?? ''; $typed = fn ($k, $d) => request()->isMethod('post') ? (is_scalar(request()->input($k)) ? (string) request()->input($k) : '') : $d; @endphp
    <div class="acc">
        <h1 style="margin:4px 0 0">Akun saya</h1>
        @include('store.account.nav', ['on' => 'akun'])
        @if ($notice)<div class="note ok">{{ $notice }}</div>@endif
        <form class="box" method="post" action="/akun">
            <h2>Data saya</h2>
            <label class="l" for="a-nama">Nama</label>
            <input class="f {{ $err('nama') ? 'bad' : '' }}" id="a-nama" name="nama" maxlength="120" autocomplete="name" required value="{{ $typed('nama', $me->name) }}">
            <div class="err">{{ $err('nama') }}</div>
            <label class="l" for="a-wa">Nomor WhatsApp</label>
            <input class="f" id="a-wa" value="{{ $me->localPhone() }}" disabled>
            <p class="muted" style="font-size:12.5px;margin:4px 0 0">Nomor ini dipakai untuk masuk. Untuk nomor lain, keluar lalu masuk dengan nomor itu.</p>
            <label class="l" for="a-email">Email (opsional)</label>
            <input class="f {{ $err('email') ? 'bad' : '' }}" id="a-email" name="email" type="email" maxlength="190" autocomplete="email" value="{{ $typed('email', $me->email) }}">
            <div class="err">{{ $err('email') }}</div>
            <label class="check"><input type="checkbox" name="promo" value="1" @checked($me->promo_opt_in)>
                <span>Saya mau menerima info promo dari {{ $brand->brand() }} lewat WhatsApp atau email.<br>
                <span class="muted" style="font-size:12.5px">{{ $me->promo_opt_in && $me->promo_opt_in_at ? 'Disetujui '.$me->promo_opt_in_at->timezone(config('app.timezone'))->translatedFormat('j F Y, H:i').'. Hapus centang untuk berhenti.' : 'Tidak wajib. Pesan tentang pesanan Anda tetap dikirim.' }}</span></span></label>
            <button class="btn" type="submit" style="margin-top:14px">Simpan</button>
        </form>
        <div class="box">
            <div class="row" style="justify-content:space-between"><h2>Alamat utama</h2><a href="/akun/alamat" style="color:var(--p);font-weight:600;font-size:14px;text-decoration:none">Atur alamat</a></div>
            @if ($primary)
                <p style="margin:8px 0 0"><strong>{{ $primary->recipient }}</strong>@if ($primary->label) · {{ $primary->label }}@endif<br><span class="muted" style="font-size:14px">{{ $primary->summary }}</span></p>
            @else
                <p class="muted" style="margin:8px 0 0;font-size:14px">Belum ada alamat. <a href="/akun/alamat/baru" style="color:var(--p)">Tambah alamat</a> agar checkout terisi otomatis.</p>
            @endif
        </div>
        <div class="box">
            <div class="row" style="justify-content:space-between"><h2>Pesanan saya</h2><a href="/akun/pesanan" style="color:var(--p);font-weight:600;font-size:14px;text-decoration:none">Lihat ({{ $orderCount }})</a></div>
        </div>
        <div class="actions" style="justify-content:space-between;align-items:center">
            <form method="post" action="/keluar"><button class="btn line" type="submit">Keluar</button></form>
            <a href="/akun/hapus" style="color:var(--bad);font-size:14px">Hapus akun</a>
        </div>
    </div>
@endsection
