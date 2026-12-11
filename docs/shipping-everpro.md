# Pengiriman otomatis lewat Everpro

Toko (industri retail) bisa membuat resi, label, jemput paket, dan melacak paket langsung dari JITU LEAD.
Pembeli mendapat WhatsApp sesuai status paketnya, lead pindah ke **Selesai** saat paket diterima, dan AI bisa
menjawab "paketnya sampai mana?" dari status yang tersimpan.

Kode: `App\Shipping\Carriers` (antarmuka `CarrierProvider`, `EverproCarrier`, `ShipmentStatus`, `Carriers`),
`App\Shipping\Shipments` (`Shipments`, `StatusNotices`), job `App\Jobs\CreateShipment` dan `App\Jobs\TrackShipments`,
perintah `shipping:notices` (tiap menit) dan `shipping:track` (tiap 2 jam), callback `POST /webhooks/shipping/{penyedia}/{token}`,
tabel `carrier_accounts`, `shipments`, `shipment_notices`, konfigurasi `config/carriers.php`.

Everpro adalah penyedia pertama. Bagian lain (tombol, pesan status, garis waktu, tahap otomatis, AI) hanya memakai
`CarrierProvider`, jadi KiriminAja atau Biteship cukup ditambah sebagai kelas baru di `config/carriers.php`.

## 1. Mengisi kredensial (Pengaturan & Alat > Pengaturan pengiriman)

1. Masuk sebagai admin toko, buka **Pengaturan & Alat > Pengaturan pengiriman**, bagian **Pengiriman otomatis**.
2. Pilih penyedia **Everpro**, biarkan **Mode sandbox** menyala untuk uji coba.
3. Isi **Client key** dan **Client secret** dari dashboard Everpro, lalu **Callback key** (nilai header `x-everpro-key`
   yang juga Anda isi di dashboard Everpro). Ketiganya disimpan terenkripsi dan tidak pernah ditampilkan lagi; kolom
   menampilkan "Tersimpan". Kosongkan kolom saat menyimpan untuk tetap memakai yang tersimpan, ketik untuk mengganti.
4. Isi **Pengirim**: nama toko, HP, alamat lengkap. Simpan dulu, lalu cari **Lokasi asal** (ketik kode pos, paling cepat,
   atau nama kelurahan/kecamatan) dan pilih. Id lokasi Everpro disimpan.
5. **Kurir bawaan** (mis. `JNE REG`) dipakai bila pembeli belum memilih kurir. Pilih PICKUP (dijemput, bawaan) atau DROP,
   dan asuransi bila perlu.
6. Tekan **Uji koneksi**: JITU LEAD mengambil token dan saldo Everpro. Saldo tampil di bawah URL callback.

Tanpa penyedia yang terisi lengkap, semua menu resi otomatis disembunyikan dan JITU LEAD tidak memanggil Everpro.

## 2. Menyalin URL callback ke dashboard Everpro

Di bawah kolom kredensial tampil **URL callback**, unik per agensi, misalnya
`https://<domain JITU LEAD>/webhooks/shipping/everpro/<token>`. Salin ke dashboard Everpro > **Pengaturan > Konfigurasi**
untuk callback AWB dan callback status pengiriman, dengan key yang sama dengan **Callback key** di atas.

Callback tanpa key yang benar dibalas 401. Callback yang benar selalu dibalas 200 (Everpro mengulang sampai 6 kali bila
tidak), juga untuk resi yang tidak dikenal. URL satu agensi tidak bisa menyentuh paket agensi lain.

## 3. Uji di sandbox, lalu pindah ke production

1. Dengan mode sandbox, buat resi untuk lead contoh (Inbox ⋯ > **Buat resi**, atau halaman lead > **Pengiriman**).
2. Periksa pratinjau: kurir, ongkir Everpro vs ongkir yang ditagih ke pembeli, total COD, jam jemput, isi paket.
3. Pastikan resi terbit, label bisa dicetak, dan status dari callback sandbox muncul di **Perjalanan paket** di halaman lead.
4. Isi `EVERPRO_BASE_URL` di `.env` server dengan base URL production dari dokumentasi/dashboard Everpro
   (sandbox: `https://client-api-sandbox.everpro.id`). Lalu matikan **Mode sandbox**, ganti kredensial dengan yang
   production bila berbeda, simpan, dan tekan **Uji koneksi** lagi.

## Buat resi

- Menu ⋯ di Inbox dan tombol **Pengiriman** di halaman lead: **Buat resi**, **Hubungkan resi**, **Lacak paket**, **Cetak label**,
  **Batalkan kiriman** (hanya sebelum paket diambil kurir).
- Daftar lead: aksi massal **Buat resi** (hanya lead di tahap Dikemas & dikirim tanpa kiriman aktif; lead yang datanya
  belum lengkap dilewati dan disebutkan) dan **Cetak label**: label tiap lead terpilih diunduh di server (maks. 100
  sekali cetak, batas waktu 15 detik per label) lalu digabung jadi satu PDF, satu label per halaman dengan ukuran asli
  penyedia, urut seperti tabel. PDF disimpan privat (`storage/app/private/label-sheets/{tenant}/`, nama acak), dibuka
  lewat tautan bertanda tangan 1 jam yang hanya bisa dibuka anggota toko itu, dan dihapus setelah 30 hari
  (`carriers.label_batch_keep_days`) oleh `shipping:labels-prune` (terjadwal tiap jam). Ringkasan menyebut lead yang dilewati beserta alasannya (belum ada resi
  / label gagal diambil). Catatan: label PDF yang memakai kompresi xref (PDF 1.5+) tidak terbaca oleh FPDI versi gratis
  dan akan dilewati dengan alasan "label gagal diambil".
- Alamat penerima dipetakan dari rincian alamat lead ke lokasi Everpro. Endpoint `/location/v1/postalcode` hanya menerima
  kode pos 5 digit, jadi: kode pos dipakai langsung bila ada; kalau tidak, nama kelurahan/kecamatan/kota dicari dulu kode
  posnya (dari data wilayah yang diimpor, atau daftar `/location/v1/sub-districts` dan `/location/v1/districts` Everpro),
  lalu kode pos itu dicari di `/postalcode` dan hanya kelurahan yang namanya cocok yang dipakai. Hanya jawaban yang
  berhasil yang di-cache (30 hari). Bila tidak pasti, agen memilih kelurahan dari daftar.
