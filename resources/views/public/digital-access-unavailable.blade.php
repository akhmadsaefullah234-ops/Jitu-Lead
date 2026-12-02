<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Akses belum tersedia - {{ $tenant->name }}</title>
    <style>
        body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", sans-serif; background: #f3f4f6; color: #111827; line-height: 1.55; }
        .card { max-width: 30rem; margin: 1.5rem auto; background: #fff; border-radius: 1rem; padding: 1.5rem 1.25rem; }
    </style>
</head>
<body>
<div class="card">
    <h1 style="font-size:1.3rem;margin:0 0 .5rem">Akses belum tersedia</h1>
    <p style="margin:0">Tautan ini tidak bisa dibuka{{ filled($problem ?? null) ? ' ('.$problem.')' : '' }}.</p>
    @if ($canAsk ?? false)
        <p style="margin:.5rem 0 0">Tautan ini sudah dipakai untuk unduhan. Bila unduhan gagal atau berkasnya hilang, balas pesan {{ ($email ?? false) ? 'WhatsApp atau email' : 'WhatsApp' }} dari {{ $tenant->name }} dan kami kirim tautan baru (maksimal {{ $resends ?? 3 }} kali).</p>
    @else
        <p style="margin:.5rem 0 0">Balas chat WhatsApp {{ $tenant->name }}, admin akan membantu.</p>
    @endif
</div>
</body>
</html>
