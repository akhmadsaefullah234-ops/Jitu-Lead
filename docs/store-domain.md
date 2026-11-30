# Toko online: domain, DNS, nginx, SSL, CDN

Panduan ini untuk pengelola server. **Belum ada yang diubah di DNS atau server.** Semua langkah di bawah dijalankan
nanti, setelah pemilik menyetujui, dan dicoba dulu di staging.

## Cara kerja alamat toko

- Tiap toko punya **subdomain bawaan** `{subdomain}.{STORE_BASE_DOMAIN}`, misalnya `quicker.toko.jitulead.id`, dan
  boleh punya **domain sendiri**, misalnya `quicker.id` (dengan dan tanpa `www.`).
- Aplikasi memeriksa host setiap permintaan (`App\Http\Middleware\StoreHostGate`):
  - Host aplikasi (host `APP_URL`, `STORE_APP_HOSTS`, `localhost`, `127.0.0.1`): CRM, `/app`, `/admin`, login, webhook,
    landing page dan formulir berjalan seperti sekarang. Halaman toko tidak ada di sini.
  - Host toko yang saklarnya **aktif**: hanya halaman toko (beranda, produk, keranjang, checkout, halaman pesanan).
    `/app`, `/admin`, `/login`, `/livewire`, webhook, dan rute lain **tidak ada** (404).
  - Host lain, atau toko yang saklarnya mati, atau agensi yang dibekukan: **404**.
- Saklar dan alamat diatur di **/admin > Agensi > (agensi) > Toko online**. Bawaan mati untuk semua agensi.

## Variabel `.env`

| Variabel | Isi | Bawaan |
|---|---|---|
| `STORE_BASE_DOMAIN` | Domain induk subdomain toko, mis. `toko.jitulead.id`. Kosong = hanya domain sendiri. | kosong |
| `STORE_APP_HOSTS` | Host lain yang melayani CRM (dipisah koma), mis. `www.jitulead.id`. Host `APP_URL` selalu termasuk. | kosong |
| `STORE_REJECT_UNKNOWN_HOSTS` | `true` = host yang tidak dikenal ditolak 404. `false` hanya sementara saat pindah server. | `true` |
| `STORE_PAGE_CACHE_SECONDS` | Lama halaman publik disimpan di cache aplikasi. | `600` |
| `STORE_CDN_MAX_AGE` | `s-maxage` untuk CDN di depan toko. | `120` |
| `STORE_ASSET_URL` | Alamat CDN untuk `/storage` (foto produk, logo), mis. `https://cdn.quicker.id`. | kosong |
| `STORE_ORDERS_PER_PHONE_PER_DAY`, `STORE_ORDERS_PER_IP_PER_DAY`, `STORE_OPEN_COD_PER_PHONE`, `STORE_CHECKOUT_PER_MINUTE`, `STORE_PAGES_PER_MINUTE`, `STORE_CART_PER_MINUTE` | Batas anti-penyalahgunaan. | 3, 6, 1, 5, 240, 60 |

> **Sebelum deploy, periksa host yang sekarang dipakai.** Bila CRM juga dibuka lewat host selain host `APP_URL`
> (mis. `www.`), masukkan host itu ke `STORE_APP_HOSTS`, karena host yang tidak dikenal kini ditolak. Setelah
> `.env` diubah: `php artisan config:cache` (atau `php artisan optimize`).

## DNS

Hanya **A record** yang diubah. **MX, SPF, DKIM, DMARC, dan record lain tidak disentuh**, sehingga email domain
tetap berjalan.

Subdomain bawaan (sekali untuk semua toko, di zona domain JITU LEAD):

```
*.toko.jitulead.id.   A   <IP server>
```

Domain sendiri agensi (di panel DNS agensi, misalnya quicker.id):

```
quicker.id.       A   <IP server>      ; ganti nilai A yang lama
www.quicker.id.   A   <IP server>      ; atau CNAME ke quicker.id.
; MX quicker.id. ... -> biarkan seperti sekarang
```

