<x-filament-panels::page>
    <div style="max-width:46rem;display:grid;gap:1.2rem">
        <section>
            <h3 style="font-weight:700;margin:0 0 .3rem">Unduh data Anda</h3>
            <p style="color:#4b5563;margin:0">
                Satu berkas ZIP berisi CSV: lead dan aktivitasnya, percakapan dan pesan WhatsApp, properti, landing page, aturan follow-up, pengetahuan dan draf AI, anggota tim, langganan, dan chat support.
                Kata sandi dan kunci integrasi tidak disertakan. Berkas berisi data pribadi calon pembeli, jadi simpan dengan aman. Tersedia kapan saja, juga saat masa percobaan atau langganan berakhir.
            </p>
        </section>
        <section id="izin-unduh-platform">
            <h3 style="font-weight:700;margin:0 0 .3rem">Izinkan pengelola platform mengunduh data lead</h3>
            @php($consent = $this->consent())
            <p style="color:#4b5563;margin:0 0 .5rem">{{ \App\Privacy\PlatformLeadConsent::TEXT }}</p>
            <p style="margin:0 0 .5rem;font-size:.9rem">
                Status: @if ($consent?->granted)<b style="color:#166534">Diizinkan</b>@else<b>Tidak diizinkan</b>@endif
                @if ($consent) · {{ $consent->granted ? 'diberikan' : 'dicabut' }} {{ $consent->created_at->timezone(app(\App\Support\CurrentTenant::class)->get()?->timezone ?: 'Asia/Jakarta')->format('d M Y H:i') }} oleh {{ $consent->user?->name ?? '-' }} (teks versi {{ $consent->text_version }})@endif
            </p>
            {{ $this->toggleConsentAction }}
            <div style="margin-top:.6rem;font-size:.85rem;color:#4b5563">
                <b>Riwayat unduhan oleh pengelola platform</b>
                @forelse ($this->platformDownloads() as $log)
                    <div>{{ $log->created_at->timezone('Asia/Jakarta')->format('d M Y H:i') }} · {{ $log->description }}</div>
                @empty
                    <div>Belum pernah diunduh.</div>
                @endforelse
            </div>
        </section>
        <section>
            <h3 style="font-weight:700;margin:0 0 .3rem;color:#b91c1c">Hapus agensi</h3>
            <p style="color:#4b5563;margin:0">
                Anda sebagai admin dapat menghapus agensi sendiri tanpa persetujuan pemilik aplikasi. Penghapusan permanen dan berlaku seketika pada data aktif.
                Cadangan harian menyimpan salinan paling lama {{ max((int) config('jitu.backup.remote_keep_days'), (int) config('jitu.backup.database.remote_keep_days')) }} hari, lalu hilang otomatis.
            </p>
        </section>
        <p style="color:#6b7280;font-size:.85rem;margin:0">
            Hak lain atas data pribadi (akses, perbaikan, keberatan): lihat <a href="{{ url('/kebijakan-privasi') }}" target="_blank" rel="noopener" style="text-decoration:underline">Kebijakan Privasi</a>.
        </p>
    </div>
</x-filament-panels::page>
