@extends('store.layout', ['noindex' => true])
@section('content')
    @include('store.account.nav-style')
    <div class="acc" style="max-width:520px">
        <form class="box" method="post" action="/akun/hapus">
            <h1 style="margin-bottom:8px">Hapus akun</h1>
            <p style="font-size:14px;margin:0 0 8px">Yang dihapus sekarang juga:</p>
            <ul style="font-size:14px;margin:0 0 8px;padding-left:20px">
                <li>data akun (nama, email, persetujuan promo),</li>
                <li>semua alamat tersimpan,</li>
                <li>semua perangkat yang masuk dengan akun ini.</li>
            </ul>
            <p class="muted" style="font-size:13.5px;margin:0">Catatan pesanan yang sudah dibuat tetap disimpan penjual untuk memproses, mengirim, dan melayani pesanan itu. Anda bisa daftar lagi kapan saja.</p>
            @if ($error)<div class="note bad" role="alert" style="margin-top:10px">{{ $error }}</div>@endif
            <label class="check"><input type="checkbox" name="setuju" value="1" required><span>Saya mengerti akun saya akan dihapus.</span></label>
            <div class="actions">
                <button class="btn" type="submit" style="background:var(--bad)">Hapus akun saya</button>
                <a class="btn line" href="/akun">Batal</a>
            </div>
        </form>
    </div>
@endsection
