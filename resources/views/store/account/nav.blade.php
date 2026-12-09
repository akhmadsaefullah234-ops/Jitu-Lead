{{-- Prompt AX: the tabs of "Akun saya". --}}
@include('store.account.nav-style')
<nav class="acc-tabs" aria-label="Akun">
    <a href="/akun" class="{{ $on === 'akun' ? 'on' : '' }}">Data saya</a>
    <a href="/akun/alamat" class="{{ $on === 'alamat' ? 'on' : '' }}">Alamat</a>
    <a href="/akun/pesanan" class="{{ $on === 'pesanan' ? 'on' : '' }}">Pesanan saya</a>
</nav>
