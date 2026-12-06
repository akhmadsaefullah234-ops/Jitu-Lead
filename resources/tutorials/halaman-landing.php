<?php

return [
    'title' => 'Halaman landing',
    'group' => 'lead',
    'order' => 30,
    'leader' => true,
    'menu' => 'Halaman landing',
    'intro' => '<p>Halaman penjualan yang disusun dari bagian-bagian. Halaman terbit di /p/{akun}/{halaman} dan bisa dipasang sebagai tujuan iklan.</p>',
    'steps' => [
        [
            'text' => 'Buka <b>Halaman landing</b>, klik <b>Buat halaman</b>, pilih template (misalnya Produk dengan varian warna), isi Judul halaman dan Alamat halaman, lalu klik <b>Buat</b>. Halaman baru berstatus Draf.',
            'alt' => 'Halaman Buat Halaman Landing dengan daftar template',
            'shot' => ['page' => 'landing-pages/create', 'steps' => [['click' => 'label:has-text("Produk dengan varian warna")']],
                'highlight' => ['label:has-text("Produk dengan varian warna")', '.fi-fo-field:has-text("Judul halaman")']],
        ],
        [
            'text' => 'Di tab <b>Isi halaman</b>, ganti isi contoh. Setiap bagian bisa diurutkan, digandakan, disembunyikan, atau dihapus. Klik <b>Tambah bagian</b> untuk bagian lain, misalnya galeri foto, GIF animasi, spesifikasi, ulasan, tanya jawab, video YouTube, hitung mundur promo, formulir pendaftaran, atau teks bebas.',
            'alt' => 'Tab Isi halaman dengan daftar bagian halaman landing',
            'shot' => ['page' => 'landing-pages', 'steps' => [['click' => 'text="Tas Raket Pro Demo"'], ['waitFor' => '[role=tab]:has-text("Isi halaman")']],
                'highlight' => ['[role=tab]:has-text("Isi halaman")', '.fi-fo-builder-item >> nth=0']],
        ],
        [
            'text' => 'Pada bagian <b>Formulir pendaftaran</b>, pilih formulir pemesanan Anda.',
        ],
        [
            'text' => 'Di tab <b>Pengaturan</b>, ubah <b>Status</b> ke <b>Terbit (tampil untuk umum)</b> saat halaman siap. Di tab ini juga ada nomor WhatsApp tujuan (kosong berarti nomor akun) dan {item} yang dipromosikan.',
            'alt' => 'Tab Pengaturan halaman landing dengan pilihan Status dan nomor WhatsApp tujuan',
            'shot' => ['page' => 'landing-pages', 'steps' => [['click' => 'text="Tas Raket Pro Demo"'], ['click' => '[role=tab]:has-text("Pengaturan")']],
                'highlight' => ['[role=tab]:has-text("Pengaturan")', '.fi-fo-field:has-text("Terbit (tampil untuk umum)")']],
        ],
        [
            'text' => 'Di tab <b>Tampilan</b>, pilih warna utama, jenis huruf, dan logo. Bagian <b>Jarak antar bagian</b> mengatur jarak Rapat, Normal, atau Lega. Panel gaya tiap bagian mengatur jarak atas dan bawah bagian itu sendiri.',
            'alt' => 'Tab Tampilan dengan warna, huruf, dan jarak antar bagian',
            'shot' => ['page' => 'landing-pages', 'steps' => [['click' => 'text="Tas Raket Pro Demo"'], ['click' => '[role=tab]:has-text("Tampilan")']],
                'highlight' => ['.fi-section:has(.fi-section-header-heading:text-is("Jarak antar bagian"))', '[role=tab]:has-text("Tampilan")']],
        ],
        [
            'text' => 'Cek hasilnya di pratinjau samping (<b>HP</b>, <b>Tablet</b>, <b>Desktop</b>). Tombol <b>Pratinjau di tab baru</b> memberi tautan yang berlaku 30 menit, juga untuk halaman yang masih draf. Tab <b>Pixel & SEO</b> berisi judul dan deskripsi untuk Google, gambar pratinjau tautan, dan event pixel.',
            'alt' => 'Tombol Pratinjau di tab baru dan pratinjau HP, Tablet, Desktop di halaman landing',
            'shot' => ['page' => 'landing-pages', 'steps' => [['click' => 'text="Tas Raket Pro Demo"'], ['waitFor' => 'a:has-text("Pratinjau di tab baru")']],
                'highlight' => ['a:has-text("Pratinjau di tab baru")', 'button:text-is("HP")']],
        ],
    ],
    'tips' => ['Unggah foto asli {item}. Foto dikecilkan otomatis; batas unggah 8 MB, GIF 9 MB.',
        'Bagian <b>Hitung mundur promo</b> punya dua <b>Mode</b>. <b>Tanggal tetap</b>: semua pengunjung menghitung ke tanggal yang sama. <b>Mulai saat pengunjung datang</b>: isi <b>Durasi (jam)</b> (bawaan 24, boleh 1 sampai 168); tiap pengunjung mendapat hitungannya sendiri sejak pertama kali membuka halaman. Muat ulang, tab baru, atau kembali besoknya tidak mengulang hitungan, dan setelah habis tampil <b>Teks setelah promo berakhir</b>. Hitungan ini hanya tampilan: harga dan formulir tidak berubah. Bila halaman ini dipasangkan dengan halaman kedua, pasang bagian yang sama di keduanya agar perbandingannya adil.',
        'Agensi Produk digital punya templat <b>Produk digital</b>: gambar produk di samping judul, perbandingan, kartu jenis berwarna, tangkapan layar HP, cara pakai, pita bonus "Sudah termasuk di harga", tingkatan bertingkat 1-2-3, bar beli yang menempel di bawah, dan formulir pesan (nama, WhatsApp, email opsional, perangkat, cara bayar). Pakai bahasa netral; sebagian penyedia pembayaran dan iklan menolak konten dewasa.',
        'Agensi Produk digital bisa memilih <b>Gaya halaman: Gelap</b> di tab Tampilan, dengan <b>Warna aksen</b> untuk tombol utama, garis judul, centang, harga, dan label. Templat Produk digital langsung memakai gaya gelap.',
        'Bagian <b>Tangkapan layar HP</b> tidak tampil selama belum ada gambar. Unggah 1 sampai 4 gambar tegak dari layar HP; gambar dikecilkan otomatis dan dimuat saat digulir.',
        'Di formulir Produk digital, pilihan <b>QRIS / e-wallet</b> baru tampil setelah pembayaran otomatis (iPaymu) aktif. Sebelum itu pembeli hanya melihat Transfer bank.'],
    'perhatian' => ['Hanya halaman berstatus Terbit yang bisa dibuka umum. Tulis spesifikasi yang benar (bahan, ukuran, warna, retur), dan isi Tanya jawab agar pertanyaan umum terjawab sebelum pembeli chat.'],
];
