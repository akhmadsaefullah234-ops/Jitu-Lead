# Usulan perubahan Kebijakan Privasi dan Syarat Layanan: unduhan data lead oleh pengelola platform (Prompt Z)

**Status: USULAN, belum diterbitkan.** Teks yang tayang (`config/legal.php` atau versi yang disimpan pemilik di panel
admin > Halaman legal) tidak diubah oleh PR ini. Pemilik meninjau, menyesuaikan, lalu menyimpannya sendiri di
Halaman legal. Sebaiknya ditinjau juga oleh penasihat hukum.

## Latar

Kebijakan privasi yang tayang menyatakan:

- agensi adalah Pengendali Data Pribadi atas data lead, dan JITU LEAD adalah Prosesor yang memproses sesuai instruksi
  agensi;
- data lead sebuah agensi tidak dipakai untuk kepentingan agensi lain.

Fitur "Data Lead" di panel platform hanya memuat agensi yang **memberi izin** lewat Data & privasi
(bawaan mati). Izin itu adalah instruksi tertulis agensi kepada Prosesor, jadi kebijakan perlu menyebut tujuan, jenis
data, dan cara mencabutnya.

## Usulan tambahan Kebijakan Privasi

Sisipkan setelah paragraf peran Pengendali/Prosesor:

> **Unduhan data lead oleh pengelola platform atas izin agensi.** Bila admin agensi menyalakan "Izinkan pengelola
> platform mengunduh data lead" di menu Data & privasi, pengelola JITU LEAD dapat mengunduh data lead agensi itu
> untuk analisis pasar per kategori bisnis dan peningkatan layanan JITU LEAD. Data yang diunduh terbatas pada: nama
> agensi, nama calon pembeli, nomor HP, kota/kecamatan, sumber lead, tahap, produk atau minat, nilai, tanggal masuk,
> dan status kiriman. Isi percakapan, bukti pembayaran, data rekening, dan kunci integrasi tidak pernah ikut.
> Data ini tidak dipakai untuk menghubungi calon pembeli, tidak diberikan atau diimpor ke agensi lain, dan tidak
> dikirim ke layanan pihak ketiga. Unduhan hanya dapat dilakukan oleh admin platform dengan verifikasi dua langkah,
> tercatat (siapa, kapan, filter, jumlah baris), dan catatannya terlihat oleh agensi terkait. Izin bawaan mati, dapat
> dicabut kapan saja oleh admin agensi, dan pencabutan berlaku seketika untuk unduhan berikutnya. Berkas unduhan
> tidak disimpan di server; salinan yang sudah diunduh sebelum pencabutan dihapus pengelola dalam [isi: mis. 30 hari]
> setelah tidak lagi diperlukan untuk tujuan di atas.

Ubah kalimat "Kami tidak menjual data pribadi dan tidak memakai data lead sebuah agensi untuk kepentingan agensi lain."
menjadi:

> Kami tidak menjual data pribadi dan tidak memakai data lead sebuah agensi untuk kepentingan agensi lain. Analisis
> pasar dari data agensi yang memberi izin hanya disajikan dalam bentuk ringkasan tanpa data pribadi bila dibagikan.

## Usulan tambahan Syarat Layanan

> **Izin unduhan data lead.** Admin agensi dapat memberi atau mencabut izin bagi pengelola JITU LEAD untuk mengunduh
> data lead agensinya sebagaimana dijelaskan dalam Kebijakan Privasi. Dengan memberi izin, agensi menyatakan telah
> memiliki dasar yang sah untuk pemrosesan tersebut terhadap calon pembelinya. Waktu, pemberi, dan versi teks izin
> dicatat.

## Hal yang perlu diputuskan pemilik

1. Lama penyimpanan salinan unduhan di sisi pengelola (isian dalam kurung siku di atas).
2. Apakah agensi perlu memberi tahu calon pembelinya (mis. lewat formulir) bahwa data dapat dianalisis platform.
3. Versi teks izin di aplikasi (`App\Privacy\PlatformLeadConsent::VERSION`) dinaikkan bila teksnya diubah, agar izin
   lama tetap tercatat dengan teks yang dilihat saat itu.
