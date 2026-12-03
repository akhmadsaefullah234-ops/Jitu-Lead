<?php

return [
    'title' => 'Data dan privasi',
    'group' => 'akun',
    'order' => 50,
    'admin' => true,
    'menu' => 'Menu akun (kanan atas) > Profil agensi > Data & privasi',
    'intro' => '<p>Mengunduh semua data toko, mengatur izin unduh data lead oleh pengelola platform, atau menghapus akun beserta datanya.</p>',
    'steps' => [
        [
            'text' => 'Klik <b>Unduh semua data (ZIP)</b>: satu berkas berisi CSV lead dan aktivitasnya, percakapan WhatsApp, {katalog}, landing page, aturan follow-up, pengetahuan AI, anggota tim, langganan, dan chat support. Kata sandi dan kunci integrasi tidak disertakan.',
            'alt' => 'Bagian Unduh data Anda dengan tombol Unduh semua data (ZIP)',
            'shot' => ['page' => 'data-privacy', 'highlight' => ['button:has-text("Unduh semua data (ZIP)"), a:has-text("Unduh semua data (ZIP)")']],
        ],
        [
            'text' => '<b>Izinkan pengelola platform mengunduh data lead</b> bawaan mati. Bila Anda klik <b>Izinkan unduh</b>, pengelola JITU LEAD boleh mengunduh nama, nomor HP, kota/kecamatan, sumber, tahap, produk, nilai, tanggal, dan status kiriman lead Anda untuk analisis pasar. Isi chat, bukti bayar, dan data rekening tidak ikut. Waktu, nama Anda, dan versi teks izin dicatat. Setiap unduhan tampil di <b>Riwayat unduhan oleh pengelola platform</b>. Klik <b>Cabut izin unduh</b> kapan saja: berlaku seketika.',
            'alt' => 'Bagian Izinkan pengelola platform mengunduh data lead dengan tombol Izinkan unduh',
            'shot' => ['page' => 'data-privacy', 'highlight' => ['#izin-unduh-platform']],
        ],
        [
            'text' => '<b>Hapus agensi dan semua datanya</b> menghapus akun secara permanen dan seketika. Hanya admin yang bisa.',
            'alt' => 'Bagian Hapus agensi',
            'shot' => ['page' => 'data-privacy', 'highlight' => ['button:has-text("Hapus agensi dan semua datanya")']],
        ],
    ],
    'penting' => ['Berkas unduhan berisi data pribadi pembeli. Simpan dengan aman dan jangan dibagikan sembarangan.', 'Hanya admin agensi yang bisa memberi atau mencabut izin unduh platform. Tanpa izin, pengelola platform hanya melihat jumlah lead, bukan datanya.'],
];
