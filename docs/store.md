# Toko online (tahap 1)

Prompt AA, 30-11-2026. Pilot: satu agensi retail di `quicker.id`. Multi-agensi sejak awal; saklar toko **mati**
untuk semua agensi dan hanya pengelola yang menyalakan. Domain, DNS, nginx, dan SSL: [store-domain.md](store-domain.md).
Panduan pengguna: tutorial "Toko online" (`resources/tutorials/toko-online.php`).

Tidak termasuk tahap 1: pembayaran otomatis dan halaman cek pesanan (tahap 2), afiliasi (tahap 3). Akun pembeli (tidak wajib) ditambah di Prompt AX, lihat bagian akhir.
Kode `?ref=` sudah disimpan di pesanan (`store_orders.ref`) tanpa diproses.

## Yang dipakai ulang

| Kebutuhan | Yang sudah ada | Dipakai di toko |
|---|---|---|
| Produk, harga, harga coret, kategori, berat | `properties` (`price_from`, `compare_price`, `property_type`, `weight_grams`) | Katalog toko; kategori = `property_type` |
| Isian alamat, nomor WA, aturan alamat | `App\LeadForms\FormFields`, `RETAIL_RULES`, `App\Leads\AddressCheck`, `App\Shipping\Regions` | Checkout memakai set field virtual yang sama: aturan RT/RW + nomor rumah/patokan identik dengan formulir |
| Ongkir dan promo ongkir | `App\Shipping\Shipping::quote`, `ShippingPromos`, Everpro | `/checkout/ongkir` dan total akhir dihitung ulang di server |
| Transfer, kode unik, instruksi bayar | `PaymentInstructions`, kode unik lead | Pesanan transfer membawa kode unik dan jumlah bayar dari lead |
| Lead, satu pembeli = satu lead | `RegisterLead` (nomor dinormalisasi `PhoneNumber`) | Sumber "Toko" (jenis sumber baru `store`), UTM di kampanye lead |
| Order, tidak menimpa order tercatat/beresi | `RecordOrder`, `App\Ai\ClosedOrder` | Pesanan toko lewat `RecordOrder` dengan penanda `toko`; keputusan ganda/cek/baru dari `ClosedOrder` |
| Tahap, pesan WA, resi otomatis | Otomatisasi tahap, `AutoShipments` | Tidak diubah; pesanan toko mengikuti alur yang sama |
| COD: teks konfirmasi | `App\Ai\CodCheck::CLOSING`, `CodCheck::agrees` | Pesan konfirmasi COD toko dan pembacaan balasan OK |
| Anti-spam formulir | `SpamGuard` (jebakan + cap waktu bertanda tangan) | Wajib di checkout |
| Meta Purchase | `PipelineConversions` (server, `event_id` unik per order) | Satu pesanan = satu Purchase; browser hanya ViewContent, AddToCart, InitiateCheckout |
| Kompres gambar | `ImageOptimizer` | Foto produk (1200 px) dan thumbnail (480 px) |
| Pengaturan & Alat | `SettingsCatalog` | Kartu "Toko online" dan "Pesanan toko" |

## Yang baru

- **Gerbang host** `StoreHostGate` (middleware global) dan `ResolveStore`: host toko hanya melihat rute
  `routes/store.php` (awalan internal `/_toko`, tidak bisa dibuka di host aplikasi); host tak dikenal 404. Tidak
  memakai sesi atau cookie; cocok dengan `route:cache`.
- **Etalase** `StorefrontController` + `resources/views/store/*`: beranda, kategori, daftar produk (cari, urut,
  halaman), halaman produk (foto, varian, harga, harga coret, stok), halaman informasi. Mobile first, gambar
  `loading="lazy"`.
- **Keranjang** di `localStorage` browser; harga selalu dari server (`/keranjang/hitung`).
- **Checkout** `App\Store\PlaceOrder`: kunci idempoten → validasi → cek alamat → anti-spam → harga keranjang →
  ongkir → `OrderGuard` → lead → keputusan `ClosedOrder` → transaksi (pesanan + stok) → CRM. Gagal di tengah:
  `undo()` membatalkan dan mengembalikan stok.
