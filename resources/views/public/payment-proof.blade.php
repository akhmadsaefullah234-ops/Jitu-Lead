<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>Unggah bukti transfer - {{ $tenant->name }}</title>
    <style>
        body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", sans-serif; background: #f3f4f6; color: #111827; line-height: 1.55; }
        main { max-width: 30rem; margin: 1.5rem auto; padding: 0 1rem; }
        .card { background: #fff; border-radius: 1rem; padding: 1.5rem 1.25rem; }
        h1 { font-size: 1.35rem; margin: 0 0 .25rem; }
        .muted { color: #4b5563; font-size: .95rem; }
        .total { font-size: 1.5rem; font-weight: 700; margin: .25rem 0 0; }
        .box { background: #f9fafb; border: 1px solid #e5e7eb; border-radius: .75rem; padding: .75rem 1rem; margin: 1rem 0; }
        .box ul { padding-left: 1.2rem; margin: .35rem 0 0; }
        .ok { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; border-radius: .75rem; padding: .75rem 1rem; margin: 1rem 0; }
        .err { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; border-radius: .75rem; padding: .75rem 1rem; margin: 1rem 0; }
        .status { display: inline-block; background: #fef3c7; color: #92400e; border-radius: 999px; padding: .15rem .65rem; font-size: .85rem; font-weight: 600; }
        label { display: block; font-weight: 600; margin: 1rem 0 .35rem; }
        input[type=file] { display: block; width: 100%; box-sizing: border-box; padding: .75rem; border: 2px dashed #9ca3af; border-radius: .75rem; background: #fff; font-size: 1rem; }
        textarea { display: block; width: 100%; box-sizing: border-box; padding: .6rem .75rem; border: 1px solid #d1d5db; border-radius: .6rem; font: inherit; min-height: 4.5rem; }
        .btn { display: block; width: 100%; text-align: center; background: #047857; color: #fff; font-weight: 600; font-size: 1.05rem; text-decoration: none; padding: .9rem 1rem; border: 0; border-radius: .75rem; margin: 1.25rem 0 .5rem; cursor: pointer; }
        .btn:focus-visible, input:focus-visible, textarea:focus-visible { outline: 3px solid #f59e0b; outline-offset: 2px; }
        .hp { position: absolute; left: -9999px; width: 1px; height: 1px; overflow: hidden; }
        small { color: #6b7280; }
    </style>
</head>
<body>
<main>
    <div class="card">
        @if ($paid)
            <h1>Pembayaran sudah diterima ✅</h1>
            <p class="muted" style="margin:0">Terima kasih, {{ $lead->name ?: 'Kak' }}. Pembayaran <strong>{{ $product }}</strong> di {{ $tenant->name }} sudah dikonfirmasi admin. Tidak perlu mengirim bukti lagi.</p>
            @if ($accessUrl)
                <a class="btn" href="{{ $accessUrl }}" rel="noopener noreferrer">Buka halaman akses</a>
            @else
                <p class="muted">Tautan akses dikirim ke email Anda. Belum masuk? Cek folder Spam atau Promosi.</p>
            @endif
        @else
            <h1>Unggah bukti transfer</h1>
            <p class="muted" style="margin:0">Pembelian <strong>{{ $product }}</strong> di {{ $tenant->name }} atas nama {{ $lead->name ?: 'Anda' }}.</p>

            @if ($sent)
                <div class="ok" role="status"><strong>Bukti diterima, admin akan mengecek.</strong> Setelah dana dicek masuk, akses produk dikirim ke email Anda.</div>
            @endif
            @foreach ($problems as $error)
                <div class="err" role="alert">{{ $error }}</div>
            @endforeach

            @if ($checking)
                <p style="margin:1rem 0 0">Status: <span class="status">sedang diperiksa</span> <small>({{ $waiting }} berkas terkirim)</small></p>
            @endif

            @if ($amount)
                <div class="box">
                    <div class="muted">Total transfer</div>
                    <p class="total">{{ $amount }}</p>
                    @if ($code !== null)<small>3 digit terakhir ({{ $code }}) adalah kode unik, mohon transfer tepat.</small>@endif
                    @if ($accounts)
                        <div class="muted" style="margin-top:.6rem">Rekening tujuan:</div>
                        <ul>@foreach ($accounts as $account)<li>{{ $account }}</li>@endforeach</ul>
                    @endif
                    @if ($due)<div class="muted" style="margin-top:.6rem">Batas bayar: {{ $due }}</div>@endif
                </div>
            @endif

            @if ($full)
                <p class="muted">{{ $full }}</p>
            @else
                <form method="post" action="{{ $action }}" enctype="multipart/form-data">
                    <label for="bukti">{{ $waiting ? 'Kirim bukti lain (opsional)' : 'Foto atau PDF bukti transfer' }}</label>
                    <input id="bukti" name="bukti" type="file" accept="image/jpeg,image/png,image/webp,application/pdf" required>
                    <small>JPG, PNG, WebP, atau PDF. Maksimal 5 MB. Bisa unggah ulang sampai {{ $maxWaiting }} berkas.</small>

                    <label for="catatan">Catatan (opsional)</label>
                    <textarea id="catatan" name="catatan" maxlength="500" placeholder="Misal: transfer dari rekening atas nama ..."></textarea>

                    <div class="hp" aria-hidden="true"><label for="website">Situs web</label><input id="website" name="website" type="text" tabindex="-1" autocomplete="off"></div>

                    <button class="btn" type="submit">Kirim bukti transfer</button>
                </form>
            @endif
            <p class="muted" style="margin:.5rem 0 0">Admin mengecek mutasi rekening dulu. Pembelian baru dinyatakan lunas setelah admin mengonfirmasi.</p>
        @endif
    </div>
</main>
</body>
</html>
