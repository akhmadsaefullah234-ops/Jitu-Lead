<x-filament-panels::page>
    <p style="color:var(--gray-600);max-width:52rem">
        Semua pembeli agensi ini, digabung per nomor HP, dikelompokkan menurut status kiriman terakhirnya (bukan tahap lead).
        <b>Riwayat kirim</b> hanya untuk tim: Tinggi (pernah retur karena pembeli, atau 2 retur), Perhatian (pernah gagal antar, 1 retur, atau alamat mirip pembeli yang pernah retur), Baik (pernah menerima tanpa retur).
        Retur karena kesalahan kurir tidak dihitung. Pembeli dan AI tidak pernah melihat penilaian ini.
    </p>
    <x-filament::tabs>
        @foreach ($this->groupTabs() as $key => $label)
            <x-filament::tabs.item :active="$group === $key" wire:click="$set('group', '{{ $key }}')">{{ $label }}</x-filament::tabs.item>
        @endforeach
    </x-filament::tabs>
    {{ $this->table }}
</x-filament-panels::page>