- **COD** `App\Store\CodConfirmation`: pesanan COD (bila "perlu konfirmasi" menyala) masuk "Order masuk" sebagai
  draf dengan stok dipegang; pembeli menerima pesan WA dan balasan OK (atau CS di "Pesanan toko") meneruskannya ke
  alur order biasa.
- **Stok** `App\Store\Stock`: pengurangan atomik (`UPDATE … WHERE stock >= jumlah`) per baris dalam satu transaksi,
  juga untuk order chat/formulir lewat `RecordOrder`. Batal sebelum kirim = stok kembali; sesudah kirim = menunggu
  "Barang retur diterima" di Pengiriman. Riwayat di `stock_movements` (order, release, return, adjust).
- **Cache halaman** `App\Store\PageCache`: HTML per `stores.cache_version`, naik saat produk/varian/foto/pengaturan
  berubah atau status stok (habis/menipis/tersedia) berubah.
- **Keamanan** `App\Store\OrderGuard`: batas pesanan per nomor dan per IP per hari (disimpan sebagai hash HMAC),
  satu COD terbuka per nomor, total COD maksimal, COD ditolak bagi nomor yang paket COD-nya pernah diretur. Batas laju
  `store-pages`, `store-cart`, `store-checkout`. Halaman pesanan hanya dengan token acak 40 karakter, berlaku 3 hari,
  tanpa alamat dan nomor WA. Tidak ada pencarian pesanan dari nomor HP.
- **Admin**: /admin > Agensi > Toko online (`StoreAdmin`: saklar, subdomain, domain); Pengaturan & Alat > Toko online
  (`StoreSettingsPage`); Pesanan toko (`StoreOrderResource`); bagian "Toko online" di halaman produk; aksi
  "Barang retur diterima" di Pengiriman.

## Migrasi

Satu migrasi, hanya menambah (`2026_12_13_000100_create_store_tables.php`):

- `stores`: `tenant_id` unik, `enabled` (bawaan `false`), `subdomain` unik, `domain` unik, `settings`, `pages`, `cache_version`.
- `properties` + `store_visible`, `slug` (unik per agensi), `store_description`, `stock` (null = tanpa batas), `store_featured`.
- `product_variants`: nama, SKU, harga, harga coret, stok, urutan, aktif.
- `product_images`: path, thumbnail, alt, urutan.
- `store_orders`: nomor `TK-…`, token, kunci idempoten (unik per agensi), status, baris, subtotal, ongkir, potongan
  ongkir, total, cara bayar, kurir, kode unik, jumlah bayar, kampanye/UTM, ref, hash nomor dan IP, catatan, order CRM.
- `stock_reservations`: stok yang dipegang per pesanan (held, released, shipped, awaiting_return, returned).
- `stock_movements`: riwayat perubahan stok.

## Keputusan pesanan berulang

| Keadaan lead pembeli | Hasil |
|---|---|
| Belum ada order terbuka | Pesanan baru, alur biasa |
| Isi pesanan sama persis dengan yang baru dikirim (kirim ganda) | Pesanan yang sama dikembalikan, tidak ada yang dicatat ulang |
| Ada order tercatat yang belum dikirim, isi berbeda | Status "Perlu dicek CS"; order lama tidak ditimpa; admin diberi tahu |
| Order sebelumnya sudah beresi/dikirim/selesai | Pesanan baru (`pesanan_baru`); order lama tetap |
| Lead sudah berakhir (Batal atau Selesai) | Dibuka lagi ke "Order masuk" lalu pesanan baru |

## Batas yang diketahui

- Mengubah angka stok di halaman produk menimpa nilainya (tercatat sebagai `adjust`); bila bersamaan dengan pesanan
  yang baru masuk, pengurangan itu bisa tertimpa.
