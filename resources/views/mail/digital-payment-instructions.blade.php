<x-mail::message>
# Instruksi pembayaran

Halo {{ $lead->name ?: 'Kak' }},

Terima kasih, pembelian **{{ $product }}** di **{{ $tenant->name }}** sudah kami catat.

Total transfer: **{{ $amount }}**
@if ($code !== null)

3 digit terakhir ({{ $code }}) adalah kode unik. Mohon transfer tepat sampai 3 digit terakhir agar mudah kami cek.
@endif

Silakan transfer ke:
@foreach ($accounts as $account)
- {{ $account }}
@endforeach
@if ($due)

Mohon transfer sebelum {{ $due }}.
@endif

Setelah transfer, kirim foto bukti transfernya dengan membalas chat WhatsApp {{ $tenant->name }}. Admin kami mengecek dulu, lalu akses produk dikirim ke email ini dan ke WhatsApp Anda.
@if ($wa)

<x-mail::button :url="$wa">
Kirim bukti lewat WhatsApp
</x-mail::button>
@endif
</x-mail::message>
