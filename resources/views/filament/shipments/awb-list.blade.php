{{-- "Salin daftar resi" (Pengiriman > Gagal dijemput) and "Salin data untuk kurir" (Gagal dikirim): text to paste to the courier, and a copy button. --}}
@php($label ??= 'Daftar resi gagal dijemput')
@php($empty ??= 'Tidak ada paket yang gagal dijemput.')
<div x-data="{ copied: false }" class="jl-awb-list">
    @if ($count === 0)
        <p style="color:var(--gray-500)">{{ $empty }}</p>
    @else
        <p style="font-size:.875rem;color:var(--gray-600);margin-bottom:.5rem">{{ $count }} paket</p>
        <textarea x-ref="list" readonly rows="{{ min(14, substr_count($text, "\n") + 2) }}" aria-label="{{ $label }}"
            style="width:100%;max-width:100%;box-sizing:border-box;font-family:ui-monospace,monospace;font-size:.8125rem;line-height:1.45;padding:.6rem;border:1px solid var(--gray-300);border-radius:.5rem;background:var(--gray-50);color:inherit;white-space:pre;overflow:auto">{{ $text }}</textarea>
        <div style="margin-top:.6rem">
            <x-filament::button type="button" icon="heroicon-o-clipboard-document" x-on:click="navigator.clipboard?.writeText($refs.list.value); $refs.list.select(); copied = true">
                <span x-text="copied ? 'Tersalin' : 'Salin'">Salin</span>
            </x-filament::button>
        </div>
    @endif
</div>
