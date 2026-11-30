<?php

return [
    'title' => 'Toko online',
    'group' => 'penjualan',
    'order' => 32,
    'industries' => ['retail'],
    'admin' => true,
    'menu' => 'Pengaturan & Alat > Toko online',
    'intro' => '<p>Toko online menampilkan produk Anda di alamat toko sendiri. Pembeli memilih produk dan varian, mengisi alamat, memilih kurir dan cara bayar tanpa membuat akun, lalu pesanannya masuk ke lead seperti pesanan dari chat atau formulir. Harga, ongkir, dan total selalu dihitung sistem. Toko dinyalakan oleh pengelola JITU LEAD; menu ini baru muncul setelah toko Anda aktif.</p>',
    'steps' => [
        ['text' => 'Buka <b>Pengaturan & Alat > Toko online</b>. Di <b>Merek</b> isi nama toko, slogan, logo, gambar beranda, warna utama dan warna aksen, pengumuman, serta nomor WhatsApp toko. Klik <b>Simpan</b>; toko langsung memakai tampilan baru.',
            'shot' => ['page' => 'toko-online', 'highlight' => ['.fi-section >> nth=1'], 'mobile' => true]],
        ['text' => 'Di <b>Pembayaran dan stok</b> pilih <b>Terima transfer</b> dan/atau <b>Terima COD</b>. Biarkan <b>COD perlu konfirmasi WhatsApp</b> menyala: pesanan COD baru diproses setelah pembeli membalas OK, jadi pesanan COD palsu tidak sampai dikemas. Isi <b>Total maksimal COD</b> bila perlu, dan angka <b>Peringatan stok menipis</b>. Rekening dan kode unik transfer tetap diatur di <b>Pembayaran</b>.',
            'shot' => ['page' => 'toko-online', 'steps' => [['scroll' => '.fi-section:has-text("Pembayaran dan stok")']], 'highlight' => ['.fi-section:has-text("Pembayaran dan stok") >> nth=0']]],
        ['text' => 'Buka menu <b>Produk</b>, pilih produknya, lalu di bagian <b>Toko online</b> centang <b>Tampilkan di toko</b>. Tambahkan <b>Foto produk</b> (diperkecil otomatis), <b>Deskripsi di toko</b>, dan bila ada warna atau ukuran, isi <b>Varian</b> dengan harga, harga coret, dan stoknya sendiri. Kategori toko diambil dari kolom <b>Kategori</b> produk.',
            'shot' => ['page' => 'properties', 'steps' => [['click' => 'text="Tas Raket Pro Demo"'], ['wait' => 500], ['scroll' => '.fi-section:has-text("Foto produk")']], 'highlight' => ['.fi-section:has-text("Foto produk") >> nth=0']]],
        ['text' => 'Isi <b>Stok</b> awal (produk tanpa varian) atau stok tiap varian. Stok kosong berarti tanpa batas. Stok berkurang otomatis setiap ada pesanan, dari toko, chat, maupun formulir, dan produk yang habis tidak bisa dibeli. Pesanan yang dibatalkan sebelum dikirim mengembalikan stoknya.'],
        ['text' => 'Pesanan toko masuk ke lead pembeli dengan sumber <b>Toko</b> dan mengikuti alur biasa: tahap, pesan WhatsApp, kode unik transfer, dan resi. Pembeli yang sama (nomor WhatsApp sama) tetap satu lead; pesanan yang sudah tercatat atau sudah ada resinya tidak pernah ditimpa. Bila lead masih punya pesanan terbuka, pesanan toko ditandai <b>Perlu dicek CS</b>.'],
        ['text' => 'Buka <b>Pengaturan & Alat > Pesanan toko</b> untuk melihat semua pesanan toko. Di sini Anda bisa <b>Konfirmasi COD</b> bila pembeli setuju lewat telepon, menandai pesanan <b>Sudah dicek</b>, atau <b>Batalkan</b> pesanan yang belum diproses (stok kembali).',
            'shot' => ['page' => 'pesanan-toko', 'highlight' => ['.fi-ta-row >> nth=0 >> .fi-ta-actions']]],
        ['text' => 'Paket retur: setelah barangnya benar-benar kembali ke gudang, buka <b>Pengiriman</b>, cari paketnya, lalu klik <b>Barang retur diterima</b>. Baru saat itu stoknya dikembalikan.'],
        ['text' => 'Isi <b>Halaman informasi</b> (Tentang, Kontak, Pengiriman, Pengembalian, Privasi). Halaman yang dikosongkan memakai teks bawaan.'],
    ],
    'tips' => [
        'Bagikan tautan produk di iklan atau bio; kode UTM di tautan ikut tercatat di lead.',
        'Cek daftar <b>Stok menipis</b> di halaman Toko online sebelum memasang iklan besar.',
    ],
    'perhatian' => [
        'Alur landing page, formulir, dan WhatsApp Anda tidak berubah; toko online adalah pintu masuk tambahan.',
        'Domain sendiri (misalnya quicker.id) dihubungkan oleh pengelola. Yang diubah hanya A record domain; MX dan email tidak disentuh.',
        'Mengubah angka stok saat banyak pesanan masuk bisa menimpa pengurangan yang baru terjadi. Ubah stok saat toko sepi, lalu cek riwayatnya.',
    ],
];
