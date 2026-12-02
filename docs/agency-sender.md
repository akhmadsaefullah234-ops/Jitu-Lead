# Email pengirim per agensi

Panduan ini untuk pengelola platform (Prompt AJ). **Belum ada yang diubah di DNS.** Langkah DNS di bawah dijalankan
nanti oleh pengelola, satu agensi per kali, dan hanya **menambah** record di zona `jitulead.com`.
**Nameserver jitulead.com tidak diubah**, dan record yang sudah ada (A, MX, SPF/DKIM/DMARC jitulead.com) tidak disentuh.

## Apa yang berubah

- Email ke **pembeli atau pelanggan agensi** dikirim dari pengirim agensi, misalnya
  `"Quickers" <pesanan@quicker.jitulead.com>` atau `"Velvet Night" <halo@velvetnight.jitulead.com>`, **hanya bila**
  pengelola sudah menandai "Domain sudah diverifikasi di Resend". Sampai saat itu tetap dari pengirim platform
  (`MAIL_FROM_ADDRESS`) dengan nama agensi, seperti sebelumnya.
- Saat ini email pembeli adalah: instruksi bayar produk digital, pengingat bayar H+1, dan tautan akses produk digital
  (setelah "Pembayaran diterima" maupun setelah iPaymu). Email pembeli yang ditambah nanti memakai jalur yang sama
  (`App\Mail\Contracts\ForAgencyBuyer` + `App\Mail\AgencyMailer`).
- Email platform **tidak berubah**: percobaan gratis, tagihan dan langganan, kampanye email, login dan reset kata
  sandi, notifikasi ke tim agensi (mis. "Bukti transfer masuk", kiriman perlu tindakan), dan pemberitahuan ke pengelola.
- Reply-To: isian Reply-To pada pengaturan, atau bila kosong email agensi di **Pengaturan > Profil agensi**. Tidak ada
  kotak masuk di subdomain: balasan pembeli masuk ke email dukungan agensi.

## Pengaturan di /admin

**/admin > Agensi > (menu titik tiga agensi) > Email pengirim**, hanya untuk super admin.

| Isian | Keterangan |
|---|---|
| Nama tampilan | Nama yang dilihat pembeli, mis. `Quickers`. |
| Alamat pengirim | `nama@{subdomain}.jitulead.com`, atau alamat di domain sendiri agensi yang sudah diverifikasi. |
| Reply-To | Bawaan: email di Profil agensi. |
| Domain sudah diverifikasi di Resend | Nyalakan **setelah** domain berstatus *Verified* di Resend. Mati = pengirim platform. |

Aturan alamat (`App\Mail\AgencySenders::problem`):

- Subdomain satu kata: huruf kecil, angka, tanda hubung (aturan `StoreHosts::validSubdomain`). Tidak boleh
  `jitulead.com` langsung, subdomain bertingkat (`a.b.jitulead.com`), atau nama sistem (`www`, `app`, `admin`, `api`,
  `mail`, `smtp`, `webmail`, `cdn`, `static`, `staging`, `dev`, `ns1`, `ns2`).
- Satu domain hanya untuk satu agensi, dan subdomain toko agensi lain tidak bisa dipakai.
- Domain di luar `jitulead.com` hanya diterima bila penanda terverifikasi dinyalakan.
- Domain induk diatur `MAIL_AGENCY_DOMAIN` di `.env` (bawaan `jitulead.com`).

Formulir terisi otomatis: nama agensi, `pesanan@{subdomain toko atau slug agensi}.jitulead.com`, dan email Profil agensi.

**Kirim email uji** (tombol di bawah formulir) mengirim satu email ke alamat akun pengelola yang sedang masuk, dari
alamat di formulir (belum perlu disimpan atau ditandai). Hasilnya tampil di layar: terkirim, atau ditolak dengan pesan
server email. Tidak ada pemeriksaan otomatis ke API Resend, karena kunci SMTP hanya boleh mengirim.

## Menambah domain di Resend dan DNS

