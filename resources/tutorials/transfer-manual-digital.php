<?php

return [
    'title' => 'Jual produk digital dengan transfer manual',
    'group' => 'penjualan',
    'order' => 32,
    'industries' => ['digital'],
    'admin' => true,
    'menu' => 'Formulir, Pengaturan & Alat > Pembayaran, Inbox',
    'intro' => '<p>Alur untuk agensi yang belum memakai Pembayaran otomatis (iPaymu): pembeli mengisi formulir, sistem mengirim instruksi bayar ke email dan WhatsApp, admin mengecek transfer dan menekan satu tombol, lalu akses produk terkirim sendiri. Satu-satunya langkah manual adalah mengecek uang masuk.</p>',
    'steps' => [
        ['text' => 'Siapkan sekali: di <b>Katalog</b> isi <b>Harga</b> dan <b>Berkas produk</b> (atau <b>Tautan akses produk</b>), juga masa akses dan batas unduh bila tidak memakai bawaan. Di <b>Pengaturan & Alat > Pembayaran</b> isi minimal satu rekening aktif, nyalakan <b>Kode unik</b>, dan atur batas waktu bayar. Di <b>Profil agensi</b> isi <b>Email</b> (balasan email pembeli masuk ke sini) dan <b>WhatsApp</b>.'],
        ['text' => 'Buka <b>Formulir</b>, buat formulir baru dari template <b>Pembelian produk digital</b>, dan isi pilihan <b>Produk</b> persis seperti nama di Katalog. Kolom email wajib diisi pembeli pada template ini.'],
        ['text' => 'Saat pembeli mengirim formulir, sistem langsung mencatat pembelian dengan harga dari Katalog, memindah lead ke <b>Menunggu pembayaran</b>, dan mengirim instruksi bayar ke email dan WhatsApp pembeli: produk, total dengan kode unik, rekening, batas bayar, dan cara mengirim bukti (membalas chat WhatsApp). Pembeli yang mengirim formulir dua kali tidak menerima instruksi ganda.'],
        ['text' => 'Bila ada yang kurang (tidak ada rekening aktif, produk tanpa harga, atau produk tanpa berkas atau tautan akses), tidak ada yang dikirim ke pembeli. Lead diberi catatan <b>Pembelian dari formulir belum dicatat otomatis</b> dengan alasannya, dan admin mendapat notifikasi. Lengkapi datanya, lalu lanjutkan manual dari lead.'],
        ['text' => 'Saat pembeli mengirim foto bukti transfer di WhatsApp, lead ditandai <b>Bukti transfer masuk</b> dan admin mendapat notifikasi dan email. Cek mutasi rekening sampai nominal dengan kode unik cocok.'],
        ['text' => 'Buka lead di <b>Inbox</b> (menu <b>Aksi lain</b>) atau halaman lead, lalu klik <b>Pembayaran diterima</b>. Tidak perlu mengisi tautan atau mencentang apa pun: sistem membuat halaman akses khusus pembeli (masa akses dan batas unduh dari produk, berkas HTML diberi cap lisensi nama pembeli), mengirimnya ke email dan WhatsApp, memindah lead ke <b>Lunas & akses terkirim</b>, dan mengirim Purchase ke Meta satu kali. Menekan tombol lagi tidak mengirim akses kedua.'],
        ['text' => '<b>Pengingat bayar H+1</b> di menu <b>Follow-up</b> mengingatkan pembeli yang belum bayar lewat WhatsApp dan email, sehari setelah masuk Menunggu pembayaran. <b>Sapaan H+1</b> tetap mati. Pembelian yang tidak dibayar pindah ke <b>Tidak jadi bayar</b> setelah 48 jam (atur di <b>Otomatisasi tahap</b>).'],
    ],
    'tips' => [
        'Sebelum nomor WhatsApp agensi tersambung di <b>Koneksi WhatsApp</b>, alur tetap berjalan lewat email. Aktivitas lead mencatat <b>WhatsApp tidak tersedia</b>, dan pesan WhatsApp mulai terkirim begitu nomor tersambung.',
        'Agensi yang sudah punya lead dari sebelum fitur ini menyalakan <b>Pengingat bayar H+1</b> sendiri di menu <b>Follow-up</b>; agensi digital baru mendapatkannya menyala.',
        'Email ke pembeli dikirim dengan nama agensi Anda. Pengelola JITU LEAD bisa memasang alamat pengirim khusus agensi, di subdomain jitulead.com (misalnya <b>halo@</b> nama-agensi<b>.jitulead.com</b>), setelah domainnya diverifikasi. Balasan pembeli masuk ke email di <b>Profil agensi</b>. Bila alamat khusus itu ditolak layanan email, email tetap terkirim dari alamat platform dan tercatat di aktivitas lead.',
    ],
    'perhatian' => [
        'AI tidak pernah menyatakan pembayaran diterima dan tidak menulis rekening atau tautan akses sendiri. Lunas hanya lewat tombol <b>Pembayaran diterima</b> setelah dana dicek.',
        'Bila <b>Pembayaran otomatis</b> (iPaymu) dinyalakan, formulir ini mengikuti alur iPaymu, bukan transfer manual.',
    ],
];
