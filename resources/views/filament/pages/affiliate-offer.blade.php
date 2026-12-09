<x-filament-panels::page>
    @php($s = $this->stats())
    <p style="color:var(--gray-600);max-width:46rem">
        Pembeli yang paketnya sudah diterima mendapat satu pesan WhatsApp berisi ajakan ikut program afiliasi, sekali per nomor seumur hidup.
        Balasan STOP dicatat dan nomor itu tidak pernah ditawari lagi.
    </p>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(8rem,1fr));gap:.75rem">
        @foreach (['Terkirim' => $s['sent'], 'Daftar' => $s['joined'], 'Berhenti' => $s['stopped'], 'Gagal' => $s['failed'], 'Hari ini' => $s['today']] as $label => $n)
            <x-filament::section>
                <div style="font-size:.8rem;color:var(--gray-500)">{{ $label }}</div>
                <div style="font-size:1.5rem;font-weight:600" data-stat="{{ \Illuminate\Support\Str::slug($label) }}">{{ $n }}</div>
            </x-filament::section>
        @endforeach
    </div>
    <form wire:submit="save" style="display:grid;gap:1rem">
        {{ $this->form }}
        <div><x-filament::button type="submit">Simpan tawaran afiliasi</x-filament::button></div>
    </form>
    @php($rows = $this->latest())
    @if ($rows->isNotEmpty())
        <x-filament::section heading="Pengiriman terakhir">
            <div style="overflow-x:auto">
                <table style="width:100%;font-size:.875rem">
                    <thead><tr style="text-align:left;color:var(--gray-500)"><th style="padding:4px 8px">Waktu</th><th style="padding:4px 8px">Pembeli</th><th style="padding:4px 8px">Hasil</th></tr></thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <td style="padding:4px 8px;white-space:nowrap">{{ ($row->offered_at ?? $row->opted_out_at ?? $row->created_at)?->timezone(app(\App\Support\CurrentTenant::class)->get()?->timezone ?: 'Asia/Jakarta')->format('d M Y H:i') }}</td>
                                <td style="padding:4px 8px">{{ $row->lead?->name ?? '-' }}</td>
                                <td style="padding:4px 8px">{{ $row->opted_out_at ? 'Berhenti' : ($row->status === 'sent' ? 'Terkirim' : 'Gagal') }} · {{ $row->result }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
