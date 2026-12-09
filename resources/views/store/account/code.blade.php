@extends('store.layout', ['noindex' => true])
@section('content')
    @include('store.account.nav-style')
    <div class="acc" style="max-width:460px">
        <div class="box">
            <h1 style="margin-bottom:4px">Masukkan kode</h1>
            @if ($ended)
                @if ($error)<div class="note bad" role="alert" style="margin-bottom:10px">{{ $error }}</div>@endif
                <p class="muted" style="font-size:14px">Kode ini sudah tidak berlaku (lewat {{ $minutes }} menit, sudah dipakai, atau salah 5 kali).</p>
                <a class="btn block" href="/masuk{{ $next ? '?lanjut='.$next : '' }}">Minta kode baru</a>
            @else
                <p class="muted" style="margin:0 0 12px;font-size:14px">Kode 6 angka sudah dikirim ke WhatsApp <strong style="color:var(--ink)">{{ $masked }}</strong>. Berlaku {{ $minutes }} menit.</p>
                @if ($error)<div class="note bad" role="alert">{{ $error }}</div>@endif
                <form method="post" action="/masuk/kode/{{ $token }}">
                    <label class="l" for="m-kode">Kode</label>
                    <input class="f {{ $error ? 'bad' : '' }}" id="m-kode" name="kode" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required autofocus
                        style="font-size:24px;letter-spacing:8px;text-align:center;font-weight:700">
                    @if ($next)<input type="hidden" name="lanjut" value="{{ $next }}">@endif
                    <button class="btn block" type="submit" style="margin-top:14px">Masuk</button>
                </form>
                <p class="muted" style="font-size:12.5px;margin:12px 0 0">Belum menerima kode? Tunggu sebentar, lalu <a href="/masuk{{ $next ? '?lanjut='.$next : '' }}" style="color:var(--p)">minta kode baru</a>. Jangan berikan kode ini kepada siapa pun.</p>
            @endif
        </div>
    </div>
@endsection