- Divalidasi: nama, HP, alamat lengkap, produk dan jumlah, nilai barang > 0, kode pos asal (dari lokasi asal di
  Pengaturan & Alat > Pengaturan pengiriman) dan kode pos kelurahan tujuan. Berat dari katalog (dibulatkan ke atas per kg).
- Body `/shipment/v2/rates` dan `/shipment/v2/orders` datar sesuai dokumentasi prepaid: kode pos asal/tujuan (bukan
  id lokasi), `package_type_id` 1, `weight` dalam kg (1000 g = 1, 1500 g = 1,5), `item_price`/`package_price` = nilai
  barang, nama kelurahan pengirim/penerima.
- Jawaban `/shipment/v2/rates` (di dalam `data`) dikelompokkan per jenis layanan: `regular`, `express`, `same_day`,
  `instant`, `cargo`, `vehicle`; semua grup dibaca dan nama grup disimpan sebagai kategori. `logistic_code` selalu
  kosong, jadi kurir dikenali dari `logistic_name` + `rate_name` (rate_name "Regular" ditampilkan "REG"). Layanan
  pengaturan "JNE REG" = logistic "JNE" dengan rate_name "Regular" di grup regular, apa pun kodenya (REG23);
  "SiCepat REG" = "SiCepat" + "Regular". Ongkir = `shipment_price_after_discount` (atau `price`) + `surcharge`; angka
  berupa teks dibaca sebagai angka. Rates tidak punya biaya COD.
- Pilihan kurir di Buat resi: grup regular dan express, urut termurah, dengan ongkir, cashback dan estimasi; grup cargo
  hanya untuk paket di atas 5 kg (atau bila sudah terpilih). Bawaan: kurir lead, lalu layanan di pengaturan.
- Tarif yang dipilih menyimpan `rate_code`, `signed_key`, `shipment_price` (= after discount), `cashback`,
  `is_flat_rate`, `insurance_price`, durasi; semuanya dikirim lagi saat order. Nama grup dan field jawaban (tanpa
  nilai) dicatat sebagai warning `Everpro rates answer keys` sekali per 30 hari per agensi.
- Bila alamat lead belum lengkap, form **Buat resi** menampilkan isian alamat (nama, alamat, RT/RW, patokan,
  kelurahan, kecamatan, kota, kode pos) dan tombol **Ambil dari chat**. Alamat yang diubah disimpan ke lead saat resi
  dibuat.
- Cara bayar tidak pernah ditebak. Bila `payment_type` kosong, atau hanya terbaca dari chat/AI (`payment_type_source`
  = `chat`, belum dipastikan agen), modal Buat resi menampilkan pilihan wajib **Cara bayar: COD / Transfer (sudah
  lunas)** tanpa bawaan, dengan saran dari chat ("COD", "C0D", "cod min", "tf aja", "pakai transfer"). Tombol Buat
  resi nonaktif sampai dipilih; pilihannya disimpan ke lead sebagai sudah dipastikan. Transfer (atau bayar lainnya)
  tanpa `paid_at`/`payment_proof_at` menampilkan "Pembayaran transfer belum dikonfirmasi" dan butuh centang "Saya
  sudah memastikan transfer pembeli masuk". Aksi massal melewati lead yang cara bayarnya belum dipastikan atau
  transfernya belum dikonfirmasi, dan menyebut namanya. Membaca ulang chat lama tidak mengubah cara bayar yang sudah
  dipastikan agen; pesan baru yang menyebut cara bayar lain membuatnya ditanyakan lagi.
- Tombol **Buat resi** di modal selalu tombol utama. Bila belum bisa dipakai, alasannya tertulis tepat di atasnya
  (mis. "Pilih cara bayar dulu", "Kode pos harus 5 angka", masalah dari penyedia). Bila tetap ditekan, atau isian
  ditolak, muncul notifikasi berisi daftar kesalahan, dan penghentian dicatat sebagai warning (id lead saja).
- Nomor HP pengirim dan penerima dikirim ke Everpro sebagai `62…` tanpa "+" atau spasi (08…, +62… dan 8… diubah).
  Everpro menolak format lain walau dokumentasinya menyebut 08 boleh. Nomor yang bukan 10–15 angka ditolak di modal
  tanpa memanggil Everpro.
- Everpro mengabaikan `client_order_no` kita (JL-…) dan mencatat order dengan nomornya sendiri (`TRD…`); jawaban order
  v2 bisa `"data": null`. Karena itu, setelah order v2 JITU LEAD mencari order baru di `GET /shipment/v1/orders` (2
  halaman terbaru): nomor HP penerima (62…), COD/bukan, total COD, tanggal order sejak kiriman dibuat, lalu isi paket
  dan kurir. Bila daftar Everpro hanya memberi tanggal (tanpa jam), pembandingannya per hari: hari kiriman dibuat sampai
  2 hari sesudahnya. Bila beberapa order sama-sama cocok dan tidak ada yang lebih unggul, tidak ada yang dipilih
  otomatis: kiriman masuk Perlu tindakan dan **Coba lagi** meminta agen memilih order yang benar.
  Kiriman yang menunggu resi dicocokkan ulang otomatis tiap 10 menit (`shipping:fix-everpro-orders --waiting --apply`). Order yang sudah dipakai kiriman lain tidak pernah diambil. `shipment_order_no` disimpan sebagai nomor
  order Everpro (`provider_order_no`, terlihat dan bisa dicari di menu Pengiriman), dan `awb_number` sebagai resi.
  Generate, batal dan cek order memakai nomor TRD itu; label dan lacak memakai nomor resi. Ongkir, biaya COD, dana cair
  (`total_cod_disbursement`) dan cashback ikut disimpan dan tampil di kolom **Biaya**. `label_url` di daftar itu
  kosong, jadi label diambil lewat `GET /shipment/v1/orders/{awb}/label`.