Contoh untuk Velvet Night, subdomain `velvetnight`:

1. Masuk ke Resend, buka **Domains > Add Domain**, isi `velvetnight.jitulead.com`, pilih region yang sama dengan
   domain `jitulead.com` yang sudah ada.
2. Resend menampilkan record yang harus ditambah. Di DNS `jitulead.com` (di penyedia DNS yang sekarang dipakai), **tambah**
   record berikut. Nilainya **salin dari layar Resend**, karena kunci DKIM dan host MX berbeda per domain dan region:

   | Tipe | Nama (di zona jitulead.com) | Nilai (contoh, salin dari Resend) |
   |---|---|---|
   | MX | `send.velvetnight` | `feedback-smtp.<region>.amazonses.com`, prioritas 10 |
   | TXT (SPF) | `send.velvetnight` | `v=spf1 include:amazonses.com ~all` |
   | TXT (DKIM) | `resend._domainkey.velvetnight` | `p=MIGfMA0GCSq...` (kunci dari Resend) |
   | TXT (DMARC, opsional) | `_dmarc.velvetnight` | `v=DMARC1; p=none;` |

   - Record `send.velvetnight` hanya untuk pantulan (bounce) Resend; **MX `jitulead.com` dan record lain tidak diubah**.
   - DMARC: bila `jitulead.com` sudah punya `_dmarc`, kebijakannya berlaku juga untuk subdomain (lewat `sp=`), jadi
     record DMARC per subdomain tidak wajib. Tambahkan hanya bila Resend menyarankannya.
   - Di penyedia DNS yang otomatis menambah nama domain, isi nama tanpa `.jitulead.com`. Bila memakai Cloudflare,
     record ini **DNS only** (awan abu-abu).
3. Kembali ke Resend, klik **Verify DNS Records**, tunggu sampai status **Verified** (biasanya menit, bisa sampai beberapa jam).
4. Pastikan kunci API yang dipakai SMTP (`MAIL_PASSWORD`) boleh mengirim dari domain baru: kunci dengan akses
   *Sending access* untuk **All domains**, atau kunci yang mencakup domain ini. Kunci yang dibatasi ke `jitulead.com`
   saja akan ditolak (dan email kembali dari pengirim platform).
5. Di **/admin > Agensi > Email pengirim**, isi nama dan alamat, klik **Kirim email uji**, cek kotak masuk (dan folder spam).
6. Bila sampai dengan baik, nyalakan **Domain sudah diverifikasi di Resend**, lalu **Simpan**.

Cek juga batas jumlah domain di paket Resend yang dipakai sebelum menambah banyak agensi.

## Bila pengirim agensi ditolak

`App\Mail\AgencyMailer`: bila server email menolak pengirim agensi (mis. domain belum terverifikasi atau kunci tidak
mencakup domain itu):

1. Email yang sama dikirim ulang **sekali** dari pengirim platform (nama agensi tetap tampil).
2. Lead mendapat aktivitas "Email dikirim dari pengirim platform karena pengirim agensi ... ditolak layanan email (kode ...)".
3. Pengelola (`SUPPORT_EMAIL`) mendapat email "Email pengirim (agensi) ditolak", paling banyak **sekali per hari per agensi**.
4. Log aplikasi hanya mencatat agensi, domain pengirim, jenis email, dan kode penolakan. **Alamat penerima dan isi email
   tidak dicatat.**

Bila pengiriman ulang dari pengirim platform juga gagal, alurnya sama seperti sebelum fitur ini (lead mencatat email
gagal sesuai fiturnya). Untuk berhenti memakai pengirim agensi, matikan penanda terverifikasi; tidak perlu menghapus DNS.

## Deploy

Ada migrasi baru (`agency_senders`). Tidak ada agensi yang berubah sebelum pengelola mengisi dan menandai pengirimnya.
Opsional di `.env`: `MAIL_AGENCY_DOMAIN` (bawaan `jitulead.com`), lalu `php artisan config:cache`.
