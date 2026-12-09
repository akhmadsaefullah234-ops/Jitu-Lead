@extends('store.layout', ['noindex' => true, 'noBottomNav' => true, 'bodyClass' => 'has-bar'])
@section('content')
    @php
        $parts = \App\LeadForms\FormFields::addressParts($address);
        $label = fn ($p) => \App\LeadForms\FormFields::partLabel($address, $p);
        $hint = fn ($p) => \App\LeadForms\FormFields::partPlaceholder($address, $p);
    @endphp
    <style>
        form[data-checkout] { display: grid; gap: 12px; }
        .steps { display: flex; gap: 4px; margin: 0 0 12px; padding: 0; list-style: none; counter-reset: s; }
        .steps li { flex: 1; display: flex; flex-direction: column; align-items: center; gap: 4px; font-size: 12px; color: var(--muted); position: relative; text-align: center; }
        .steps li::before { counter-increment: s; content: counter(s); width: 26px; height: 26px; border-radius: 999px; display: grid; place-items: center; background: #e5e7eb; color: var(--muted); font-weight: 700; font-size: 13px; position: relative; z-index: 1; }
        .steps li + li::after { content: ""; position: absolute; top: 13px; right: 50%; width: 100%; height: 2px; background: #e5e7eb; }
        .steps li.done::before { content: "✓"; background: var(--ok); color: #fff; }
        .steps li.done + li::after, .steps li.done::after { background: var(--ok); }
        .steps li.now { color: var(--ink); font-weight: 600; }
        .steps li.now::before { background: var(--p); color: #fff; }
        .stp { display: flex; align-items: center; gap: 10px; margin: 0 0 4px; }
        .stp b { width: 26px; height: 26px; border-radius: 999px; background: var(--p); color: #fff; display: grid; place-items: center; font-size: 13px; flex: none; }
        .opt { display: flex; gap: 10px; align-items: flex-start; border: 1px solid #d1d5db; border-radius: 10px; padding: 12px; margin-top: 8px; cursor: pointer; background: #fff; }
        .opt input { margin-top: 3px; accent-color: var(--p); }
        .opt:has(input:checked) { border-color: var(--p); box-shadow: 0 0 0 1px var(--p); background: color-mix(in srgb, var(--p) 4%, #fff); }
        .sum td { padding: 4px 0; font-size: 14px; } .sum td + td { text-align: right; }
        .sum tr.tot td { padding-top: 10px; border-top: 1px dashed var(--line); font-size: 16px; }
        .two { display: grid; gap: 0 12px; }
        .sk { background: linear-gradient(100deg, #eef1f5 30%, #f8fafc 50%, #eef1f5 70%); background-size: 200% 100%; animation: shim 1.2s linear infinite; border-radius: 6px; }
        .alert { background: #fef2f2; border: 1px solid #fecaca; color: var(--bad); border-radius: 10px; padding: 10px 12px; font-size: 14px; }
        .alert:empty { display: none; }
        .paybar .tot { flex: 1; min-width: 0; }
        .paybar .tot small { display: block; color: var(--muted); font-size: 12px; }
        .paybar .tot strong { font-size: 18px; color: var(--a); }
        .paybar .btn { min-width: 150px; }
        @media (min-width: 720px) { .two { grid-template-columns: 1fr 1fr; } }
        @media (min-width: 960px) {
            form[data-checkout] { grid-template-columns: minmax(0, 1fr) 380px; gap: 20px; align-items: start; }
            .side { position: sticky; top: 90px; }
            .paybar { display: grid !important; gap: 10px; }
            .paybar .btn { width: 100%; }
        }
    </style>
    <h1>Checkout</h1>
    <ol class="steps" data-steps aria-label="Langkah"><li class="now" data-step="1">Alamat</li><li data-step="2">Kurir</li><li data-step="3">Pembayaran</li></ol>
    <form data-checkout novalidate>
        <div style="display:grid;gap:12px;min-width:0">
        <div data-errors class="alert" role="alert"></div>
        <div class="box">
            <div class="stp"><b>1</b><h2>Alamat pengiriman</h2></div>
            <div class="two">
            <div><label class="l" for="f-nama">Nama penerima</label>
            <input class="f" id="f-nama" name="nama" autocomplete="name" maxlength="120" required>
            <div class="err" data-err="f.nama"></div></div>
            <div><label class="l" for="f-wa">Nomor WhatsApp</label>
            <input class="f" id="f-wa" name="whatsapp" type="tel" inputmode="tel" autocomplete="tel" placeholder="0812xxxxxxxx" maxlength="20" required>
            <div class="muted" style="font-size:12px">Konfirmasi pesanan dan resi dikirim ke nomor ini.</div>
            <div class="err" data-err="f.whatsapp"></div></div>
            </div>
            @if ($regions)
                @foreach (['provinsi', 'kota', 'kecamatan', 'kelurahan'] as $level)
                    <label class="l" for="a-{{ $level }}">{{ $label($level) }}</label>
                    <select class="f" id="a-{{ $level }}" data-region="{{ $level }}" @disabled($level !== 'provinsi')><option value="">Pilih {{ mb_strtolower($label($level)) }}</option></select>
                    <div class="err" data-err="f.alamat.{{ $level }}"></div>
                @endforeach
                <div data-postal hidden><label class="l" for="a-kode_pos">Kode pos</label><input class="f" id="a-kode_pos" data-part="kode_pos" inputmode="numeric" maxlength="5"></div>
            @else
                @foreach (['provinsi', 'kota', 'kecamatan', 'kelurahan', 'kode_pos'] as $level)
                    <label class="l" for="a-{{ $level }}">{{ $label($level) }}</label>
                    <input class="f" id="a-{{ $level }}" data-part="{{ $level }}" maxlength="100" @if ($level === 'kode_pos') inputmode="numeric" @endif>
                    <div class="err" data-err="f.alamat.{{ $level }}"></div>
                @endforeach
            @endif
            @foreach (['street', 'rt_rw', 'dusun', 'landmark'] as $part)
                @if (in_array($part, $parts, true))
                    <label class="l" for="a-{{ $part }}">{{ $label($part) }}{{ in_array($part, ['dusun', 'landmark'], true) ? ' (bila ada)' : '' }}</label>
                    <input class="f" id="a-{{ $part }}" data-part="{{ $part }}" maxlength="200" placeholder="{{ $hint($part) }}" @if ($part === 'street') autocomplete="address-line1" @endif>
                    <div class="err" data-err="f.alamat.{{ $part }}"></div>
                @endif
            @endforeach
            <div class="muted" style="font-size:12px;margin-top:4px">Alamat tanpa RT/RW perlu nomor rumah atau patokan.</div>
            <div class="err" data-err="f.alamat"></div>

            <label class="l" for="f-catatan">Catatan untuk penjual (opsional)</label>
            <textarea class="f" id="f-catatan" name="catatan" rows="2" maxlength="500"></textarea>
            {{-- Robot trap (App\LeadForms\SpamGuard): hidden from people and from autofill. --}}
            <div style="display:none" aria-hidden="true"><input name="{{ $spam['trap'] }}" tabindex="-1" autocomplete="off"></div>
        </div>
            <div class="box">
                <div class="stp"><b>2</b><h2>Kurir</h2></div>
                <div data-couriers class="muted" style="font-size:14px">Lengkapi alamat untuk melihat pilihan kurir dan ongkir.</div>
                <div class="err" data-err="kurir"></div>
            </div>
            <div class="box">
                <div class="stp"><b>3</b><h2>Pembayaran</h2></div>
                @foreach ($payments as $p)
                    <label class="opt"><input type="radio" name="bayar" value="{{ $p }}" @checked($loop->first)><span><strong>{{ $p === 'cod' ? 'COD (bayar di tempat)' : 'Transfer bank' }}</strong><br>
                        <span class="muted" style="font-size:13px">{{ $p === 'cod' ? ($codConfirm ? 'Bayar saat paket diterima. Kami minta konfirmasi lewat WhatsApp sebelum dikirim.' : 'Bayar saat paket diterima.') : 'Nomor rekening dan nominal (dengan kode unik bila ada) tampil setelah pesanan dibuat dan dikirim ke WhatsApp.' }}</span></span></label>
                @endforeach
                <div class="err" data-err="bayar"></div>
            </div>
        </div>
        <div class="side" style="display:grid;gap:12px">
            <div class="box">
                <h2 style="margin-bottom:8px">Ringkasan pesanan</h2>
                <div data-lines class="muted"><div class="sk" style="height:14px;margin:6px 0"></div><div class="sk" style="height:14px;width:60%"></div></div>
                <table class="sum" style="width:100%;border-top:1px solid var(--line);margin-top:10px;padding-top:6px">
                    <tr><td class="muted">Subtotal</td><td data-sub>-</td></tr>
                    <tr><td class="muted">Ongkir</td><td data-ship>-</td></tr>
                    <tr class="tot"><td><strong>Total</strong></td><td><strong data-total>-</strong></td></tr>
                </table>
                <p class="muted" style="font-size:12px;margin-bottom:0">Harga, ongkir, dan total dihitung oleh sistem dari katalog toko.</p>
                <div class="err" data-err="cart"></div>
                <div class="buybar paybar">
                    <div class="tot"><small>Total bayar</small><strong data-total>-</strong></div>
                    <button class="btn alt" type="submit" data-submit disabled>Buat pesanan</button>
                </div>
                <p class="muted" data-hint style="font-size:12px;margin:8px 0 0;text-align:center">Lengkapi alamat dan pilih kurir untuk membuat pesanan.</p>
            </div>
        </div>
    </form>
@endsection
@push('scripts')
<script>
(function () {
    var form = document.querySelector('[data-checkout]'), KEY = @json($key), STAMP = @json($spam['stamp']), TRAP = @json($spam['trap']), REGIONS = @json($regions);
    var picked = null, timer = null, codes = {};
    function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
    function address() {
        var a = {};
        form.querySelectorAll('[data-part]').forEach(function (el) { if (el.value.trim() !== '') a[el.dataset.part] = el.value.trim(); });
        if (REGIONS) { form.querySelectorAll('[data-region]').forEach(function (el) { if (el.value) a[el.dataset.region] = el.value; }); }
        return a;
    }
    function lines(cart) {
        document.querySelector('[data-lines]').innerHTML = cart.lines.map(function (l) { return '<div class="row" style="justify-content:space-between;align-items:flex-start;font-size:14px;color:var(--ink);padding:4px 0"><span style="min-width:0;overflow-wrap:anywhere">' + esc(l.name) + (l.variant ? ' (' + esc(l.variant) + ')' : '') + ' × ' + l.quantity + (l.error ? '<br><span class="err">' + esc(l.error) + '</span>' : '') + '</span><span style="white-space:nowrap">' + esc(l.line_total_text) + '</span></div>'; }).join('') || '<p class="muted">Keranjang kosong. <a href="/produk">Belanja</a></p>';
        document.querySelector('[data-sub]').textContent = cart.subtotal_text;
    }
    function totals() {
        var o = picked; document.querySelector('[data-ship]').innerHTML = o ? (o.normal_text ? '<span class="was">' + esc(o.normal_text) + '</span> ' : '') + esc(o.ongkir_text) : '-';
        document.querySelectorAll('[data-total]').forEach(function (el) { el.textContent = o ? o.total_text : '-'; });
        document.querySelector('[data-submit]').disabled = !o;
        document.querySelector('[data-hint]').hidden = !!o;
        steps();
    }
    // The steps at the top: address done once couriers are priced, courier done once one is picked, then payment.
    function steps() {
        var done = [!!form.querySelector('[data-couriers] input'), !!picked, !!picked && !!form.querySelector('[name=bayar]:checked')];
        var now = done.indexOf(false);
        document.querySelectorAll('[data-step]').forEach(function (li, i) { li.className = done[i] && (now === -1 || i < now) ? 'done' : (i === now ? 'now' : ''); });
    }
    function quote() {
        clearTimeout(timer);
        timer = setTimeout(function () {
            Toko.post('/checkout/ongkir', { cart: Toko.cart(), alamat: address() }).then(function (r) {
                if (r.cart) lines(r.cart);
                var box = document.querySelector('[data-couriers]');
                if (!r.ok) { picked = null; box.textContent = r.pesan || 'Isi alamat untuk melihat ongkir.'; totals(); return; }
                var keep = picked && r.options.find(function (o) { return o.kurir === picked.kurir; });
                picked = keep || r.options.find(function (o) { return o.utama; }) || r.options[0];
                box.innerHTML = r.options.map(function (o, i) { return '<label class="opt"><input type="radio" name="kurir" value="' + i + '"' + (o.kurir === picked.kurir ? ' checked' : '') + '><span style="flex:1"><strong>' + esc(o.kurir) + '</strong>' + (o.promo ? '<br><span class="muted" style="font-size:12px">' + esc(o.promo) + '</span>' : '') + '</span><span style="white-space:nowrap">' + (o.normal_text ? '<span class="was">' + esc(o.normal_text) + '</span> ' : '') + esc(o.ongkir_text) + '</span></label>'; }).join('');
                box.querySelectorAll('input').forEach(function (r2) { r2.addEventListener('change', function () { picked = r.options[+r2.value]; totals(); }); });
                totals();
            });
        }, 350);
    }
    function region(level, parent) {
        var el = form.querySelector('[data-region="' + level + '"]'); if (!el) return;
        var chain = ['provinsi', 'kota', 'kecamatan', 'kelurahan'], below = chain.slice(chain.indexOf(level));
        below.forEach(function (l) { var s = form.querySelector('[data-region="' + l + '"]'); s.innerHTML = '<option value="">Pilih</option>'; s.disabled = true; });
        if (level !== 'provinsi' && !parent) return;
        fetch('/wilayah' + (parent ? '/' + parent : ''), { headers: { Accept: 'application/json' } }).then(function (r) { return r.json(); }).then(function (j) {
            el.innerHTML = '<option value="">Pilih</option>' + j.items.map(function (i) { codes[i[0]] = i[2] || ''; return '<option value="' + esc(i[0]) + '">' + esc(i[1]) + '</option>'; }).join('');
            el.disabled = false;
        });
    }
    if (REGIONS) {
        var chain = ['provinsi', 'kota', 'kecamatan', 'kelurahan'];
        chain.forEach(function (l, i) {
            form.querySelector('[data-region="' + l + '"]').addEventListener('change', function (e) {
                if (chain[i + 1]) region(chain[i + 1], e.target.value);
                if (l === 'kelurahan') { var pc = codes[e.target.value] || ''; document.querySelector('[data-postal]').hidden = pc !== '' || !e.target.value; }
                quote();
            });
        });
        region('provinsi', null);
    }
    form.querySelectorAll('[data-part]').forEach(function (el) { el.addEventListener('input', quote); });
    form.querySelectorAll('.f').forEach(function (el) { el.addEventListener('input', function () { el.classList.remove('bad'); }); });
    form.querySelectorAll('[name=bayar]').forEach(function (el) { el.addEventListener('change', steps); });
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var btn = document.querySelector('[data-submit]'); btn.disabled = true; btn.textContent = 'Memproses…';
        form.querySelectorAll('[data-err]').forEach(function (el) { el.textContent = ''; });
        form.querySelectorAll('.f.bad').forEach(function (el) { el.classList.remove('bad'); });
        document.querySelector('[data-errors]').textContent = '';
        var body = Object.assign({}, Toko.attr(), { k: KEY, lf_ts: STAMP, cart: Toko.cart(), bayar: (form.querySelector('[name=bayar]:checked') || {}).value, kurir: picked ? picked.kurir : null,
            f: { nama: form.nama.value, whatsapp: form.whatsapp.value, alamat: address(), catatan: form.catatan.value } });
        body[TRAP] = form.querySelector('[name="' + TRAP + '"]').value;
        Toko.post('/checkout', body).then(function (r) {
            if (r.ok) { Toko.clear(); location.href = r.url; return; }
            var all = [];
            var first = null, shown = [];
            Object.keys(r.errors || {}).forEach(function (k) {
                var msg = [].concat(r.errors[k]).join(' '), el = form.querySelector('[data-err="' + k + '"]') || form.querySelector('[data-err="' + k.split('.').slice(0, 2).join('.') + '"]');
                if (el) { el.textContent = msg; shown.push(msg); var input = el.previousElementSibling; if (input && !input.classList.contains('f')) { input = input.previousElementSibling; } if (input && input.classList.contains('f')) { input.classList.add('bad'); } first = first || el; } else { all.push(msg); }
            });
            if (r._status === 429) all.push('Terlalu banyak percobaan. Tunggu sebentar lalu coba lagi.');
            if (shown.length && !all.length) { all.push('Periksa lagi isian yang ditandai merah.'); }
            document.querySelector('[data-errors]').textContent = all.join(' ');
            var target = first || document.querySelector('[data-errors]');
            target.scrollIntoView({ behavior: 'smooth', block: 'center' });
            btn.disabled = false; btn.textContent = 'Buat pesanan';
        }).catch(function () { btn.disabled = false; btn.textContent = 'Buat pesanan'; document.querySelector('[data-errors]').textContent = 'Koneksi terputus. Coba lagi.'; });
    });
    Toko.post('/keranjang/hitung', { cart: Toko.cart() }).then(function (r) { lines(r); if (!r.lines.length) { document.querySelector('[data-submit]').disabled = true; } Toko.px('InitiateCheckout', { value: r.subtotal, currency: 'IDR', num_items: r.count }); });
})();
</script>
@endpush
