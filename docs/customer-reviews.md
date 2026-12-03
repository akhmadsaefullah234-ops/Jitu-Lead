# Review Pelanggan (Prompt AG)

Bawaan **mati** untuk semua agensi. Hanya toko (industri retail).

## Saklar (tenants.ai_settings)

- `reviews`: menu samping, pengumpulan kandidat dari chat, dan kiriman review dari Inbox oleh CS.
- `reviews_ai`: AI boleh mengirim review (butuh `reviews`). Mematikan `reviews` ikut mematikan `reviews_ai`.
- Diubah hanya oleh admin agensi di halaman Review Pelanggan (`App\Filament\Pages\CustomerReviews`, dibuka dari
  Pengaturan & Alat sebelum aktif). Tidak ada template, seeder, atau migrasi yang menyalakannya.

## Data

`customer_reviews` (`App\Models\CustomerReview`): produk + varian, jenis (`photo`, `video`, `quote`, `chat`), file di
disk privat `reviews/{tenant}/`, kutipan (sudah disensor), pesan asal, sumber (`auto`, `inbox`, `upload`),
status (`candidate` → `approved` / `rejected`), izin pembeli (`none`, `requested`, `granted`, `declined`, `revoked`).
`wa_conversations.reviews_sent_at`: AI mengirim review sekali per percakapan.

File dibuka lewat `GET /review-file/{id}` (`ReviewFileController`, anggota agensi itu saja, `?unduh=1` mengunduh).
Lead yang dihapus permanen ikut menghapus review dan filenya.

## Kandidat otomatis (`App\Reviews\ReviewCandidates`)

Dari pesan masuk pembeli yang punya paket berstatus `delivered`:
- teks pujian (`ReviewText::praise`: kata positif, tanpa keluhan, tanpa tanda tanya, tanpa kata bayar/bukti/resi/
  label/alamat, tanpa nomor HP) → kutipan;
- foto/video sesudah paket diterima, bukan bukti transfer yang ditandai Otomatisasi tahap, keterangannya bukan
  keluhan/sensitif → foto/video (WebP dll. diubah ke JPEG).

Tidak pernah disetujui sendiri. Balasan YA/TIDAK pembeli tepat setelah pesan permintaan izin mengubah izinnya.

## Sensor (`ReviewText::mask`)

Nama pembeli (inisial), nomor HP, email, resi (milik lead dan pola kode resi), alamat (alamat lead dan baris
berpola alamat). `ChatPicture` menggambar pesan pilihan (bukan tangkapan layar) dengan font DejaVu Sans yang
dibundel (`resources/fonts`, lisensi Bitstream Vera), emoji dibuang.

## Kiriman (`App\Reviews\ReviewSender`)

- Hanya `approved` + izin `granted`, dicek ulang saat kirim. Foto dan gambar chat lewat `SendWhatsAppMessage::sendFile`,
  kutipan sebagai teks dengan inisial pembeli. Video tidak dikirim sistem (gateway hanya gambar/dokumen).
- CS: Inbox > Aksi lain > Kirim review pelanggan. Inbox > "Jadikan review" di pesan pembeli (admin: langsung
  Disetujui; agen: Kandidat).
- AI (`GenerateAiReply`): pembeli ragu (`ReviewText::doubt`), bukan keluhan, produk lead diketahui, saklar AI
  nyala, belum pernah dikirim di percakapan → maks. 2 review (varian yang sama dulu) sebagai aksi `reviews` yang
  dijalankan setelah jawaban terkirim (`applyActions`). Model diberi tahu agar tidak mengarang ulasan atau angka.
