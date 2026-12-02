<?php

return [
    'title' => 'Pipeline produk digital',
    'group' => 'penjualan',
    'order' => 20,
    'industries' => ['digital'],
    'menu' => 'Pipeline',
    'intro' => '<p>Papan tahap penjualan produk digital: Lead baru, Menunggu pembayaran, Lunas & akses terkirim, Tidak jadi bayar, dan Refund. Tidak ada alamat, kurir, atau ongkir.</p>',
    'steps' => [
        ['text' => 'Buka <b>Pipeline</b>. Saat pembeli memastikan pembelian di chat, AI mencatat produk, jumlah, dan total dari katalog, lalu lead pindah ke <b>Menunggu pembayaran</b>. Bila rekening sudah diisi di <b>Pengaturan & Alat > Pembayaran</b>, instruksi bayar dikirim sistem. Pembeli yang mengisi formulir <b>Pembelian produk digital</b> langsung tercatat tanpa menunggu chat (lihat bab <b>Jual produk digital dengan transfer manual</b>).'],
        ['text' => 'Saat pembeli mengirim foto bukti transfer, lead ditandai <b>Bukti transfer masuk</b> dan admin serta agen pemilik lead mendapat notifikasi. AI tidak pernah menyatakan pembayaran diterima.'],
        ['text' => 'Cek dana di rekening, lalu buka chat di <b>Inbox</b> (menu <b>Aksi lain</b>) atau halaman lead dan klik <b>Pembayaran diterima</b>. Lead pindah ke <b>Lunas & akses terkirim</b> dan pembeli otomatis menerima halaman akses khusus dirinya lewat email dan WhatsApp, dari berkas atau tautan produk di Katalog. Tautan hanya diminta bila produk belum punya berkas atau tautan.'],
        ['text' => 'Di halaman lead, bagian <b>Akses produk digital</b> menunjukkan kapan halaman dibuka, jumlah unduhan, serta IP dan peramban terakhir, dan <b>Sisa kiriman ulang tanpa admin</b>. Tombol <b>Akses produk</b> berisi <b>Kirim ulang akses</b>, <b>Tautan akses baru</b> (khusus admin), dan <b>Cabut akses</b>. Memindah lead ke <b>Refund</b> mencabut akses otomatis.'],
        ['text' => 'Satu tautan berlaku untuk jumlah unduhan di <b>Batas unduhan per pembeli</b> produk (mis. 1). Bila pembeli meminta lagi lewat WhatsApp atau email, klik <b>Kirim ulang akses</b>, atau biarkan AI yang mengirim: tautan yang masih punya sisa unduhan dikirim lagi tanpa mengurangi jatah; tautan yang sudah terpakai diganti tautan baru untuk 1 kali unduh dan tautan lama mati. Tautan baru paling banyak 3 kali per pembelian dan masa berlakunya tidak diperpanjang. Kiriman ulang lewat WhatsApp bila pembeli punya nomor dan lewat email bila punya alamat email. Setelah 3 kali, hanya admin yang bisa, lewat <b>Kirim ulang akses</b> atau <b>Tautan akses baru</b>, dan tercatat di aktivitas.'],
        ['text' => 'Pembelian yang tidak dibayar pindah sendiri ke <b>Tidak jadi bayar</b> setelah batas jam di <b>Otomatisasi tahap</b>. Pindahkan ke <b>Refund</b> secara manual bila dana dikembalikan, dengan alasan gugur.'],
    ],
    'tips' => ['Unduhan yang putus di tengah jalan tidak menghabiskan jatah: dari HP atau komputer yang sama, pembeli bisa mengunduh sekali lagi dalam 10 menit setelah unduhan tercatat, tanpa dihitung.', 'Di <b>Pelacakan iklan</b>, Menunggu pembayaran dikirim sebagai InitiateCheckout dan Lunas & akses terkirim sebagai Purchase setelah Anda menyalakannya.'],
    'perhatian' => ['Lunas hanya dicatat lewat tombol <b>Pembayaran diterima</b>. Jangan memindah lead ke Lunas sebelum dana dicek.'],
];
