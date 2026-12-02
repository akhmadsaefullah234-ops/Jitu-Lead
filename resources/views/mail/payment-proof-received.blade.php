<x-mail::message>
# Bukti transfer masuk, perlu dicek

Halo,

@if ($uploaded ?? false)
**{{ $lead->name }}**{{ $lead->email ? ' ('.$lead->email.')' : '' }} di agensi **{{ $tenant->name }}** baru saja mengunggah bukti transfer lewat halaman unggah dari email instruksi bayar.

Lihat berkasnya di halaman lead dan cek mutasi rekening. Bila dana sudah masuk, tekan **Pembayaran diterima** {{ $next }}. Bila buktinya belum sesuai, tekan **Bukti belum sesuai**: pembeli diminta mengunggah ulang lewat email. Sistem tidak pernah menandai lunas dari bukti, jadi pembeli menunggu konfirmasi dari Anda.

<x-mail::button :url="$url">
Buka lead
</x-mail::button>
@else
**{{ $lead->name }}**{{ $lead->phone ? ' ('.$lead->phone.')' : '' }} di agensi **{{ $tenant->name }}** sedang di tahap menunggu pembayaran dan baru saja mengirim gambar lewat WhatsApp. Kemungkinan itu bukti transfer.

Cek gambarnya dan mutasi rekening. Bila dana sudah masuk, tekan **Pembayaran diterima** di Inbox atau di halaman lead {{ $next }}. AI tidak pernah menyatakan pembayaran diterima, jadi pembeli menunggu konfirmasi dari Anda.

<x-mail::button :url="$url">
Buka chat
</x-mail::button>
@endif
</x-mail::message>
