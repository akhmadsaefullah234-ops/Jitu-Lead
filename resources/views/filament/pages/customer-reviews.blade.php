<x-filament-panels::page>
    <p style="color:var(--gray-600);max-width:56rem;margin:0">
        Ulasan pembeli per produk dan varian. <b>Kandidat</b> dikumpulkan otomatis dari pujian, foto, atau video pembeli yang paketnya sudah <b>diterima</b>
        (keluhan, label paket, bukti bayar, dan alamat tidak pernah jadi kandidat), dari Inbox (<b>Jadikan review</b>), atau diunggah.
        Review hanya bisa dikirim setelah <b>Disetujui</b> dan <b>diizinkan pembeli</b>. Nama, nomor HP, alamat, dan resi disembunyikan.
    </p>
    <div style="display:flex;flex-wrap:wrap;gap:.5rem;font-size:.875rem">
        <span style="padding:.2rem .6rem;border-radius:999px;background:{{ \App\Reviews\ReviewSettings::enabled() ? '#dcfce7' : '#f3f4f6' }}">Review Pelanggan: <b>{{ \App\Reviews\ReviewSettings::enabled() ? 'aktif' : 'mati' }}</b></span>
        <span style="padding:.2rem .6rem;border-radius:999px;background:{{ \App\Reviews\ReviewSettings::aiSends() ? '#dcfce7' : '#f3f4f6' }}">Kiriman oleh AI: <b>{{ \App\Reviews\ReviewSettings::aiSends() ? 'aktif' : 'mati' }}</b></span>
    </div>
    <x-filament::tabs>
        @foreach ($this->statusTabs() as $key => $label)
            <x-filament::tabs.item :active="$status === $key" wire:click="$set('status', '{{ $key }}')">{{ $label }}</x-filament::tabs.item>
        @endforeach
    </x-filament::tabs>
    {{ $this->table }}
</x-filament-panels::page>
