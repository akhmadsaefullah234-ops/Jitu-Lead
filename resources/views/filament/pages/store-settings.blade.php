<x-filament-panels::page>
    <p style="color:var(--gray-600);max-width:46rem">
        Tampilan dan aturan toko online Anda. Pesanan dari toko masuk ke Lead dengan sumber "Toko" dan mengikuti tahap, pesan WhatsApp, konfirmasi COD, dan resi seperti pesanan dari chat.
    </p>
    <form wire:submit="save" style="display:grid;gap:1rem">
        {{ $this->form }}
        <div><x-filament::button type="submit">Simpan toko</x-filament::button></div>
    </form>
</x-filament-panels::page>
