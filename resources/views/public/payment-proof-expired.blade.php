@php($profile = \App\Agency\AgencyProfile::for($tenant))
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Tautan kedaluwarsa - {{ $tenant->name }}</title>
    <style>
        body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", sans-serif; background: #f3f4f6; color: #111827; line-height: 1.55; }
        .card { max-width: 30rem; margin: 1.5rem auto; background: #fff; border-radius: 1rem; padding: 1.5rem 1.25rem; }
    </style>
</head>
<body>
<div class="card">
    <h1 style="font-size:1.3rem;margin:0 0 .5rem">Tautan sudah kedaluwarsa</h1>
    <p style="margin:0">Batas waktu unggah bukti transfer untuk pembelian ini sudah lewat. Hubungi {{ $tenant->name }}@if ($profile->whatsapp()) lewat <a href="https://wa.me/{{ $profile->whatsapp() }}" rel="noopener">WhatsApp</a>@endif@if ($profile->email()) atau email {{ $profile->email() }}@endif, admin akan membantu.</p>
</div>
</body>
</html>
