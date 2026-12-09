@extends('store.layout', ['noindex' => true])
@section('content')
    @include('store.affiliate.style')
    @php $err = fn ($k) => $errors[$k] ?? ''; $old = fn ($k) => is_scalar(request()->input($k)) ? (string) request()->input($k) : ''; @endphp
    <div class="acc">
        <h1 style="margin:4px 0 0">Gabung {{ $brand->brand() }} Partner</h1>
        @if ($me === null)
            <div class="box">
                <p style="margin-top:0">Masuk dulu dengan nomor WhatsApp Anda. Kode masuk dikirim lewat WhatsApp; belum punya akun langsung dibuatkan.</p>
                <a class="btn" href="/masuk?lanjut=afiliasi">Masuk dengan WhatsApp</a>
                <p class="muted" style="font-size:13px;margin:10px 0 0">Gratis, tanpa wajib beli. <a href="/afiliasi">Lihat penjelasan program</a>.</p>
            </div>
        @else
            @if ($err('form'))<div class="note bad">{{ $err('form') }}</div>@endif
            <form class="box" method="post" action="/afiliasi/gabung" autocomplete="off">
                <p class="muted" style="margin-top:0;font-size:14px">Nomor WhatsApp: <b style="color:var(--ink)">{{ $me->localPhone() }}</b> (terverifikasi). Satu nomor untuk satu akun afiliasi.</p>
                <label class="l" for="j-nick">Nama panggilan (tampil di peringkat)</label>
                <input class="f {{ $err('nickname') ? 'bad' : '' }}" id="j-nick" name="nickname" maxlength="24" required value="{{ $old('nickname') }}" placeholder="Contoh: Sari Smash">
                <div class="err">{{ $err('nickname') }}</div>
                <label class="l" for="j-ch">Kanal utama (opsional)</label>
                <select class="f {{ $err('channel') ? 'bad' : '' }}" id="j-ch" name="channel">
                    <option value="">Pilih</option>
                    @foreach (\App\Models\Affiliate::CHANNELS as $k => $v)<option value="{{ $k }}" @selected($old('channel') === $k)>{{ $v }}</option>@endforeach
                </select>
                <div class="err">{{ $err('channel') }}</div>

                <h2 style="margin:18px 0 0">Rekening pembayaran komisi</h2>
                <p class="muted" style="font-size:13px;margin:4px 0 0">Disimpan terenkripsi. Hanya admin {{ $brand->brand() }} yang melihatnya untuk membayar komisi.</p>
                <label class="l" for="j-prov">Bank atau e-wallet</label>
                <select class="f {{ $err('provider') ? 'bad' : '' }}" id="j-prov" name="provider" required>
                    <option value="">Pilih</option>
                    @foreach (\App\Store\Affiliates\Signup::PROVIDERS as $p)<option value="{{ $p }}" @selected($old('provider') === $p)>{{ $p }}</option>@endforeach
                </select>
                <div class="err">{{ $err('provider') }}</div>
                <label class="l" for="j-num">Nomor rekening / e-wallet</label>
                <input class="f {{ $err('number') ? 'bad' : '' }}" id="j-num" name="number" inputmode="numeric" maxlength="24" required value="{{ $old('number') }}">
                <div class="err">{{ $err('number') }}</div>
                <label class="l" for="j-hold">Nama pemilik rekening</label>
                <input class="f {{ $err('holder') ? 'bad' : '' }}" id="j-hold" name="holder" maxlength="80" required value="{{ $old('holder') }}">
                <div class="err">{{ $err('holder') }}</div>

                <label class="check"><input type="checkbox" name="terms" value="1" @checked($old('terms') === '1') required>
                    <span>Saya menyetujui <a href="/afiliasi/syarat" target="_blank" style="color:var(--p)">syarat program afiliasi</a>: tidak merujuk diri sendiri, tidak membuat iklan merek atau berpura-pura sebagai toko resmi, dan tidak memakai nama merek di iklan berbayar.</span></label>
                <div class="err">{{ $err('terms') }}</div>
                <button class="btn" type="submit" style="margin-top:14px">Gabung gratis</button>
            </form>
        @endif
    </div>
@endsection
