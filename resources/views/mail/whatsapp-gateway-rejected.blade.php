<x-mail::message>
# Gateway WhatsApp ditolak WhatsApp

WhatsApp menolak koneksi gateway berulang kali (kode **405**). Nomor **{{ $channelName }}** ({{ $tenantName }}) terputus, dan nomor lain di gateway yang sama kemungkinan ikut terputus.

Login nomor masih utuh, jadi agensi **tidak** diminta scan QR ulang. Di CRM nomornya tampil "Gateway ditolak WhatsApp, pengelola sedang menangani."

Gateway sudah mencoba sumber versi WhatsApp Web lain secara otomatis. Bila belum pulih, cek log gateway:

`journalctl -u jitu-gateway --since "1 hour ago" | grep 405`

<x-mail::button :url="$url">
Buka panel admin
</x-mail::button>
</x-mail::message>