- Pesanan "Perlu dicek CS" memegang stoknya sampai dibatalkan di Pesanan toko atau lead dibatalkan.
- Ongkir toko memakai Everpro seperti chat; bila Everpro tidak menjawab, checkout meminta pembeli mencoba lagi.
- Uji beban: `scripts/store-load-test.js` (k6), **hanya untuk lingkungan uji**.

## Tampilan marketplace (Prompt AW, 9-12-2026)

Hanya tampilan `resources/views/store/*` dan data baca untuknya; harga, ongkir, stok, pesanan, anti-penyalahgunaan,
event Meta, dan gerbang host tidak berubah.

- Kepala menempel (logo/nama, kotak cari juga di HP, ikon keranjang dengan jumlah); navigasi bawah HP (Beranda,
  Kategori, Keranjang, Chat WhatsApp). Halaman produk dan checkout memakai bilah beli/bayar sendiri di bawah.
- Beranda: banner (gambar beranda bila ada), keunggulan yang hanya muncul bila benar (promo ongkir dari produk,
  COD/transfer dari pengaturan, WhatsApp), pintasan kategori, "Produk pilihan" (`store_featured`), "Semua produk".
  Halaman baru `/kategori`.
- Kartu: foto persegi tanpa terpotong + kerangka saat memuat, nama 2 baris, harga coret dan persen diskon, lencana
  ongkir dari `shipping_promos` produk (`Catalog::shipBadge`), stok menipis/habis dari stok nyata.
- Produk: galeri geser dengan penunjuk dan thumbnail, varian sebagai tombol (habis dicoret), blok pengiriman/
  pembayaran/pengembalian, tanya lewat WhatsApp berisi nama produk.
- Ulasan: hanya `customer_reviews` dengan `status=approved` DAN `permission=granted`, produk itu, dan bila Review
  Pelanggan agensi menyala. Nama jadi inisial, kutipan lewat `ReviewText::mask`. Berkas di `/ulasan/{id}` (rute toko)
  hanya untuk ulasan itu dan produk yang tampil di toko; gambar di-encode ulang (tanpa metadata). Selain itu 404.
  Simpan/hapus ulasan dan saklar Review Pelanggan menaikkan `cache_version`.
- Keranjang dan checkout: langkah Alamat, Kurir, Pembayaran; galat di dekat isiannya; total di samping "Buat pesanan".
- `PageCache::TEMPLATE` naik ke 2 agar HTML lama tidak terpakai sesudah deploy.
- Tidak ada angka terjual, rating, penonton, atau hitung mundur buatan.

## Akun pelanggan (Prompt AX, 9-12-2026)

Permintaan pemilik: "ada pendaftaran pelanggan, jadi data tersimpan dengan rapih". **Daftar tidak wajib**: checkout tamu
tidak berubah. Harga, ongkir, stok, `OrderGuard`, alur CRM, event Meta, dan landing page tidak diubah.

- **Masuk = daftar**: nomor WhatsApp (dinormalkan `PhoneNumber`) + kode 6 angka, tanpa kata sandi
  (`App\Store\Customers\CustomerLogin`). Kode berlaku 5 menit, maksimal 5 percobaan (dihitung atomik), disimpan hanya
  sebagai HMAC; kode baru mengakhiri kode lama. Batas kirim per nomor (5/hari), per IP (10/hari), per toko (300/hari),
  jeda 60 detik per nomor, plus `throttle:store-login` dan jebakan `SpamGuard` (jebakan terisi = ditolak). Jawaban sama
  untuk nomor yang sudah atau belum punya akun.
- **Pengiriman kode** langsung lewat nomor gateway WhatsApp agensi yang tersambung (`WhatsAppProvider::sendText`), bukan
  lewat percakapan: tidak masuk Inbox, tidak dibaca/dibalas AI, tidak membuat lead, tidak memicu follow-up, tidak
  dicatat di log. Gema pesan kode dari gateway (`from_me`) dibuang di `HandleInboundWhatsApp`. Tanpa gateway tersambung,
  halaman masuk menulis bahwa masuk tidak tersedia dan belanja tanpa daftar tetap jalan.