- Bila resi belum ada di daftar, `/generate` dipanggil sekali per nomor TRD dengan body `{}` (body kosong ke Everpro
  selalu objek, bukan `[]`). Daftar order lalu dicek lagi tiap 2 menit sampai 30 menit, kecuali callback lebih dulu
  membawa nomornya. Selama menunggu, kiriman ada di tab **Menunggu resi**
  dengan status "Menunggu nomor resi". Bila setelah 30 menit nomor resi belum ada, kiriman pindah ke **Perlu tindakan**
  dan agen diberi tahu. **Coba lagi** pada kiriman yang sudah dipesan hanya meminta nomor resi lagi, tanpa membuat
  order baru di Everpro.
- Kiriman yang ditolak penyedia (status gagal, belum ada order) bisa dikirim ulang lewat **Coba lagi** di lead, Inbox,
  atau tab Perlu tindakan. Pengiriman ulang memakai rincian yang tersimpan (ongkir, COD, isi, berat, catatan) dan
  nomor order yang sama, dan tidak pernah membuat kiriman aktif kedua.
- **Rincian paket** di modal bisa diubah sebelum resi dibuat. Isian yang kosong memakai hitungan, yang terlihat samar di
  tiap isian. Yang bisa diubah: ongkir ditagih ke pembeli (dengan saran hasil promo dan tombol **Pakai promo**), total
  COD, isi paket, nilai barang, jumlah dan varian (pesanan satu produk), berat, dimensi, catatan untuk kurir, dan
  asuransi. Pratinjau, subsidi penjual dan peringatan dihitung ulang saat isian berubah. Ada peringatan bila ongkir
  tercatat di lead berbeda dari hitungan promo, dan bila total COD berbeda dari harga × jumlah + ongkir. Nilai yang
  dipakai disimpan ke lead (ongkir, total, jumlah, varian) dan ke kiriman, dengan aktivitas
  "Rincian resi diubah agen: …".
- Promo ongkir: `shipment_price` ke Everpro selalu ongkir asli tarif terpilih; `cod_price` = harga x jumlah + ongkir yang
  ditagih ke pembeli setelah promo ongkir produk (ongkir yang tercatat di lead, atau ongkir Everpro dikurangi promo bila
  belum pernah dihitung). Pratinjau menampilkan ongkir asli, potongan/subsidi penjual, cashback Everpro dan total COD.

## Resi otomatis

Pengaturan & Alat > Pengaturan pengiriman > **Resi otomatis** (mati secara bawaan). Bila aktif, lead yang masuk **tahap pemicu**
(bawaan "Dikemas & dikirim"), baik dipindah AI maupun agen, dijadwalkan resinya setelah **jeda** (bawaan 30 menit).
Selama jeda, Inbox dan halaman lead menampilkan "Resi otomatis dalam N menit · Batalkan". `shipping:auto-resi`
(terjadwal tiap menit) membuat resi yang jedanya sudah lewat, setelah memeriksa ulang semua syarat:

- Cara bayar jelas dan dipastikan agen: COD, atau transfer dengan `paid_at`/`payment_proof_at`.
- Alamat lengkap: RT/RW atau patokan, kelurahan, kecamatan, kota, provinsi, kode pos; dan kelurahan yang ditemukan
  Everpro punya kode pos yang sama dengan lead. Ragu = tidak otomatis.
- Produk ada di katalog dengan berat, jumlah dan varian terisi. Kurir pilihan pembeli bila ada (harus tersedia di
  tarif), selain itu layanan bawaan.
- Belum ada kiriman aktif (tidak pernah dobel) dan lead tidak ditandai dicurigai spam.
- Belum melewati **batas harian** (bawaan 50) dan nilai COD tidak di atas **batas COD per paket** (bawaan
  Rp1.000.000). Selebihnya dibuat manual.

Lead yang tidak memenuhi syarat tetap manual; alasannya dicatat di lead (`auto_shipment_note`) dan terlihat di kolom
**Resi** serta filter **Kesiapan resi: Siap resi / Perlu dilengkapi** di daftar lead. Galat penyedia (mis. saldo kurang)
tidak dicoba ulang: lead bertanda "Resi gagal dibuat" dan pemilik lead (atau admin) mendapat notifikasi. Tiap resi
otomatis dicatat sebagai aktivitas "Resi dibuat otomatis" dengan ongkir asli, ongkir ditagih, subsidi dan COD.

Ringkasan harian: pukul 07.00 waktu toko admin dan leader mendapat notifikasi "Ringkasan pengiriman" (resi otomatis
kemarin, total COD, gagal, perlu dilengkapi, belum dicetak, perlu tindakan). Laporan harian WhatsApp toko retail yang
memakai penyedia pengiriman memuat blok **📦 Pengiriman** yang sama.

## Menu Pengiriman

- **Label disimpan** saat resi terbit: PDF diunduh lewat antrean (`SaveShipmentLabel`, maks. 5 kali dengan jeda
  bertambah) ke `storage/app/private/labels/{tenant}/{tanggal}/{resi}.pdf`. Gagal terus = "Label belum tersedia" di tab
  Perlu tindakan, dengan tombol **Ambil ulang label**. Cetak memakai file tersimpan, lalu penyedia bila belum ada.
  Disimpan 90 hari (`carriers.label_store_days`), lalu dihapus `shipping:labels-prune`.
- Tab: **Belum dicetak** (bawaan, terlama dulu), **Sudah dicetak, menunggu dijemput**, **Gagal dijemput**, **Dalam
  perjalanan**, **Gagal dikirim**, **Perlu tindakan** (retur yang sudah kembali, label gagal, resi gagal), **Selesai**, **Dibatalkan**,
  masing-masing dengan jumlah. Filter tanggal, kurir, COD/transfer, produk; cari nama, HP, resi. Di HP tab turun baris,
  tanpa gulir ke samping.
