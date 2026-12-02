<x-mail::message>
# Email uji pengirim {{ $agency }}

Email ini dikirim dari **{{ $name }} &lt;{{ $address }}&gt;**. Bila sampai di kotak masuk (bukan spam), domain pengirimnya siap dipakai.

- **Reply-To:** {{ $replyTo ?? 'tidak ada' }}
- **Langkah berikutnya:** buka /admin > Agensi > Email pengirim, nyalakan "Domain sudah diverifikasi di Resend", lalu simpan.

Bila email ini masuk spam atau tidak sampai, cek status domain di Resend dan catatan DNS-nya (docs/agency-sender.md).
</x-mail::message>