- **Sesi** `CustomerSession`: bukan sesi Laravel. Cookie `__Host-toko_akun` (acak 48 karakter; database hanya menyimpan
  SHA-256 + host), HttpOnly, Secure, SameSite=Lax, tanpa Domain, 30 hari. Hanya halaman akun, checkout, dan halaman
  pesanan yang membacanya; halaman publik tetap tanpa Set-Cookie dan tetap `public` (cache). Setiap POST akun ditolak
  bila `Origin`/`Sec-Fetch-Site` bukan host itu sendiri (termasuk toko lain di domain dasar yang sama). Tidak memberi
  akses ke CRM.
- **Data** (migrasi `2026_12_21_000100_create_store_customers.php`, hanya menambah): `store_customers` (unik per agensi +
  nomor, `phone_hash` = `OrderGuard::hash`, nama, email, `promo_opt_in` + `promo_opt_in_at`, tertaut ke lead yang sudah
  ada tanpa membuat lead baru; lead dibuat `RegisterLead` saat memesan), `store_customer_addresses` (bagian alamat mentah
  seperti checkout, dicek `AddressCheck`, satu utama, maks. 10), `store_login_codes`, `store_customer_sessions`.
- **Halaman** (`AccountController`, `resources/views/store/account/*`): `/masuk`, `/masuk/kode/{token}`, `/akun`
  (data + persetujuan promo), `/akun/alamat`, `/akun/pesanan` (pesanan toko dengan `phone_hash` nomor itu; status dan
  resi dari CRM), `/keluar`, `/akun/hapus` (akun, alamat, sesi, kode terhapus; `store_orders` dan lead tetap).
  Semua `no-store`, `noindex`.
- **Checkout**: bila masuk, nama/WA/alamat utama terisi dan alamat lain bisa dipilih. Sesudah pesanan, halaman pesanan
  menawarkan "Simpan data saya" (data menunggu di `sessionStorage` tab itu saja).
- **CRM**: Pengaturan & Alat > Pelanggan toko (`StoreCustomerResource`, admin dan team leader): cari, saring pernah beli
  / setuju promo / tanpa alamat, jumlah pesanan dan total belanja (pesanan batal tidak dihitung), ekspor CSV hanya admin.
- **Kebijakan privasi**: bagian "Akun pelanggan" selalu tampil, juga di bawah teks privasi buatan agensi.
- `PageCache::TEMPLATE` naik ke 3 (ikon akun di kepala halaman).

## Afiliasi "Quicker Partner" (Prompt AY, 9-12-2026)

Menggantikan Prompt Y. Saklar per agensi (`affiliate_programs.enabled`), **bawaan mati**, dan tidak bisa dinyalakan
sebelum pemilik menyimpan angka program sekali (`configured_at`). Semua angka (komisi per produk, tingkat, bonus,
potongan pembeli, minimal bayar, masa tahan, paket contoh, hari bayar, contoh caption) adalah pengaturan pemilik di
Pengaturan & Alat > Afiliasi > Pengaturan program (`AffiliateSettingsPage`); usulan Prompt AY hanya mengisi formulir
pertama kali (`ProgramSettings::PROPOSAL`). Komisi + tambahan tingkat tertinggi per paket maksimal
`store.affiliates.max_per_package` (Rp80.000). Harga, ongkir, stok, `OrderGuard`, dan alur CRM tidak berubah.

- **Data** (migrasi `2026_12_22_000100_create_affiliate_tables.php`, hanya menambah): `affiliate_programs`,
  `affiliates` (satu per nomor per agensi, `phone_hash` = hash akun pelanggan AX, kode unik, rekening `encrypted`),
  `affiliate_clicks`, `affiliate_commissions`, `affiliate_payouts`; `store_orders.affiliate_id` + `affiliate_discount`.