- **Gagal dijemput** (badge merah, `Shipment::scopeTab('pickup_failed')`): kiriman `state` shipped, belum final,
  berstatus `pickup_failed`, sudah dicetak maupun belum. Paket ini tidak lagi masuk **Perlu tindakan** (tidak dihitung
  dua kali), tetapi `ShipmentStatus::ACTION` tidak berubah: ringkasan pengiriman, laporan harian, dan peringatan
  menghitung lewat `Shipment::scopeActionNeeded()`, yang tetap memuat gagal dijemput. Urut dari yang paling lama gagal:
  `shipments.pickup_failed_at` = kejadian `pickup_failed` pertama di `events` sejak kejadian terakhir dengan status lain
  (diisi hook `saving` model; kosong lagi begitu status berubah). Kolom **Gagal dijemput sejak** (tanggal dan berapa hari)
  dan **Alasan kurir** (`status_reason`, atau deskripsi kejadiannya). **Salin daftar resi** (semua paket tab ini menurut
  filter, pencarian, dan hak akses) atau **Salin daftar resi terpilih**: jendela dengan teks siap tempel dan tombol Salin,
  satu baris per paket (resi, kurir, nama pembeli, tanggal gagal), dikelompokkan per kurir, tanpa HP atau alamat. Cetak
  per baris, terpilih, dan **Cetak semua yang belum dicetak** (di tab ini: hanya paket tab ini) tersedia; paket tetap di
  tab ini setelah dicetak sampai statusnya berubah, dibatalkan, atau final. Tautan di panel lead Inbox membuka tab ini
  (`?tab=pickup_failed`).
- **Gagal dikirim** (Prompt V, badge merah, `Shipment::scopeTab('delivery_failed')`): kiriman `state` shipped, belum
  final, berstatus `delivery_failed` atau `returning`. Keluar dari **Perlu tindakan** seperti Gagal dijemput;
  `scopeActionNeeded()` (ringkasan, laporan harian, peringatan, filter "Gagal antar" Pipeline) tetap menghitungnya.
  Urut dari kegagalan tertua: `shipments.delivery_failed_at` = kejadian `delivery_failed`/`returning` pertama di
  `events` (antar ulang yang gagal lagi tidak menggeser tanggal), diisi hook `saving`, kosong lagi begitu status
  bukan gagal/retur, dan diisi ulang dari `events` (atau `tracked_at`/`updated_at`) di migrasi
  (`Shipment::backfillDeliveryFailedAt()`). Kolom: pembeli, No. HP (membuka chat Inbox), resi, kurir, COD/total,
  alasan kurir terakhir, percobaan antar (`Shipment::deliveryAttempts()`: berapa kali masuk `delivery_failed`), gagal
  antar sejak, follow up otomatis (`parcel_follow_ups`: Mati, Belum mulai, Aktif · N pesan, Berhenti: alasan), catatan
  CS terakhir. Aksi per baris: **Buka chat**, **Catat tindak lanjut** (`App\Shipping\Shipments\DeliveryFailures`:
  antar ulang diminta, alamat diperbarui, pembeli menolak, tidak bisa dihubungi, plus penyebab terstruktur
  `shipments.return_cause` buyer/courier/address/other dan catatan; juga tersedia untuk paket `returned` di Perlu
  tindakan), **Salin data untuk kurir** (resi, penerima, HP, alamat, COD, alasan, tindak lanjut; juga untuk baris
  terpilih). Tidak ada pesan ke pembeli dan tidak ada panggilan ke penyedia dari tab ini. Paket gagal antar hanya
  ditangani di tab ini: Inbox tidak memberi tanda, angka, atau rincian apa pun untuknya (Prompt AQ, 3-12-2026).
- **Jemput ulang otomatis belum ada.** Dokumen ini hanya menyebut endpoint lokasi, `/shipment/v2/rates`,
  `/shipment/v2/orders`, `GET /shipment/v1/orders` dan `/shipment/v1/orders/{awb}/label`; `EverproCarrier` juga memakai
  `/shipment/v1/pickup-times` (jadwal jemput saat membuat order), generate, awb, track, dan cancel. Tidak ada fungsi
  resmi untuk meminta jemput ulang order yang gagal dijemput, jadi tidak dibuat (periksa 28-11-2026). Jemput ulang
  diminta lewat dashboard Everpro atau kurir sampai Everpro memberi endpoint resminya.
- **Batalkan** (per baris, dan **Batalkan terpilih** untuk banyak baris) membatalkan kiriman baris itu, bukan kiriman
  terbaru lead, lewat `Shipments::cancel()` dengan nomor order penyedia baris itu. Hanya bila `Shipment::cancellable()`:
  belum diambil kurir (status kosong, resi terbit, atau gagal dijemput) atau masih menunggu saldo; bukan resi yang
  ditautkan manual. Kolom **Alasan** (bawaan "Dibatalkan toko") dikirim ke penyedia dan dicatat di aktivitas lead.
  Kiriman yang sudah diambil kurir tidak punya tombol ini; tooltip statusnya: "Sudah diambil kurir: hubungi penyedia".
  Hak akses sama dengan **Batalkan kiriman** di lead dan Inbox: siapa pun yang bisa melihat kirimannya (agen hanya
  kiriman lead miliknya).
- **Hapus** (per baris, dan **Hapus terpilih**) hanya untuk admin dan team leader, dan hanya kiriman yang tidak lagi
  aktif di penyedia (`Shipment::deletable()`): dibatalkan; gagal sebelum diterima penyedia (tanpa `order_id`, nomor
  order penyedia, dan resi); atau resi yang ditautkan manual. Tidak memanggil API penyedia. Baris di-*soft delete*
  (`deleted_at`, `deleted_by`): hilang dari semua tab, hitungan, laporan, pelacakan, `latestFor()`, dan resi otomatis,
  tetapi tetap tersimpan sehingga nomor pesanannya (`client_order_no`) tidak pernah dipakai ulang. Pesan status
  kiriman yang masih menunggu dilewati ("Kiriman dihapus"), dan aktivitas lead mencatat "Kiriman X dihapus dari daftar
  oleh {nama}". Setelah itu lead bisa dibuatkan resi baru.
- Aksi massal memproses tiap baris sendiri, paling banyak 50 sekali jalan; baris yang tidak memenuhi syarat atau gagal
  dilewati tanpa menghentikan sisanya, dengan ringkasan seperti "3 dibatalkan, 2 dilewati (sudah diambil kurir)".
