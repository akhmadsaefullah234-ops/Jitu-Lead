<?php

return [
    'title' => 'Review Pelanggan',
    'group' => 'percakapan',
    'order' => 55,
    'industries' => ['retail'],
    'admin' => true,
    'menu' => 'Pengaturan & Alat > Review Pelanggan (setelah aktif juga di menu samping)',
    'intro' => '<p>Kumpulkan ulasan asli pembeli per produk dan varian: foto, video, kutipan teks, atau gambar chat yang dibuat sistem. Review hanya dikirim ke calon pembeli setelah Anda menyetujuinya dan pembelinya mengizinkan. Fitur ini <b>bawaan mati</b>.</p>',
    'steps' => [
        [
            'text' => 'Buka <b>Pengaturan & Alat > Review Pelanggan</b> lalu klik <b>Aktifkan Review Pelanggan</b>. Menu Review Pelanggan muncul di samping, dan pujian, foto, atau video dari pembeli yang paketnya sudah <b>diterima</b> otomatis masuk tab <b>Kandidat</b>. Keluhan, label paket, bukti bayar, pertanyaan, dan pesan berisi alamat tidak pernah jadi kandidat.',
            'alt' => 'Jendela Aktifkan Review Pelanggan',
            'shot' => ['page' => 'review-pelanggan', 'steps' => [['click' => 'button:has-text("Aktifkan Review Pelanggan")'], ['waitFor' => '.fi-modal-window:visible']],
                'highlight' => ['.fi-modal-window:visible']],
        ],
        [
            'text' => 'Di tab <b>Kandidat</b>, periksa isinya lalu klik <b>Setujui</b> (produk dan warna bisa dibetulkan), atau <b>⋮ > Tolak</b>. Kandidat tidak pernah disetujui sendiri. Nama, nomor HP, alamat, dan resi pembeli disembunyikan otomatis.',
            'alt' => 'Tab Kandidat dengan tombol Setujui dan Tolak',
            'shot' => ['page' => 'review-pelanggan', 'highlight' => ['.fi-tabs', '.fi-ta-row >> nth=0']],
        ],
        [
            'text' => 'Di tab <b>Disetujui</b>, klik <b>⋮ > Minta izin</b> pada review yang belum diizinkan. Teks permintaannya bisa Anda ubah dan baru dikirim lewat WhatsApp saat Anda klik <b>Kirim</b>. Balasan <b>YA</b> dari pembeli langsung mengizinkan, <b>TIDAK</b> menolak. Izin juga bisa ditandai manual (<b>Izin sudah diberikan</b>) atau dicabut kapan saja (<b>Cabut izin</b>).',
            'alt' => 'Tab Disetujui dengan kolom Izin pembeli',
            'shot' => ['page' => 'review-pelanggan?status=approved', 'highlight' => ['.fi-ta-table']],
        ],
        [
            'text' => 'Klik <b>Tambah review</b> untuk mengunggah foto atau video pembeli, memilih foto dari Pustaka media, atau menulis kutipan ulasan. Review yang Anda tambahkan langsung Disetujui; nyalakan <b>Pembeli sudah mengizinkan</b> hanya bila pembeli sudah setuju. Setiap file bisa diunduh lewat <b>⋮ > Unduh</b>.',
            'alt' => 'Jendela Tambah review',
            'shot' => ['page' => 'review-pelanggan', 'steps' => [['click' => 'button:has-text("Tambah review")'], ['waitFor' => '.fi-modal-window:visible']],
                'highlight' => ['.fi-modal-window:visible']],
        ],
        [
            'text' => 'Di <b>Inbox</b>, setiap pesan pembeli punya tautan <b>Jadikan review</b>: simpan sebagai kutipan, foto, video, atau <b>Gambar chat</b> dari beberapa pesan pilihan. Gambar chat dibuat sistem dari teks pesan, bukan tangkapan layar, dan data pribadi disembunyikan. Review dari admin langsung Disetujui; dari agen masuk Kandidat. Untuk mengirim, pilih <b>Aksi lain > Kirim review pelanggan</b>.',
            'alt' => 'Tautan Jadikan review di Inbox',
        ],
        [
            'text' => 'Bila ingin AI ikut mengirim, klik <b>Izinkan AI mengirim review</b> (bawaan mati). Saat pembeli ragu ("ori kak?", "bahannya bagus?", "takut tidak sesuai", "ada testimoni?"), AI menjawab pertanyaannya lalu mengirim paling banyak 2 review yang cocok dengan produk dan warnanya, sekali per percakapan.',
            'alt' => 'Tombol Izinkan AI mengirim review',
        ],
    ],
    'penting' => [
        'Review hanya terkirim bila statusnya Disetujui dan pembelinya mengizinkan, untuk CS maupun AI.',
        'AI tidak mengarang review atau angka kepuasan, tidak mengubah isi review, dan tidak membalas keluhan dengan review.',
        'Video disimpan dan bisa diunduh, tetapi belum bisa dikirim dari sistem (gateway WhatsApp hanya mengirim gambar dan dokumen). Kirim video dari HP.',
    ],
    'perhatian' => ['Review hanya terlihat oleh agensi Anda. Menghapus lead pembeli secara permanen juga menghapus reviewnya.'],
];