- **Halaman** (`AffiliateController`, `resources/views/store/affiliate/*`): `/afiliasi` dan `/afiliasi/syarat` publik
  dan di-cache seperti halaman lain; `/afiliasi/gabung`, `/afiliasi/dasbor`, `/afiliasi/berhenti` memakai sesi
  pelanggan Prompt AX (`no-store`, `noindex`, POST hanya same-origin). Semua 404 selama program mati. Tautan
  "Program afiliasi" di kaki halaman dan bagian "Program afiliasi" di Kebijakan privasi hanya tampil saat program
  menyala; menyimpan program menaikkan `cache_version`.
- **Atribusi** (`AffiliateLinks`): halaman toko mana pun dengan `?ref=KODE` dan tautan pendek `/a/KODE`. Hanya tautan
  afiliasi aktif yang mencatat klik, memasang cookie `__Host-toko_ref` (token acak, DB menyimpan SHA-256, 30 hari,
  HttpOnly, Secure, Lax) lalu mengalihkan ke halaman yang sama tanpa `?ref=`. Klik terakhir menang. Halaman publik
  lain tetap tanpa Set-Cookie dan tetap `public`. Checkout membaca afiliasi dari cookie saja (`Referral`); `?ref=`
  di body tetap disimpan di `store_orders.ref` seperti dulu.
- **Rujuk diri sendiri** ditolak (`Referral::selfReferral`): nomor pembeli = nomor afiliasi, browser masuk sebagai
  afiliasi, perangkat (HMAC IP + user agent) yang pernah membuka dasbor afiliasi, atau jalan + kota sama dengan alamat
  tersimpan/pesanan afiliasi. Pesanan tetap dibuat tanpa potongan; baris komisinya `void` dengan alasan.
- **Potongan pembeli** mengurangi harga, bukan komisi: hanya bila pesanan berisi produk program. `RecordOrder` membaca
  potongan dari `store_orders.affiliate_discount` pesanan lead itu (bukan dari input AI), jadi total CRM, instruksi
  transfer, dan nilai Purchase memakai harga setelah potongan.
- **Komisi** (`Commissions`, perintah `affiliates:settle` tiap jam): satu baris `order` per pesanan, nilai dan tabel
  tingkat dibekukan saat pesanan dibuat. Menunggu → sah bila paket `delivered` dan lewat masa tahan; gugur bila
  pesanan batal, paket gagal antar / kembali, atau stok retur diterima. Paket pesanan = pengiriman pertama lead
  sesudah pesanan (cara yang sama dengan "Pesanan saya"). Bulan = bulan paket diterima; tingkat dihitung dari paket
  diterima bulan itu dan tambahan tingkat ditambahkan sebagai baris `tier` (tidak pernah ditarik). Bonus penjualan
  pertama (sekali) dan bonus bulanan (sekali per bulan) baris sendiri.
- **Pembayaran manual**: Afiliasi > Siap bayar (`AffiliatePayoutResource`) menampilkan afiliasi dengan komisi sah ≥
  minimal beserta rekening (satu-satunya tempat rekening lengkap tampil). "Tandai dibayar" membuat `affiliate_payouts`
  dan menandai semua baris sah saat itu `paid`. Tidak ada transfer otomatis.
- **CRM**: Afiliasi (`AffiliateResource`, admin saja): tingkat, klik, pesanan, diterima, komisi, status, Rincian,
  Aktifkan, Tangguhkan (bisa menggugurkan komisi menunggu), Paket contoh dikirim, Ekspor CSV (tanpa rekening dan
  nomor). Pesanan toko menampilkan kolom "Afiliasi perujuk". Laporan menampilkan "Closing lewat afiliasi" dan sumber
  "Afiliasi toko"; laporan uji A/B tidak menghitung closing afiliasi dalam biaya per closing.
- **AI**: `App\Ai\AffiliateFacts` hanya menyebut angka yang tersimpan saat program menyala; pertanyaan lain diserahkan
  ke admin. Tidak ada data afiliasi siapa pun di prompt.
- **Dasbor afiliasi** tidak pernah menampilkan nama, nomor, atau alamat pembeli; rekening hanya bank + 4 angka akhir.
  Peringkat hanya nama panggilan + jumlah paket.
