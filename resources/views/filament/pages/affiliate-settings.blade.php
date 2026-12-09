<x-filament-panels::page>
    <p style="color:var(--gray-600);max-width:46rem">
        Program afiliasi toko: orang lain membagikan tautan toko Anda dan mendapat komisi per paket yang diterima pembeli. Semua angka di sini milik Anda; komisi dibayar manual dari menu Siap bayar.
    </p>
    <form wire:submit="save" style="display:grid;gap:1rem">
        {{ $this->form }}
        <div><x-filament::button type="submit">Simpan pengaturan afiliasi</x-filament::button></div>
    </form>
</x-filament-panels::page>