Turunkan TTL A record ke 300 sehari sebelum dipindah, supaya mudah dikembalikan.

## nginx

Tambahkan server block terpisah; blok aplikasi yang sekarang tidak diubah. Isinya sama dengan blok aplikasi, hanya
`server_name` berbeda. Aplikasi sendiri yang memisahkan host toko dan host CRM.

```nginx
# /etc/nginx/sites-available/jitu-lead-store
server {
    listen 80;
    server_name *.toko.jitulead.id quicker.id www.quicker.id;
    root /var/www/jitu-lead/public;
    index index.php;
    client_max_body_size 2M;               # toko tidak menerima unggahan
    add_header X-Content-Type-Options "nosniff" always;
    add_header X-Frame-Options "SAMEORIGIN" always;

    location /storage/ {                   # foto produk: disimpan lama oleh browser dan CDN
        expires 30d;
        add_header Cache-Control "public, max-age=2592000, immutable";
        try_files $uri =404;
    }
    location / { try_files $uri $uri/ /index.php?$query_string; }
    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    }
    location ~ /\.(?!well-known) { deny all; }
}
```

```bash
sudo ln -s /etc/nginx/sites-available/jitu-lead-store /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx
```

Setiap domain sendiri baru ditambahkan ke `server_name` (atau satu file per domain) setelah A record-nya mengarah ke
server.

## SSL

- **Domain sendiri** (setelah A record mengarah ke server):
  `sudo certbot --nginx -d quicker.id -d www.quicker.id --redirect`
- **Subdomain bawaan** butuh sertifikat wildcard, yang hanya bisa lewat tantangan DNS:
  `sudo certbot certonly --manual --preferred-challenges dns -d '*.toko.jitulead.id'`
  (lebih baik memakai plugin DNS penyedia, mis. `python3-certbot-dns-cloudflare`, supaya perpanjangan otomatis), lalu
  pasang `ssl_certificate` di blok `listen 443 ssl` untuk `*.toko.jitulead.id`.
- Cek perpanjangan: `sudo certbot renew --dry-run`.

## CDN (opsional)

- Halaman publik (beranda, kategori, daftar produk, halaman produk, halaman informasi) dikirim dengan
  `Cache-Control: public, max-age=60, s-maxage=120`; CDN boleh menyimpannya. Perubahan produk langsung terlihat di
  server; di CDN paling lambat `s-maxage` detik.
- Keranjang, checkout, `/checkout/ongkir`, `/keranjang/hitung`, dan halaman pesanan dikirim `no-store`: CDN harus
  meneruskannya. Toko tidak memakai cookie, jadi tidak ada sesi yang bisa tercampur.
- Foto bisa dilayani dari CDN terpisah dengan `STORE_ASSET_URL`.
- Bila memakai CDN di depan, pastikan header `Host` asli diteruskan dan IP CDN masuk daftar trusted proxies, supaya
  batas laju per IP memakai IP pembeli.

## Urutan pemasangan untuk pilot quicker.id

1. Deploy kode (migrasi hanya menambah tabel dan kolom) dengan cadangan database, sesuai `docs/deploy.md`.
2. Isi `.env` (`STORE_BASE_DOMAIN`, `STORE_APP_HOSTS` bila perlu), `php artisan optimize`.
3. Pasang blok nginx dan SSL wildcard subdomain bawaan.
4. Di /admin, nyalakan toko agensi pilot dengan subdomain `quicker`; agensi mengisi produk, stok, dan pengaturan
   lalu mencoba pesanan di `https://quicker.toko.jitulead.id`.
5. Setelah siap: ubah A record `quicker.id` dan `www` (MX tetap), pasang SSL domain itu, isi kolom domain di /admin.
6. Kembali: kembalikan nilai A record lama, atau matikan saklar toko (semua halaman toko langsung 404).
