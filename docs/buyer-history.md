# Riwayat Pembeli dan peringatan risiko retur (Prompt W)

Untuk toko dengan penyedia pengiriman. Semua dibaca langsung dari `leads` dan `shipments` agensi itu (tanpa salinan
data kedua), tidak dibagi antar-agensi, dan tidak dikirim ke layanan luar.

## Halaman Riwayat Pembeli (admin)

`App\Filament\Pages\BuyerHistoryPage` (`/app/{agensi}/riwayat-pembeli`), dibuka dari tombol **Riwayat Pembeli** di
menu Pengiriman dan kartu di Pengaturan & Alat. Hanya admin.

- `App\Shipping\Buyers\BuyerHistory`: satu baris per pembeli = satu `leads.phone` (sudah ternormalisasi +62...);
  lead tanpa HP jadi pembeli sendiri. Pesanan ulang di lead lain maupun lead yang sama ikut dihitung.
- Kelompok menurut **paket terbaru** (bukan tahap lead): `success` (diterima), `returned` (returning/returned),
  `process` (gagal antar, di jalan, menunggu; juga lead dengan resi manual tanpa kiriman), `not_sent`.
  Kiriman batal dan resi yang gagal dibuat tidak dihitung.
- Kolom: jumlah paket, diterima, retur, gagal antar (jumlah percobaan), nilai diterima (COD, atau total pesanan),
  kecamatan/alamat, kurir, alasan retur (`shipments.return_cause` dari Prompt V, atau "alasan belum dicatat"), tanggal.
- **Unduh Excel** (`BuyerHistoryExport` + `SafeSheet`, openspout): lembar Semua, Sukses, Retur, Gagal-Proses,
  Belum dikirim, Ringkasan (tingkat retur per kecamatan, kurir, produk, cara bayar, iklan). Teks yang diawali
  `= + - @`, tab, atau CR diberi apostrof (aman dari formula injection). Berkas sementara dihapus setelah dikirim,
  dibatasi 10 kali per jam per admin, dan dicatat di `audit_logs` (`buyer_history.export`). Ekspor CSV di Lead tetap.

## Peringatan risiko (`App\Shipping\Buyers\BuyerRisk`)

- **Tinggi**: ≥1 retur karena pembeli, atau ≥2 retur apa pun. **Perhatian**: pernah gagal antar, sekali retur, atau
  alamat mirip pembeli lain (HP berbeda) yang pernah retur di kecamatan yang sama (angka rumah/RT harus sama, teks ≥85%
  mirip). **Baik**: pernah menerima tanpa retur. Kosong: belum ada riwayat.
- Retur/gagal dengan `return_cause = courier` tidak dihitung untuk pembeli.
- Tiap alasan menyebut resi dan tanggal. Info wilayah terpisah (bukan cap pembeli): kecamatan dengan ≥10 paket
  final (diterima/kembali) dan ≥20% kembali.
- Tampil di: kolom **Riwayat kirim** daftar Lead, baris di detail chat Inbox, jendela Buat resi, notifikasi push
  lead baru, dan halaman Riwayat Pembeli.
- Koreksi admin: `buyer_risk_overrides` (per agensi + HP; level kosong = penilaian dihapus), dicatat di
  `audit_logs` (`buyer_risk.correct`). Hapus permanen lead terakhir pembeli itu ikut menghapus koreksinya; kiriman
  terhapus bersama lead (cascade), jadi penilaiannya ikut hilang.
- AI tidak pernah menerima penilaian ini (tidak ada di prompt AI) dan tidak menolak pesanan.

## Penahanan resi COD

Pengaturan & Alat > Pengaturan pengiriman > Resi otomatis > **Tahan resi COD pembeli berisiko retur Tinggi sampai CS
menyetujui** (`carrier_accounts.settings.auto.risk_hold`, bawaan mati; pemilik yang menyalakan per agensi). Saat
menyala, `AutoShipments::problems()` menahan lead COD pembeli Tinggi (`AutoShipments::RISK_HOLD`) sampai CS menekan
**Setujui resi COD** (Inbox > Aksi lain), yang mengisi `leads.risk_approved_at/by` dan menjadwalkan ulang resi otomatis.
