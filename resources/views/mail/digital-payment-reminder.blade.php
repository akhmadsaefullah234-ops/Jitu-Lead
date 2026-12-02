<x-mail::message>
# Pengingat pembayaran

{!! nl2br(e($text)) !!}
@if ($amount)

Total transfer: **{{ $amount }}**{{ $due ? ', sebelum '.$due : '' }}. Rekening tujuan ada di email instruksi pembayaran sebelumnya{{ ($proofUrl ?? null) ? ' dan di halaman unggah bukti' : '' }}.
@endif

@if ($proofUrl ?? null)
Sudah transfer? Unggah foto atau PDF bukti transfernya lewat tombol di bawah.

<x-mail::button :url="$proofUrl">
Unggah bukti transfer
</x-mail::button>
@if ($wa ?? null)

Bisa juga kirim bukti lewat [WhatsApp {{ $tenant->name }}]({{ $wa }}).
@endif
@else
Setelah transfer, kirim foto bukti transfernya dengan membalas chat WhatsApp {{ $tenant->name }}.
@endif
</x-mail::message>
