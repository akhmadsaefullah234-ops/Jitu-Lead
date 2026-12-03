<?php

return [
    'title' => 'Menu Pengiriman dan cetak label',
    'group' => 'pengiriman',
    'order' => 50,
    'industries' => ['retail'],
    'menu' => 'Pengiriman',
    'intro' => '<p>Semua kiriman yang dibuat lewat penyedia pengiriman. Menu ini tampil bila akun sudah terhubung ke Everpro.</p>',
    'steps' => [
        [
            'text' => 'Buka <b>Pengiriman</b>. Tab yang tersedia: Menunggu resi, Menunggu saldo, <b>Belum dicetak</b> (terbuka pertama, resi terlama di atas), Sudah dicetak menunggu dijemput, <b>Gagal dijemput</b>, Dalam perjalanan, <b>Gagal dikirim</b>, Perlu tindakan, Selesai, dan Dibatalkan.',
            'alt' => 'Halaman Kiriman dengan tab Menunggu resi, Belum dicetak, Dalam perjalanan, Perlu tindakan',
            'shot' => ['page' => 'kiriman', 'highlight' => ['.fi-tabs']],
        ],
        [
            'text' => 'Klik <b>Cetak semua yang belum dicetak (N)</b> untuk satu PDF berisi semua label, urut dari resi terlama. Nyalakan pilihan daftar pengemasan bila perlu halaman pertama berisi daftar barang. Setelah PDF jadi, kiriman pindah ke tab Sudah dicetak.',
            'alt' => 'Jendela Cetak semua label yang belum dicetak',
            'shot' => ['page' => 'kiriman', 'steps' => [['click' => 'button:has-text("Cetak semua yang belum dicetak")'], ['waitFor' => '.fi-modal-window:visible']],
                'highlight' => ['.fi-modal-window:visible .fi-modal-content']],
        ],
        [
            'text' => 'Untuk sebagian saja, centang barisnya lalu pilih <b>Tindakan > Cetak label terpilih</b>, atau klik <b>Cetak</b> di satu baris. <b>Tandai sudah dicetak</b> memindahkan baris tanpa mencetak.',
            'alt' => 'Tombol Cetak, Tandai sudah dicetak, dan Batalkan di baris kiriman',
            'shot' => ['page' => 'kiriman', 'highlight' => ['.fi-ta-row >> nth=0 >> .fi-ta-actions']],
        ],
        [
            'text' => 'Klik <b>Batalkan</b> di baris kiriman untuk membatalkan pesanan itu di penyedia (hanya sebelum paket diambil kurir). Jendela konfirmasi menyebut resi atau nomor pesanan dan nama pembeli; isi <b>Alasan</b> bila perlu (bawaan: Dibatalkan toko). Kiriman langsung pindah ke tab Dibatalkan. Kiriman yang sudah diambil kurir tidak bisa dibatalkan dari sini: arahkan kursor ke statusnya, lalu hubungi penyedia.',
            'alt' => 'Jendela Batalkan kiriman dengan nomor resi, nama pembeli, dan kolom Alasan',
            'shot' => ['page' => 'kiriman', 'steps' => [['click' => '.fi-ta-row >> nth=0 >> button:has-text("Batalkan")'], ['waitFor' => '.fi-modal-window:visible']],
                'highlight' => ['.fi-modal-window:visible .fi-modal-content']],
        ],
        [
            'text' => 'Admin dan team leader bisa <b>Hapus</b> kiriman dari daftar bila kiriman itu tidak lagi aktif di penyedia: sudah dibatalkan, gagal sebelum diterima penyedia, atau resi yang ditautkan manual. Hapus tidak membatalkan apa pun di penyedia; kiriman yang masih aktif harus dibatalkan dulu. Setelah dihapus, lead bisa dibuatkan resi baru. Untuk banyak kiriman sekaligus, centang barisnya lalu pilih <b>Tindakan > Batalkan terpilih</b> atau <b>Hapus terpilih</b> (paling banyak 50 sekali jalan; yang tidak memenuhi syarat dilewati dan disebutkan).',
            'alt' => 'Tab Dibatalkan dengan tombol Hapus di baris kiriman',
            'shot' => ['page' => 'kiriman', 'steps' => [['click' => '.fi-tabs-item:has-text("Dibatalkan")'], ['wait' => 800], ['scroll' => '.fi-ta-row >> nth=0 >> button:has-text("Hapus")']],
                'highlight' => ['.fi-ta-row >> nth=0 >> button:has-text("Hapus")', '.fi-tabs-item:has-text("Dibatalkan")']],
        ],
        [
            'text' => '<b>Riwayat cetak</b> menyimpan setiap cetakan beserta tautan unduhnya.',
            'alt' => 'Jendela Riwayat cetak label',
            'shot' => ['page' => 'kiriman', 'steps' => [['click' => 'button:has-text("Riwayat cetak")'], ['waitFor' => '.fi-modal-window:visible']],
                'highlight' => ['.fi-modal-window:visible .fi-modal-content']],
        ],
        [
            'text' => 'Tab <b>Gagal dijemput</b> (angka merah) berisi paket yang kurirnya datang tetapi tidak mengambil paket, sudah dicetak maupun belum. Selesaikan hari itu juga dengan kurir. Yang paling lama gagal ada di atas; kolom <b>Gagal dijemput sejak</b> menunjukkan tanggal dan sudah berapa hari, dan <b>Alasan kurir</b> menampilkan keterangan kurir, mis. SHIPMENT NOT READY. Paket yang belum dicetak bisa dicetak dari sini (per baris, terpilih, atau Cetak semua) dan tetap di tab ini sampai status kurir berubah.',
            'alt' => 'Tab Gagal dijemput dengan kolom tanggal gagal dan alasan kurir',
            'shot' => ['page' => 'kiriman', 'steps' => [['click' => '.fi-tabs-item:has-text("Gagal dijemput")'], ['wait' => 800]], 'mobile' => true,
                'highlight' => ['.fi-tabs-item:has-text("Gagal dijemput")', '.fi-ta-row >> nth=0']],
        ],
        [
            'text' => 'Klik <b>Salin daftar resi</b> untuk teks siap tempel ke kurir atau penyedia: satu baris per paket (nomor resi, kurir, nama pembeli, tanggal gagal), dikelompokkan per kurir, tanpa nomor HP dan alamat. Daftar mengikuti filter dan pencarian; untuk sebagian saja, centang barisnya lalu pilih <b>Tindakan > Salin daftar resi terpilih</b>. Klik <b>Salin</b>, lalu minta jemput ulang lewat dashboard penyedia atau kurir.',
            'alt' => 'Jendela Daftar resi gagal dijemput dengan tombol Salin',
            'shot' => ['page' => 'kiriman', 'steps' => [['click' => '.fi-tabs-item:has-text("Gagal dijemput")'], ['wait' => 800], ['click' => 'button:has-text("Salin daftar resi")'], ['waitFor' => '.fi-modal-window:visible']],
                'highlight' => ['.fi-modal-window:visible .fi-modal-content']],
        ],
        [
            'text' => 'Tab <b>Gagal dikirim</b> (angka merah) berisi paket yang kurirnya gagal mengantar atau sedang dikembalikan ke toko. Yang paling lama gagal ada di atas. Tiap baris menunjukkan nomor HP pembeli (klik untuk <b>Buka chat</b>), resi, kurir, COD atau total, <b>Alasan kurir terakhir</b>, jumlah <b>Percobaan antar</b>, <b>Gagal antar sejak</b> (tanggal dan sudah berapa hari), status <b>Follow up otomatis</b>, dan <b>Catatan CS terakhir</b>. Paket keluar sendiri dari tab ini begitu diterima, sudah kembali ke toko, atau dibatalkan.',
            'alt' => 'Tab Gagal dikirim dengan kolom nomor HP, alasan kurir, percobaan antar, dan follow up otomatis',
            'shot' => ['page' => 'kiriman', 'steps' => [['click' => '.fi-tabs-item:has-text("Gagal dikirim")'], ['wait' => 800]], 'mobile' => true,
                'highlight' => ['.fi-tabs-item:has-text("Gagal dikirim")', '.fi-ta-row >> nth=0']],
        ],
        [
            'text' => 'Setelah menghubungi pembeli, klik <b>Catat tindak lanjut</b> di baris itu: pilih Antar ulang diminta, Alamat diperbarui, Pembeli menolak, atau Tidak bisa dihubungi, lalu <b>Penyebab gagal/retur</b> (Kesalahan pembeli, Kesalahan kurir, Alamat, Lainnya) dan catatan. Catatan ini hanya disimpan di JITU LEAD, tidak mengirim pesan ke pembeli. <b>Salin data untuk kurir</b> menyiapkan resi, penerima, nomor HP, alamat, alasan kurir, dan tindak lanjut untuk ditempel ke kurir atau penyedia; untuk beberapa paket, centang barisnya lalu pilih <b>Tindakan > Salin data untuk kurir (terpilih)</b>.',
            'alt' => 'Jendela Catat tindak lanjut dengan pilihan tindak lanjut, penyebab, dan catatan',
            'shot' => ['page' => 'kiriman', 'steps' => [['click' => '.fi-tabs-item:has-text("Gagal dikirim")'], ['wait' => 800], ['click' => '.fi-ta-row >> nth=0 >> button:has-text("Catat tindak lanjut")'], ['waitFor' => '.fi-modal-window:visible']],
                'highlight' => ['.fi-modal-window:visible .fi-modal-content']],
        ],
        [
            'text' => 'Tab <b>Perlu tindakan</b> berisi resi gagal dibuat, label gagal diambil, dan paket yang sudah kembali ke toko. Bila label gagal diambil, klik <b>Ambil ulang label</b> di baris itu.',
            'alt' => 'Tab Perlu tindakan',
            'shot' => ['page' => 'kiriman', 'steps' => [['click' => '.fi-tabs-item:has-text("Perlu tindakan")'], ['wait' => 500]],
                'highlight' => ['.fi-tabs-item:has-text("Perlu tindakan")']],
        ],
    ],
    'tips' => ['Cari berdasarkan nama, HP, atau nomor resi. Filter tersedia untuk tanggal resi, kurir, cara bayar (COD atau transfer), dan produk.', 'Admin melihat tombol <b>Riwayat Pembeli</b> di kanan atas: semua pembeli dengan hasil kirimannya, penilaian riwayat kirim, dan unduhan Excel (lihat bab Riwayat Pembeli).'],
    'perhatian' => ['Jemput ulang dan antar ulang belum bisa diminta dari JITU LEAD: minta lewat dashboard penyedia atau kurir. Paket keluar sendiri dari tab Gagal dijemput begitu kurir mengambilnya atau kirimannya dibatalkan.', 'Tautan PDF berlaku 1 jam. Label tiap paket disimpan 90 hari, dan PDF cetakan di Riwayat cetak 30 hari.'],
];
