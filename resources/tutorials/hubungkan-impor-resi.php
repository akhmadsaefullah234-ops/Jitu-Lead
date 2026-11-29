<?php

return [
    'title' => 'Hubungkan dan impor resi',
    'group' => 'pengiriman',
    'order' => 80,
    'industries' => ['retail'],
    'menu' => 'Pengiriman > Hubungkan resi di lead, dan Impor resi di daftar Lead',
    'intro' => '<p>Untuk resi yang dibuat di luar JITU LEAD, misalnya langsung di Everpro. Resi itu ikut dilacak, tetapi tidak bisa dibatalkan dari JITU LEAD.</p>',
    'steps' => [
        [
            'text' => 'Satu lead: buka lead, klik <b>Pengiriman</b> lalu <b>Hubungkan resi</b>. Ketik nomor resi: bila order itu ada di Everpro, <b>Kurir</b>, <b>Cara bayar</b> (COD/Transfer) dan <b>Total COD</b> terisi dari order Everpro; bila tidak, dari lead. Periksa dan ubah bila salah. Bila cara bayar lead kosong, pilih sendiri (tidak dianggap transfer); COD wajib dengan total. <b>Kirim nomor resi ke pembeli sekarang</b> bawaannya mati; <b>Bila paket sudah diterima, pindahkan lead ke Selesai</b> bawaannya nyala.',
            'alt' => 'Jendela Hubungkan resi dengan nomor resi, kurir, cara bayar, total COD, dan dua pilihan',
            'shot' => ['page' => 'leads', 'steps' => [['click' => 'text="Dedi Contoh"'], ['click' => '.fi-header button:has-text("Pengiriman")'], ['click' => '.fi-dropdown-panel:visible button:has-text("Hubungkan resi")'], ['waitFor' => '.fi-modal-window:visible']],
                'highlight' => ['.fi-modal-window:visible .fi-modal-content']],
        ],
        [
            'text' => 'Banyak sekaligus: di daftar <b>Lead</b> klik <b>Impor resi</b>, lalu <b>Unggah file ekspor</b> (CSV atau XLSX dari dashboard penyedia, maksimal 500 baris, berisi nomor resi, nama, dan HP penerima).',
            'alt' => 'Halaman Impor resi dengan tombol Unggah file ekspor',
            'shot' => ['page' => 'import-resi', 'highlight' => ['.fi-header button:has-text("Unggah file ekspor")']],
        ],
    ],
    'tips' => [
        'Setelah unggah, periksa tebakan kolom dan pencocokan. Baris <b>Cocok</b> sudah dipilih; baris lain pilih lead-nya atau biarkan Lewati. Klik <b>Simpan yang dipilih</b>.',
        'Bila muncul peringatan (cara bayar atau total Everpro berbeda dari lead, atau nomor resi tidak cocok dengan kurirnya, mis. resi SPXID dengan kurir JNE), periksa dulu lalu centang <b>Saya sudah memeriksa perbedaan di atas</b>. Data lead tidak diubah.',
        'Di Impor resi, periksa kolom <b>Bayar</b> tiap baris: terisi dari Everpro atau lead. Baris yang cara bayarnya belum diketahui harus dipilih COD atau Transfer, kalau tidak baris itu tidak disimpan.',
        'Salah cara bayar pada resi yang sudah terhubung? Admin bisa memperbaikinya di menu <b>Pengiriman</b>: tombol <b>Ubah cara bayar</b> di baris kiriman. Tidak ada pesan ke pembeli.',
        'Nomor berawalan TRD adalah nomor order Everpro, bukan resi. JITU LEAD mencari nomor resi aslinya sendiri.',
    ],
];
