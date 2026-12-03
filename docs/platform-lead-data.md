# Data Lead platform (Prompt Z)

Panel platform (`/admin`) > **Data Lead** (`App\Filament\Admin\Pages\LeadData`, hanya `is_super_admin`).

## Izin per agensi

- `App\Privacy\PlatformLeadConsent`, tabel `data_consents` (satu baris per perubahan, baris terbaru berlaku,
  tanpa baris = tidak diizinkan). **Bawaan mati.**
- Hanya admin agensi yang mengubahnya, di Profil agensi > Data & privasi (`DataPrivacy::toggleConsentAction`).
  Tercatat: waktu, pemberi, IP, versi teks (`VERSION`) dan teks lengkap yang dilihat.
- Pencabutan berlaku seketika: ekspor membaca izin saat unduhan dibuat.
- Agensi milik pemilik platform lewat jalur yang sama.

## Unduhan

- `App\Privacy\PlatformLeadExport`: satu .xlsx, satu sheet per kategori bisnis (`Industry::options()`, nama sheet
  tanpa `/`) + `Ringkasan` (kategori, agensi, jumlah). Kolom: agensi, nama, HP, kota, kecamatan, sumber, tahap,
  produk/minat, nilai, tanggal masuk; sheet retail menambah *Kelompok kiriman* (Sukses, Retur, Gagal/Proses,
  Belum dikirim, aturan `BuyerHistory` untuk paket terbaru).
- Tidak pernah: isi chat, bukti bayar, data rekening, kunci integrasi. Lead terhapus tidak ikut.
- Aman dari formula (`SafeSheet`; nomor HP `+62...` dibiarkan apa adanya karena hanya angka).
- Filter: kategori, agensi (hanya yang mengizinkan), rentang tanggal.
- Syarat: verifikasi dua langkah (aplikasi autentikator, panel admin > Profil), kata sandi diketik ulang, batas
  5 unduhan per jam per orang. Berkas dibuat di folder sementara dan dihapus setelah dikirim.
- Audit (`audit_logs`, aksi `platform_leads.export`): satu baris platform (tenant_id null: filter, jumlah baris,
  per agensi) dan satu baris per agensi yang terlihat oleh agensi itu di Data & privasi.
- Tidak ada tombol kirim pesan, impor ke agensi lain, atau kirim ke layanan luar.

## Kebijakan privasi

Teks yang tayang tidak diubah. Usulan perubahan: `docs/usulan-kebijakan-unduhan-lead.md` (menunggu pemilik).
