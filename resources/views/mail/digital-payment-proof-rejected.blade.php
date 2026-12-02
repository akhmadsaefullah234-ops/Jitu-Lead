<x-mail::message>
# Bukti transfer belum sesuai

Halo {{ $lead->name ?: 'Kak' }},

Admin {{ $tenant->name }} sudah mengecek bukti transfer untuk **{{ $product }}**, tetapi belum bisa mencocokkannya dengan dana yang masuk. Mohon unggah ulang bukti transfer yang jelas (terlihat nominal, tanggal, dan rekening tujuan) lewat tombol di bawah.

<x-mail::button :url="$proofUrl">
Unggah ulang bukti transfer
</x-mail::button>

Bila belum transfer, rincian rekening dan total ada di halaman yang sama.
</x-mail::message>
