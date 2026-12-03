<?php

return [
    'title' => 'Riwayat Pembeli dan peringatan risiko retur',
    'group' => 'pengiriman',
    'order' => 55,
    'industries' => ['retail'],
    'admin' => true,
    'menu' => 'Pengiriman > Riwayat Pembeli',
    'intro' => '<p>Semua pembeli agensi Anda, digabung per nomor HP (termasuk pesanan ulang), dengan hasil kirimannya: diterima, retur, gagal antar, dan nilai yang diterima. Datanya selalu mutakhir dari kiriman dan hanya berisi pembeli agensi Anda sendiri.</p>',
    'steps' => [
        [
            'text' => 'Di menu <b>Pengiriman</b>, klik <b>Riwayat Pembeli</b> (juga ada di Pengaturan & Alat). Pilih kelompok di atas tabel: <b>Sukses diterima</b>, <b>Retur</b>, <b>Gagal/dalam proses</b>, atau <b>Belum dikirim</b>. Kelompok mengikuti status kiriman terakhir pembeli, bukan tahap lead, jadi lead di tahap Selesai yang paketnya kembali masuk Retur.',
            'alt' => 'Halaman Riwayat Pembeli dengan kelompok Sukses diterima, Retur, Gagal/dalam proses, dan Belum dikirim',
            'shot' => ['page' => 'riwayat-pembeli', 'highlight' => ['.fi-tabs', '.fi-ta-row >> nth=0']],
        ],
        [
            'text' => 'Kolom <b>Riwayat kirim</b> menilai pembeli untuk tim: <b>Tinggi</b> (pernah retur karena kesalahan pembeli, atau dua kali retur), <b>Perhatian</b> (pernah gagal antar, sekali retur, atau alamatnya mirip pembeli lain yang pernah retur), <b>Baik</b> (pernah menerima tanpa retur). Arahkan kursor ke penilaian untuk melihat alasannya lengkap dengan resi dan tanggal. Retur karena kesalahan kurir tidak dihitung; retur yang alasannya belum diisi tertulis "alasan belum dicatat" (isi lewat <b>Catat tindak lanjut</b> di tab Gagal dikirim). Penilaian yang sama muncul di daftar Lead, di detail chat Inbox, di jendela Buat resi, dan di notifikasi lead baru.',
            'alt' => 'Kolom Riwayat kirim di Riwayat Pembeli',
        ],
        [
            'text' => 'Klik <b>Koreksi penilaian</b> di baris pembeli untuk mengganti atau menghapus penilaiannya, dengan alasan. Koreksi dicatat di log audit. Pembeli dan AI tidak pernah melihat penilaian ini, dan AI tidak menolak pesanan karenanya.',
            'alt' => 'Tombol Koreksi penilaian',
        ],
        [
            'text' => 'Klik <b>Unduh Excel</b> untuk satu berkas .xlsx dengan lembar Semua, Sukses, Retur, Gagal-Proses, Belum dikirim, dan Ringkasan (tingkat retur per kecamatan, kurir, produk, cara bayar, dan iklan). Berkas berisi data pribadi pembeli; setiap unduhan dicatat di log audit.',
            'alt' => 'Jendela Unduh riwayat pembeli',
            'shot' => ['page' => 'riwayat-pembeli', 'steps' => [['click' => 'button:has-text("Unduh Excel")'], ['waitFor' => '.fi-modal-window:visible']],
                'highlight' => ['.fi-modal-window:visible']],
        ],
        [
            'text' => 'Bila resi otomatis aktif, admin bisa menyalakan <b>Tahan resi COD pembeli berisiko retur Tinggi sampai CS menyetujui</b> di Pengaturan & Alat > Pengaturan pengiriman (bawaan mati). Pesanan COD pembeli Tinggi lalu menunggu tombol <b>Setujui resi COD</b> di menu Aksi lain Inbox; setelah disetujui resi otomatis dijadwalkan lagi.',
            'alt' => 'Saklar penahanan resi COD',
        ],
    ],
    'tips' => ['Info wilayah (mis. "Kecamatan X 3 dari 12 paket retur") muncul bila kecamatan itu punya minimal 10 paket selesai dan minimal 20% retur. Itu info wilayah, bukan penilaian pembeli.'],
    'perhatian' => ['Data ini tidak pernah dibagi ke agensi lain atau dikirim ke layanan luar. Menghapus lead pembeli (hapus permanen) juga menghapus penilaian dan koreksinya.'],
];
