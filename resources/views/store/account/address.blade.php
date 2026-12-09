@extends('store.layout', ['noindex' => true])
@section('content')
    @php $err = fn ($k) => $errors[$k][0] ?? ''; @endphp
    <div class="acc">
        <h1 style="margin:4px 0 0">{{ $title }}</h1>
        @include('store.account.nav', ['on' => 'alamat'])
        @if ($fromOrder)<div class="note info" data-from-order hidden>Data dari pesanan Anda sudah diisikan. Periksa lalu simpan.</div>@endif
        @if ($errors !== [])<div class="note bad" role="alert">Periksa lagi isian yang ditandai merah.</div>@endif
        <form class="box" method="post" action="{{ $row ? '/akun/alamat/'.$row->id : '/akun/alamat' }}" data-address novalidate>
            <label class="l" for="a-label">Label (opsional)</label>
            <input class="f" id="a-label" name="label" maxlength="40" placeholder="Rumah, Kantor, Kos" value="{{ $values['label'] ?? '' }}">
            <div class="err">{{ $err('label') }}</div>
            <label class="l" for="f-nama">Nama penerima</label>
            <input class="f {{ $err('f.nama') ? 'bad' : '' }}" id="f-nama" name="nama" maxlength="120" autocomplete="name" required value="{{ $values['nama'] ?? '' }}">
            <div class="err">{{ $err('f.nama') }}</div>
            @include('store.partials.address-fields', ['address' => $address, 'regions' => $regions, 'errs' => $errors])
            @if ($canPrimary)
                <label class="check"><input type="checkbox" name="utama" value="1"><span>Jadikan alamat utama (dipakai otomatis saat checkout)</span></label>
            @endif
            <div class="actions">
                <button class="btn" type="submit">Simpan alamat</button>
                <a class="btn line" href="/akun/alamat">Batal</a>
            </div>
        </form>
    </div>
@endsection
@push('scripts')
@include('store.partials.address-script')
<script>
(function () {
    var form = document.querySelector('[data-address]'), alamat = TokoAlamat(form, @json($regions), null), start = @json((object) ($values['alamat'] ?? []));
    // "Simpan data saya" after an order: the details typed at checkout, kept in this tab only.
    if (@json($fromOrder)) {
        try {
            var k = JSON.parse(sessionStorage.getItem('toko_simpan') || 'null');
            if (k) { start = k.alamat || {}; if (k.nama) form.nama.value = k.nama; document.querySelector('[data-from-order]').hidden = false; }
        } catch (e) {}
    }
    alamat.start(start);
    form.addEventListener('submit', function () { try { sessionStorage.removeItem('toko_simpan'); } catch (e) {} });
})();
</script>
@endpush
