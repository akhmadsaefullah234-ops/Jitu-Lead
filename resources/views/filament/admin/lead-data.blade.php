<x-filament-panels::page>
    <div style="display:grid;gap:1.25rem;max-width:64rem">
        @unless ($this->hasTwoFactor())
            <p style="padding:.6rem .8rem;border-radius:.5rem;background:#fef3c7;color:#92400e;margin:0">
                Unduhan butuh verifikasi dua langkah (aplikasi autentikator) di akun Anda. Klik <b>Aktifkan verifikasi dua langkah</b>, pindai kodenya, lalu kembali ke sini.
            </p>
        @endunless
        <p style="color:#4b5563;margin:0">
            Agensi adalah Pengendali Data atas lead-nya; platform hanya Prosesor. Data lead hanya bisa diunduh dari agensi yang menyalakan
            <b>Izinkan pengelola platform mengunduh data lead</b> di Data &amp; privasi mereka (bawaan mati). Agensi lain hanya tampil sebagai jumlah.
        </p>

        <section>
            <h3 style="font-weight:700;margin:0 0 .4rem">Per kategori bisnis</h3>
            <table style="width:100%;font-size:.875rem;border-collapse:collapse">
                <thead><tr style="text-align:left;border-bottom:1px solid #e5e7eb"><th style="padding:.35rem">Kategori</th><th style="padding:.35rem">Agensi</th><th style="padding:.35rem">Lead</th><th style="padding:.35rem">Agensi menyetujui</th><th style="padding:.35rem">Lead bisa diunduh</th></tr></thead>
                <tbody>
                    @foreach ($this->categories() as $c)
                        <tr style="border-bottom:1px solid #f3f4f6"><td style="padding:.35rem">{{ $c['label'] }}</td><td style="padding:.35rem">{{ $c['agencies'] }}</td><td style="padding:.35rem">{{ number_format($c['leads'], 0, ',', '.') }}</td><td style="padding:.35rem">{{ $c['consenting'] }}</td><td style="padding:.35rem">{{ number_format($c['downloadable'], 0, ',', '.') }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </section>

        <section>
            <h3 style="font-weight:700;margin:0 0 .4rem">Per agensi</h3>
            <table style="width:100%;font-size:.875rem;border-collapse:collapse">
                <thead><tr style="text-align:left;border-bottom:1px solid #e5e7eb"><th style="padding:.35rem">Agensi</th><th style="padding:.35rem">Kategori</th><th style="padding:.35rem">Lead</th><th style="padding:.35rem">Izin unduh</th></tr></thead>
                <tbody>
                    @foreach ($this->agencies() as $a)
                        <tr style="border-bottom:1px solid #f3f4f6">
                            <td style="padding:.35rem">{{ $a['name'] }}</td><td style="padding:.35rem">{{ $a['industry'] }}</td><td style="padding:.35rem">{{ number_format($a['leads'], 0, ',', '.') }}</td>
                            <td style="padding:.35rem">@if ($a['consent'])<span style="color:#166534;font-weight:600">Diizinkan</span> sejak {{ $a['since'] }}@if ($a['by']) oleh {{ $a['by'] }}@endif @else<span style="color:#6b7280">Belum diizinkan</span>@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>

        <section>
            <h3 style="font-weight:700;margin:0 0 .4rem">Riwayat unduhan</h3>
            @forelse ($this->history() as $log)
                <div style="font-size:.875rem">{{ $log->created_at->timezone('Asia/Jakarta')->format('d M Y H:i') }} · {{ $log->user?->name ?? '-' }} · {{ $log->meta['rows'] ?? 0 }} baris</div>
            @empty
                <p style="color:#6b7280;margin:0;font-size:.875rem">Belum ada unduhan.</p>
            @endforelse
        </section>
    </div>
</x-filament-panels::page>
