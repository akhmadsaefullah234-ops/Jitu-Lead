<?php

return [
    'title' => 'Program afiliasi toko',
    'group' => 'penjualan',
    'order' => 33,
    'industries' => ['retail'],
    'admin' => true,
    'menu' => 'Pengaturan & Alat > Afiliasi',
    'intro' => '<p>Program afiliasi membuat orang lain (pemain, admin komunitas, reseller kecil, kreator) membagikan tautan toko online Anda dan mendapat komisi per paket yang <b>diterima</b> pembeli. Program bawaan mati dan baru bisa dinyalakan setelah Anda menyimpan angkanya. Semua angka milik Anda; komisi dibayar manual, tidak ada transfer otomatis.</p>',
    'steps' => [
        ['text' => 'Buka <b>Pengaturan & Alat > Afiliasi</b>, lalu <b>Pengaturan program</b>. Formulir terisi usulan (misalnya tas Rp25.000, CAPRA Rp15.000 per paket). Periksa <b>Komisi per paket diterima</b> per produk, <b>Tingkat bulanan</b>, bonus, <b>Potongan pembeli</b>, <b>Minimal pembayaran</b>, <b>Masa tahan retur</b>, dan contoh caption. Klik <b>Simpan</b>.',
            'shot' => ['page' => 'afiliasi-pengaturan', 'highlight' => ['.fi-section >> nth=1'], 'mobile' => true]],
        ['text' => 'Setelah tersimpan, nyalakan <b>Program afiliasi aktif</b> dan Simpan lagi. Halaman <b>/afiliasi</b> muncul di toko, dengan tautan "Program afiliasi" di kaki halaman. Nyalakan <b>Setujui pendaftar secara manual</b> bila ingin memeriksa tiap pendaftar dulu.'],
        ['text' => 'Pendaftar masuk dengan nomor WhatsApp (akun pelanggan toko), mengisi nama panggilan dan rekening, lalu mendapat tautan, kode, dan kode QR. Daftar anggota ada di <b>Afiliasi</b>: tingkat bulan ini, klik, pesanan, paket diterima, komisi menunggu / sah / dibayar. <b>Rincian</b> menampilkan baris komisi tanpa data pembeli.',
            'shot' => ['page' => 'afiliasi', 'highlight' => ['.fi-ta-table']]],
        ['text' => 'Komisi <b>menunggu</b> saat pesanan masuk, menjadi <b>sah</b> setelah paket diterima dan lewat masa tahan, dan <b>gugur</b> bila pesanan batal, paket gagal antar, atau retur. Sistem memeriksanya tiap jam. Pesanan toko menampilkan kolom <b>Afiliasi perujuk</b>.'],
        ['text' => 'Tiap hari bayar, buka <b>Afiliasi > Siap bayar</b>. Di sini saja rekening lengkap tampil. Transfer manual dari rekening Anda, lalu tekan <b>Tandai dibayar</b> dengan tanggal dan catatan (misalnya nomor referensi). Komisi di bawah minimal terbawa ke minggu berikutnya.',
            'shot' => ['page' => 'afiliasi-siap-bayar', 'highlight' => ['.fi-ta-row >> nth=0 >> .fi-ta-actions'], 'mobile' => true]],
        ['text' => 'Pelanggaran (beli lewat tautan sendiri, iklan merek): tekan <b>Tangguhkan</b>, tulis alasan, dan centang <b>Gugurkan komisi yang masih menunggu</b>. Pesanan dengan nomor, alamat, atau perangkat yang sama dengan afiliasi sudah ditolak otomatis.'],
        ['text' => 'Setelah afiliasi mencapai jumlah penjualan untuk paket contoh, tombol <b>Paket contoh dikirim</b> muncul di daftar; tekan setelah paketnya dikirim. <b>Ekspor CSV</b> mengunduh daftar anggota tanpa rekening dan nomor.'],
    ],
    'tips' => [
        'Komisi pesanan dibekukan saat pesanan dibuat: mengubah angka hanya berlaku untuk pesanan berikutnya.',
        'Laporan memisahkan closing lewat afiliasi dari closing iklan, jadi biaya per closing iklan tidak tercampur.',
    ],
    'perhatian' => [
        'AI hanya menyebut angka afiliasi yang Anda simpan; pertanyaan lain soal afiliasi diserahkan ke admin.',
        'Afiliasi tidak pernah melihat nama, nomor, atau alamat pembeli. Peringkat hanya menampilkan nama panggilan dan jumlah paket.',
    ],
];
