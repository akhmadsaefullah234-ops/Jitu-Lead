<x-mail::message>
@if ($resent ?? false)
# Tautan akses Anda

Halo {{ $lead->name ?: 'Kak' }},

Ini tautan akses **{{ $lead->property?->name ?? 'produk' }}** dari **{{ $tenant->name }}** yang Anda minta. Tautan sebelumnya tidak berlaku lagi bila ini tautan baru.
@else
# Pembayaran diterima

Halo {{ $lead->name ?: 'Kak' }},

Pembayaran **{{ $lead->property?->name ?? 'produk' }}** di **{{ $tenant->name }}** sudah kami terima. Terima kasih.
@endif

Tautan di bawah khusus untuk Anda dan berlaku {{ $days }} hari{{ ($downloads ?? null) ? ' untuk '.$downloads.' kali unduh' : '' }}. Jangan dibagikan ke orang lain.

<x-mail::button :url="$link">
Buka akses
</x-mail::button>

@if ($downloads ?? null)
Bila unduhan gagal atau berkasnya hilang, balas email ini atau chat WhatsApp {{ $tenant->name }} dan kami kirim tautan baru (maksimal {{ \App\Digital\DigitalAccesses::MAX_RESENDS }} kali).
@else
Kalau ada kendala, balas chat WhatsApp {{ $tenant->name }}.
@endif
</x-mail::message>
