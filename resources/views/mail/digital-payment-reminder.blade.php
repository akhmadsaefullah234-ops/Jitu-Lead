<x-mail::message>
# Pengingat pembayaran

{!! nl2br(e($text)) !!}
@if ($amount)

Total transfer: **{{ $amount }}**{{ $due ? ', sebelum '.$due : '' }}. Rekening tujuan ada di email instruksi pembayaran sebelumnya.
@endif

Setelah transfer, kirim foto bukti transfernya dengan membalas chat WhatsApp {{ $tenant->name }}.
</x-mail::message>