- **Cetak semua yang belum dicetak (N)** membuat satu PDF urut tabel, opsional dengan halaman pertama daftar
  pengemasan, dan menandai `printed_at`/`printed_by`. Juga **Cetak label terpilih**, **Cetak**/**Cetak ulang** per baris
  (jumlah cetak dihitung) dan **Tandai sudah/belum dicetak**. **Riwayat cetak** menyimpan tiap cetakan dengan tautan
  unduh ulang selama filenya masih ada.
- Chip "Belum dicetak" di Inbox dan halaman lead, angka di menu, dan di laporan harian.
- Admin dan leader melihat semua kiriman; agen hanya kiriman lead miliknya. File label hanya bisa diunduh anggota toko.

## Promo ongkir per produk

- Produk > tab **Iklan & promo** > **Promo ongkir** (toko saja): jenis (potongan Rp, gratis ongkir, ongkir maksimal Rp),
  tujuan (semua, Pulau Jawa & Bali, luar Jawa & Bali, provinsi tertentu), minimal jumlah, nama promo opsional.
- Dipotong di satu tempat (`Shipping::quote` lewat `ShippingPromos`), jadi jawaban AI (`cek_ongkir`), pesanan yang
  dicatat (`shipping_cost`, total) dan Buat resi memakai angka yang sama. Satu promo per pesanan: yang paling hemat,
  tidak pernah di bawah nol. Hasil tool memuat `ongkir_normal`, `potongan_ongkir` dan `promo_ongkir`; catatan pesanan
  menyebut ongkir normal dan promonya.
- Pesanan yang sudah tercatat sebelum promo diisi tidak berubah sendiri: catat ulang ongkirnya.
- Nomor pesanan `JL-{agensi}-{lead}-{n}` tetap per pesanan: klik dobel atau coba ulang tidak membuat pesanan dua kali.
- Order lalu generate AWB berjalan lewat antrean (coba ulang terbatas bila Everpro sibuk; saldo kurang atau alamat
  ditolak langsung diberitahukan ke agen). Resi yang terbit (dari order atau callback AWB) menjalankan alur resi yang
  sudah ada: resi dikirim ke pembeli lewat WhatsApp sekali, lead pindah ke Dikemas & dikirim.

## Status dan pesan ke pembeli

Status Everpro dinormalkan di `config/carriers.php` (`everpro.status_map`) menjadi: `awb_created`, `picked_up`,
`in_transit`, `out_for_delivery`, `delivery_failed`, `delivered`, `returning`, `returned` (serta `cancelled`). Kode yang
tidak dikenal hanya dicatat di riwayat paket. Status yang lebih awal yang datang terlambat diabaikan.

Teks per status diatur di **Pengaturan & Alat > Pengaturan pengiriman > Pesan status kiriman** (aktif/nonaktif + teks; variabel `{nama}`,
`{produk}`, `{resi}`, `{kurir}`, `{link_lacak}`, `{alasan}`, `{cod_total}`, `{agensi}`). Variabel tak dikenal tidak
pernah terkirim mentah: baris "Label: {variabel}" dihapus, selain itu diganti "-".

| Status | Bawaan |
| --- | --- |
| Diambil kurir | Aktif |
| Dalam perjalanan | Nonaktif |
| Sedang diantar | Aktif; teks COD menyebut uang yang perlu disiapkan |
| Gagal diantar | Aktif; agen pemilik lead diberi notifikasi lonceng dan email, chat diberi chip merah "Perlu tindakan" |
| Diterima | Aktif; lead pindah ke Selesai lewat Otomatisasi tahap (aturan "Setelah resi dikirim → Selesai") |
| Dikembalikan / sudah kembali | Tidak pernah ke pembeli; catatan di lead dan notifikasi agen. Lead tidak dibatalkan otomatis. |
| Resi terbit | Memakai pesan resi yang sudah ada (tidak dobel) |

Aturan kirim: sekali per status per resi; jam 21.00 sampai 05.00 (zona waktu agensi) pesan menunggu sampai 05.00;
"sedang diantar" yang harinya sudah lewat tidak dikirim. Pesan lewat nomor WhatsApp pemilik lead (RouteSelector),
tampil di Inbox sebagai "· Status kiriman", tanpa pesan perkenalan nomor.

Cadangan: `shipping:track` tiap 2 jam melacak massal resi yang belum selesai dan memicu pesan yang sama bila callback terlewat.

## Resi yang dibuat di luar JITU LEAD

Resi yang dibuat manual (mis. di aplikasi atau dashboard Everpro) bisa dihubungkan ke lead:

- **Hubungkan resi** (menu ⋯ Inbox dan tombol **Pengiriman** di halaman lead): nomor resi, kurir, **Cara bayar**
  (COD/Transfer) dan **Total COD**. Dibuat kiriman dengan sumber `manual` tanpa order Everpro (tidak bisa dibatalkan dari
  JITU LEAD), nomor resi dan kurir diisi ke lead, lalu resi langsung dilacak sekali.
- **Cara bayar, total COD dan kurir** (`App\Shipping\Shipments\LinkPayment`, Prompt T 29-11-2026). Sebelumnya
  `Shipments::link()` tidak mengisi `is_cod`, `cod_amount` dan `charged`, sehingga kiriman COD tampil "Transfer" (kolom
  dan filter Bayar, total COD, `text_cod`/`{cod_total}`, label, ringkasan), dan kurir kosong diisi "JNE". Sekarang:
  1. Saat nomor resi diketik, order dengan nomor itu dicari di `GET /shipment/v1/orders` (endpoint yang sama dengan
     pencocokan TRD; 4 halaman terbaru, `awb_number`, atau `shipment_order_no` untuk TRD…). Bila ketemu, `is_cod`,
     `total_cod` dan `courier_detail` order itu mengisi formulir; ongkir, biaya COD, dana cair, cashback dan nomor order
     Everpro ikut disimpan.
  2. Bila tidak ketemu (atau daftar Everpro tidak bisa dibaca, dengan pesan), formulir terisi dari lead: `payment_type`
     (cod = COD; transfer/lainnya = Transfer) dan total `deal_value`, atau harga × jumlah + ongkir. Kurir dari kurir lead.
  3. Cara bayar lead kosong: tidak dianggap transfer, CS wajib memilih. COD wajib dengan total > 0. Kurir wajib; tidak
     pernah diisi "JNE" sendiri.
  4. Bila Everpro dan lead berbeda (cara bayar atau total), atau isian berbeda dari Everpro/lead, atau pola resi tidak
     cocok dengan kurir (`SPXID…` Shopee Express, `JP`/`JX` + 10 angka J&T, `NLID…` Ninja, `IDE…` ID Express), peringatan
     tampil dan CS mencentang "Saya sudah memeriksa perbedaan di atas" sebelum menyimpan. Data lead tidak pernah diubah.
  5. Kiriman menyimpan `charged` = ongkir lead dan `request.payment_source` (`everpro`, `lead`, atau `cs` bila CS mengubah).
     Riwayat lead mencatat "Cara bayar: COD Rp… (data order Everpro)" beserta peringatannya.
- **Ubah cara bayar** (Pengiriman, per baris, hanya admin, hanya resi manual): mengoreksi cara bayar dan total COD
  kiriman. Hanya kiriman yang berubah: tidak ada pesan, tahap dan data lead tetap; riwayat lead mencatat koreksinya.
  Modal menampilkan data pembanding dari Everpro atau lead.
- **Isi ulang data lama**: `php artisan shipping:fill-linked-payment` (mode periksa: hanya menampilkan; `--apply` untuk
  menyimpan; `--tenant=<id>`; `--pages=20` halaman daftar order Everpro). Hanya resi manual tanpa
  `request.payment_source` (dihubungkan sebelum perubahan ini). Sumber: order Everpro (nomor order atau resi), lalu lead.
  Kurir hanya diganti bila Everpro menyebut merek lain. Baris tanpa sumber (tidak ada di Everpro dan cara bayar lead
  kosong, atau COD tanpa total) dibiarkan dan dilaporkan; resi yang polanya tidak cocok dengan kurirnya hanya dilaporkan.
  Tidak mengirim pesan, tidak mengubah tahap, tidak mengirim event ke Meta, data lead tetap. Log hanya berisi jumlah.
  `shipping:fix-everpro-orders` juga mengisi cara bayar dari order Everpro saat mengganti TRD… ke resi asli.
- **Impor resi** (daftar Lead): unggah ekspor CSV/XLSX. Kolom ditebak dari judulnya dan bisa diganti. Baris dicocokkan
  lewat nomor HP penerima (dinormalisasi). Bila ada beberapa lead dengan nomor itu, yang di tahap Dikemas & dikirim tanpa
  resi diutamakan. Baris yang ragu atau tidak cocok dipilih manual atau dilewati, dan hanya baris yang dipilih yang disimpan.
  Kolom **Bayar** per baris memakai aturan yang sama dengan Hubungkan resi (order Everpro dengan nomor resi itu, lalu lead
  yang dipilih), bisa diubah, dengan peringatan bila berbeda. Baris tanpa cara bayar ditolak dengan alasannya. Kolom kurir
  boleh kosong bila order Everpro menyebut kurirnya; tidak ada lagi bawaan JNE.
- **Pesan ke pembeli**: opsi "Kirim nomor resi ke pembeli sekarang" bawaannya mati. Status yang sudah lewat saat resi
  dihubungkan hanya dicatat sebagai riwayat; pembeli hanya mendapat pesan untuk perubahan status sesudahnya. Bila paket
  sudah diterima saat dihubungkan, lead dipindah ke Selesai tanpa pesan (opsi, bawaan aktif, lewat aturan "paket
  diterima" di Otomatisasi tahap). Tanggal masuk tahapnya disamakan dengan tanggal diterima, sehingga follow-up ulasan
  yang waktunya sudah lewat tidak terkirim.
- **Pelacakan**: `shipping:track` melacak resi manual satu per satu. Bila Everpro tidak mengenali resinya (404/400, atau
  tanpa status maupun riwayat), percobaan dihitung. Setelah 3 kali, resi ditandai "tidak bisa dilacak" di lead dan
  pelacakan otomatis berhenti.
- **Validasi**: satu resi hanya untuk satu lead per agensi, dan formatnya 8–30 huruf/angka dengan minimal 4 angka.
- **Nomor TRD…** adalah nomor order Everpro, bukan resi. Bila diketik atau diimpor, JITU LEAD mencarinya di daftar
  order Everpro dan menyimpan nomor resi aslinya (kurir dari Everpro), dengan TRD sebagai nomor order Everpro. Bila
  order itu tidak ada atau resinya belum terbit, baris ditolak dengan alasannya.
- **Perbaikan data lama**: `php artisan shipping:fix-everpro-orders` (uji coba; tambahkan `--apply` untuk menyimpan,
  `--tenant=<id>` untuk satu agensi). Resi impor yang berisi TRD… diganti nomor resi asli di kiriman dan lead tanpa
  pesan ke pembeli, dan pelacakannya dimulai lagi. Kiriman otomatis yang belum punya resi dicocokkan dengan daftar
  order Everpro, lalu lewat alur resi biasa (satu pesan resi ke pembeli, label disimpan, masuk Belum dicetak). Log
  hanya berisi jumlah. **Coba lagi** di Perlu tindakan melakukan pencocokan yang sama untuk satu kiriman; kiriman gagal
  yang ternyata sudah tercatat di Everpro tidak dipesan dua kali.

## Alamat dari chat

Data pesanan yang ditulis pembeli di chat masuk ke lead, baik saat AI aktif maupun saat chat ditangani CS
(`App\Leads\ChatShippingDetails`, tanpa AI):

- Format order (`Nama:`, `Alamat:`, `Warna:`, `Jumlah:`, `Pembayaran:`, `Produk:` …), alamat yang diketik utuh, dan
  tambahan sesudahnya (RT/RW, patokan setelah ditanya patokan, nomor rumah, kelurahan, kecamatan, kota, kode pos)
  memperbarui nama, alamat, `shipping_address_parts`, provinsi, varian, jumlah, cara bayar, dan produk (bila belum ada).
- Tambahan melengkapi alamat yang sudah ada; alamat lengkap yang berbeda menggantikan yang lama, dan yang lama dicatat
  di aktivitas lead ("Alamat diperbarui dari chat … Alamat sebelumnya: …"). Isi alamat tidak ditulis ke log server.
- Bagian alamat dicocokkan ke data wilayah yang diimpor (`regions:import`) untuk melengkapi kecamatan, kota, provinsi
  dan kode pos. Alamat yang dicatat AI (`catat_pesanan`) juga dipecah ke bagian-bagiannya.
- Lead yang masuk Dikemas & dikirim dengan alamat belum lengkap: seluruh chat-nya dibaca sekali.
- Setelah resi terbit, chat tidak lagi mengubah data lead.
- Data lama: `php artisan leads:extract-shipping --tenant=quicker-sport` (pratinjau: tidak menyimpan apa pun; hanya
  menampilkan nomor lead, 4 digit akhir HP, dan bagian yang terisi). Tambahkan `--apply` untuk menyimpan. Bawaan
  tahap Order masuk, Menunggu pembayaran dan Dikemas & dikirim; `--stage=shipping` (atau nama tahap) untuk memilih,
  `--all` juga lead yang alamatnya sudah lengkap.

## AI

Pertanyaan posisi paket ("sampai mana", "kapan sampai", "resinya") dijawab dari status tersimpan (dilacak ulang dulu bila
lebih dari 2 jam). AI tidak boleh menyebut perkiraan tiba; jawaban yang menyebut estimasi yang tidak ada di data kurir
diserahkan ke agen. Tanpa resi atau data pengiriman, chat langsung diserahkan ke agen.

### Zona "Konfirmasi admin" lewat Everpro

A zone marked **Konfirmasi admin** (for example "NTB, NTT, Maluku, Papua") is priced from Everpro by any shop with an
active Everpro account, whether its price source is the zone table or Everpro. The code path is `Shipping::quote` →
`EverproShippingRates::forAdminZone`.

It prices from Everpro only when all of these hold:

- the quote is for the chat lead's own city;
- that lead's Everpro place is certain (`provider_location_state = exact` for the current address). A lead that
  was not matched yet is matched first.

The rate uses the place's postal code and kelurahan and the order's weight, the same as Buat resi. The shop's primary
courier is used. When Everpro has no rate for it, another courier of the shop is used, for example SiCepat REG or SPX.
The product's shipping promo is then taken off as for any zone, for example "Potongan ongkir Rp 30.000 (luar Jawa &
Bali)". The order records `shipping_cost_source = everpro`, and the activity says "Ongkir dari Everpro".

The zone's `confirm_admin` flag is never removed. It is still the fallback, and the agent sees the reason in the
`ai_handoff` activity ("Ongkir ke tujuan ini perlu dikonfirmasi admin: …"):

| Case | Reason (`ShippingQuote::adminReason`) |
| --- | --- |
| Everpro fails, times out, or answers with an error | `Everpro gagal atau tidak merespons saat cek ongkir` |
| The place is not certain, the quote is for another city, or there is no lead | `lokasi tujuan belum dikenali persis di Everpro` |
| Everpro has no service of the shop's couriers there | `Everpro tidak punya layanan kurir toko ke tujuan ini` |

In each case the buyer gets `GenerateAiReply::SHIPPING_CHECK_REPLY` ("ongkir ke alamat kakak sedang kami cek dulu").

A shop without an Everpro account is unchanged: it gets the same "konfirmasi admin" quote with no reason and a silent
handoff. A zone without the flag (Jawa, for example) keeps its zone price.

### "Hanya pakai tarif Everpro (tanpa tarif cadangan)"

A setting under Pengaturan & Alat > Pengaturan pengiriman, shown only when the price source is Everpro: `tenants.shipping.everpro_strict`
(boolean, default `false`, no migration). Off, everything above is unchanged, the zone fallback included. On,
`Shipping::quote` calls `EverproShippingRates::strict` instead of the provider, and the zone table is never a price:

| Address | Result |
| --- | --- |
| No city, or no usable kode pos, kelurahan or kecamatan (an Everpro match noted "alamat belum ada kode pos atau kelurahan") | `tujuan_belum_jelas`: the AI asks for kecamatan and kelurahan, names no amount, no handoff |
| The lead's place is certain (`exact`), or the kelurahan is uncertain but the kecamatan and city match places with one postal code (or the lead's own postal code) | Everpro's price |
| City, kecamatan or kelurahan not found, Everpro's province differs, or the match is `none` | `perlu_konfirmasi_admin` with `kota, kecamatan, atau kelurahan tujuan tidak ditemukan di Everpro` (or the province reason) |
| Everpro fails or is slow (`shipping.everpro.timeout`): tried once more | then `Everpro gagal atau tidak merespons saat cek ongkir` |
| The primary courier does not serve the place | another shop courier Everpro serves there; none: `Everpro tidak punya layanan kurir toko ke tujuan ini` |
| No active Everpro account or no Everpro origin | `akun Everpro belum aktif` / `lokasi asal Everpro belum diatur` |

Several postal codes in the kecamatan and no certain kelurahan: asked again (kelurahan). Every admin case hands the
chat to CS with `SHIPPING_CHECK_REPLY`, and the reason shows in the `ai_handoff` activity in Inbox. A "konfirmasi
admin" zone still goes through `forAdminZone`. The shipping promo is taken off as before.

Callers without a lead (the order form, the welcome message, Inbox "Hitung ongkir") price by the postal code or the
kelurahan they have. The form shows "Ongkir dihitung setelah kecamatan dan kelurahan dipilih." while the address is
incomplete and "Ongkir akan dikonfirmasi lewat WhatsApp." when Everpro cannot price it. The welcome message then says
nothing about shipping.

**Free shipping while the place is uncertain (Prompt AO, Kota Bogor, leads #1283/#1290).** When the lead's own
address is complete but its Everpro match is `multiple` or `none` (not "alamat belum ada kode pos atau kelurahan"),
and a product's promo makes shipping to the destination province free (`ShippingPromos::free`: type `free`, or `cap`
Rp0), `strict` returns an OK quote with Rp0 for each courier asked, promo label kept, `sourceNote`
`EverproShippingRates::FREE_UNCERTAIN_NOTE`, without asking Everpro. The buyer pays nothing for shipping whatever
Everpro charges; Everpro's price is the shop's cost, settled when CS picks the place in Buat resi (resi otomatis keeps
waiting for `exact`). A promo that is not fully free (a fixed discount outside Java) has no base price to take off:
unchanged.

**Matching (`ProviderLocations::find`).** For a `multiple` result, the candidates are compared with the form's postal
code and kecamatan: exactly one fit is picked (`exact`, note "Dipilih otomatis: kode pos"); none or several stay
`multiple`. A form kecamatan that none of the postal code's places has (lead #1290: Bogor Barat with Gunung Sindur's
16340) stays `multiple` with the note `kecamatan "…" tidak cocok dengan kode pos …`, and `match()` writes the lead note
"Alamat perlu dicek: …" and sends "Alamat perlu dicek CS" to the admins and the lead's owner, once per address. The
address itself is never changed.

For the lead's own city, a cost already on the lead is kept (`Shipping::keptCost`): a cost CS typed
(`shipping_cost_source` null, source label "isian manual CS") always wins over a new price and stays null; a cost the
buyer already agreed to (`everpro`, `zone`) is kept when Everpro cannot price it now, so `RecordOrder` is not blocked.
A different city or another courier asked is priced again.

## Angka Pengiriman sesuai keadaan nyata (Prompt BC)

**Percobaan resi gagal yang sudah tidak berarti.** Kiriman `failed` tanpa `order_id`, `provider_order_no` dan resi
(syarat `Shipment::deletable()`, `Shipments::staleAttempt`) disingkirkan otomatis (soft delete, seperti tombol Hapus,
dengan satu catatan di lead "Percobaan resi gagal … disingkirkan dari daftar otomatis: …") saat:

- kiriman lain lead itu mendapat resi (dibuat ulang lewat Buat resi/resi otomatis, `Shipments::awbIssued`), atau resi
  dihubungkan (`Shipments::link`, juga Impor resi);
- lead pindah ke tahap kalah (Batal; hook `saved` di `Lead`).

Kiriman yang punya order, nomor order Everpro, atau resi tidak pernah disentuh. Data lama tidak diubah lewat migrasi.

**Bukti transfer menunggu dicek.** Bila **staf** membuat resi (Buat resi, Buat resi massal) atau menghubungkan resi
(Hubungkan resi, Impor resi) untuk pesanan non-COD yang `payment_proof_at` terisi dan `paid_at` kosong, jalur tombol
"Pembayaran diterima" dijalankan (`StageAutomation::paymentReceived`, syarat `canConfirmPayment` sama dengan tombolnya)
dan activity mencatat "(dari pembuatan resi …)" / "(dari resi … yang dihubungkan)". Dialog Buat resi dan Hubungkan resi
menyebutkan ini sebelum tombol ditekan; Buat resi massal dan Impor resi menulisnya di keterangan. Resi otomatis dan
sistem (tanpa staf) tidak pernah menandai lunas. Tombol "Pembayaran diterima" juga ada di baris daftar lead dan di baris
"Bukti transfer menunggu dicek" pada Perlu ditindak (5 bukti terlama, `PaymentReceivedAction`).

**"Invalid sign key" dari Everpro.** Ongkir `/v2/rates` memberi `signed_key` per layanan; `/v2/orders` memeriksanya
terhadap beberapa field order (pesannya menyebut user id, lokasi pengirim/penerima, dimensi, package type id, asuransi,
"shipment pri…", lalu terpotong). Penyebab pasti untuk shipment 153, 182, 234 dan 308 **belum bisa dipastikan** dari
kode saja. Yang terlihat di kode:

- Pratinjau Buat resi mengirim `cod_price` = nilai barang + `leads.shipping_cost` (0 bila kosong), sedangkan order
  mengirim `cod_price` = nilai barang + ongkir ditagih (bila `shipping_cost` kosong: ongkir setelah promo). Bila
  `cod_price` termasuk field tanda tangan, lead COD tanpa ongkir tercatat akan selalu ditolak; apakah termasuk tidak
  diketahui (pesan Everpro terpotong).
- `signed_key` dipakai lagi tanpa diperbarui saat order dikirim belakangan: percobaan ulang karena Everpro sibuk
  (30 detik s.d. 10 menit), menunggu saldo, dan Coba lagi. Masa berlakunya tidak didokumentasikan.
- Lokasi pengirim dibaca dari Pengaturan saat order dibuat, bukan saat ongkir diambil.

Perbaikan (`Shipments::place` → `freshRateAfterSignKey`): bila `/v2/orders` menolak dengan "Invalid sign key", kiriman
belum punya order id, nomor Everpro, maupun resi, dan daftar order Everpro tidak memuat order pembeli itu sejak kiriman
dibuat, layanan yang sama diambil ongkirnya lagi **dengan nilai yang persis sama dengan order** (termasuk `cod_price`),
`signed_key` baru disimpan, dan order dikirim sekali lagi. Hanya sekali per kiriman (`request.sign_key_retry`); bila
gagal lagi kiriman gagal seperti biasa. Hasilnya dicatat di lead dan sebagai warning `Everpro invalid sign key`
(outcome, harga sebelum/sesudah, field ongkir yang berubah, umur ongkir dari `request.rated_at`) supaya penyebabnya bisa
dipastikan dari kejadian berikutnya.

## Keamanan

Kredensial dan token tidak pernah ditulis di kode, tes, atau log. Token Everpro disimpan terenkripsi di cache per agensi
dan diperbarui sebelum kedaluwarsa (401 → token baru sekali). Log hanya memuat id agensi, jalur API tanpa nomor resi,
kode status, dan pesan galat Everpro, tanpa data pembeli.

## Catatan untuk pengembang

Dokumentasi Everpro tidak mencantumkan semua bentuk jawaban (ongkir v2, pelacakan massal, daftar `tracking_code`).
`EverproCarrier` membaca nama field yang terdokumentasi lebih dulu, lalu alternatif umum. Bila di sandbox ada field
atau kode status yang berbeda, sesuaikan `EverproCarrier` dan `everpro.status_map`; bagian lain tidak perlu diubah.