- Panduan: tutorial pemilik `resources/tutorials/afiliasi-toko.php`; panduan afiliasi di dasbor ("Panduan singkat")
  dan `docs/afiliasi-panduan.md`.

## Tawaran afiliasi ke pembeli (Prompt BA, 9-12-2026)

Menggantikan bagian "Penawaran" Prompt Y. Saklar per agensi "Tawarkan afiliasi ke pembeli" di Pengaturan & Alat >
Afiliasi > Tawaran ke pembeli (`AffiliateOfferPage`, slug `afiliasi-tawaran`), **bawaan mati**, disimpan di
`affiliate_programs.offer` (`OfferSettings`). Tidak ada pesan selama program afiliasi mati, angkanya belum disimpan,
atau belum ada komisi produk. Kode: `App\Store\Affiliates\BuyerOffers`, perintah `affiliates:offer-buyers` tiap 5 menit.

- **Siapa**: paket `delivered` minimal N hari (bawaan 3, 1-30) dan paling lama 90 hari lalu (pesanan lama tidak
  dikirimi massal). Tidak: lead di tahap Batal atau pesanan toko `cancelled`; paket lead dengan riwayat gagal antar,
  retur, `return_cause`, atau follow-up paket gagal; chat yang AI-nya sedang dijeda (CS mengambil alih) atau
  diserahkan ke CS (`AiDraft` handoff) 14 hari terakhir; keluhan dalam chat 14 hari terakhir (kata keluhan
  serah-CS, dan `ReviewText::complaint` sejak paket diterima); nomor tidak valid; nomor yang pernah ditawari, sudah
  afiliasi, atau pernah menulis STOP/berhenti/jangan kirim/tidak mau/unsubscribe; ada pesan toko lain ke nomor itu
  dalam 24 jam terakhir. Satu baris `affiliate_offers` per nomor per agensi seumur hidup.
- **Kapan**: Senin-Sabtu 08.00-20.00 waktu agensi, satu pesan per putaran dengan jeda minimal 4 menit, paling banyak
  batas harian (bawaan 30, 1-100); sisanya hari berikutnya. Paket diterima paling lama dikirimi lebih dulu.
- **Lewat**: hanya nomor gateway yang dipakai chat itu (`SendWhatsAppMessage` origin `affiliate_offer`: tanpa pesan
  perkenalan, tanpa pindah ke nomor gateway cadangan). Bila tidak ada gateway tersambung atau rutenya nomor resmi,
  pesan ditunda; nomor resmi dan template berbayar tidak pernah dipakai.
- **Isi**: teks pemilik dengan `{nama}`, `{komisi_terendah}` (komisi produk terendah), `{komisi_tertinggi}` (komisi
  tertinggi + tambahan tingkat tertinggi), `{tautan}` (`/afiliasi` toko). Simpan ditolak bila ada janji penghasilan
  (pasti, dijamin, jutaan, ...), tautan pendek pihak ketiga, tautan sendiri, atau tanpa `{tautan}`.
- **Balasan**: STOP dan sejenisnya dicatat (`opted_out_at`, catatan di lead), tidak dijawab AI, dan nomor itu tidak
  ditawari lagi; STOP sebelum tawaran juga dicatat selama saklar nyala. Balasan lain dijawab AI seperti biasa dengan
  `AffiliateFacts` (hanya angka tersimpan, tanpa janji penghasilan; selebihnya ke admin).
- **Tidak berubah**: tidak ada lead baru, tahap tidak pindah, tidak ada event Meta.
- **Catatan**: `affiliate_offers` menyimpan hash nomor (`OrderGuard::hash`), waktu, dan hasil, tanpa isi pesan.
  Halaman menampilkan Terkirim, Daftar (nomor yang ditawari lalu menjadi afiliasi), Berhenti, Gagal, Hari ini, dan
  20 pengiriman terakhir. Kebijakan privasi toko menyebut tawaran ini selama saklar dan program menyala.
