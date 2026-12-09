@extends('store.layout', ['noindex' => true])
@section('content')
    @include('store.account.nav-style')
    <div class="acc" style="max-width:460px">
        <div class="box">
            <h1 style="margin-bottom:4px">Masuk atau daftar</h1>
            <p class="muted" style="margin:0 0 12px;font-size:14px">Daftar tidak wajib: Anda tetap bisa belanja tanpa akun. Dengan akun, alamat tersimpan rapi dan checkout terisi otomatis.</p>
            @if ($notice)<div class="note ok" style="margin-bottom:12px">{{ $notice }}</div>@endif
            @if (! $available)
                <div class="note info">{{ \App\Store\Customers\CustomerLogin::UNAVAILABLE }}</div>
                <p style="margin:16px 0 0"><a class="btn block" href="/produk">Belanja tanpa daftar</a></p>
            @else
                @if ($error)<div class="note bad" role="alert">{{ $error }}</div>@endif
                <form method="post" action="/masuk" data-login>
                    <label class="l" for="m-wa">Nomor WhatsApp</label>
                    <input class="f {{ $error ? 'bad' : '' }}" id="m-wa" name="whatsapp" type="tel" inputmode="tel" autocomplete="tel" placeholder="0812xxxxxxxx" maxlength="20" required value="{{ $phone }}">
                    <p class="muted" style="font-size:12.5px;margin:6px 0 0">Kami kirim kode 6 angka ke WhatsApp ini. Tanpa kata sandi.</p>
                    {{-- Robot trap and page time (App\LeadForms\SpamGuard). --}}
                    <div style="display:none" aria-hidden="true"><input name="{{ $spam['trap'] }}" tabindex="-1" autocomplete="off"></div>
                    <input type="hidden" name="lf_ts" value="{{ $spam['stamp'] }}">
                    @if ($next)<input type="hidden" name="lanjut" value="{{ $next }}">@endif
                    <button class="btn block" type="submit" style="margin-top:14px">Kirim kode lewat WhatsApp</button>
                </form>
                <p class="muted" style="font-size:12.5px;margin:12px 0 0">Dengan masuk, Anda setuju data akun disimpan sesuai <a href="/privasi" style="color:var(--p)">Kebijakan privasi</a>.</p>
            @endif
        </div>
        <p style="text-align:center;margin:0"><a href="/produk">Lanjut belanja tanpa daftar</a></p>
    </div>
@endsection
@push('scripts')
<script>
(function () {
    var f = document.querySelector('[data-login]');
    if (!f) return;
    // "Simpan data saya" after an order: the number typed at checkout, kept in this tab only.
    if (!f.whatsapp.value && new URLSearchParams(location.search).get('lanjut') === 'simpan') {
        try { var k = JSON.parse(sessionStorage.getItem('toko_simpan') || 'null'); if (k && k.whatsapp) f.whatsapp.value = k.whatsapp; } catch (e) {}
    }
    f.addEventListener('submit', function () { var b = f.querySelector('button[type=submit]'); setTimeout(function () { b.disabled = true; b.textContent = 'Mengirim…'; }, 0); });
})();
</script>
@endpush
