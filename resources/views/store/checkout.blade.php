@extends('store.layout', ['noindex' => true])
@section('content')
    @php
        $parts = \App\LeadForms\FormFields::addressParts($address);
        $label = fn ($p) => \App\LeadForms\FormFields::partLabel($address, $p);
        $hint = fn ($p) => \App\LeadForms\FormFields::partPlaceholder($address, $p);
    @endphp
    <h1>Checkout</h1>
    <form data-checkout novalidate style="display:grid;gap:16px">
        <style>@media (min-width:900px){form[data-checkout]{grid-template-columns:1.3fr 1fr;align-items:start}}.opt{display:flex;gap:10px;align-items:flex-start;border:1px solid var(--line);border-radius:10px;padding:10px 12px;margin-top:8px;cursor:pointer;background:#fff}.opt:has(input:checked){border-color:var(--p);box-shadow:0 0 0 1px var(--p)}.sum td{padding:4px 0}.sum td+td{text-align:right}</style>
        <div class="box">
            <div data-errors class="err" role="alert"></div>
            <label class="l" for="f-nama">Nama penerima</label>
            <input class="f" id="f-nama" name="nama" autocomplete="name" maxlength="120" required>
            <div class="err" data-err="f.nama"></div>
            <label class="l" for="f-wa">Nomor WhatsApp</label>
            <input class="f" id="f-wa" name="whatsapp" type="tel" inputmode="tel" autocomplete="tel" placeholder="0812xxxxxxxx" maxlength="20" required>
            <div class="muted" style="font-size:12px">Konfirmasi pesanan dan resi dikirim ke nomor ini.</div>
            <div class="err" data-err="f.whatsapp"></div>

            <h2 style="margin-top:20px">Alamat pengiriman</h2>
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
        <div style="display:grid;gap:16px">
            <div class="box">
                <h2 style="margin-top:0">Kurir</h2>
                <div data-couriers class="muted">Isi alamat untuk melihat ongkir.</div>
                <div class="err" data-err="kurir"></div>
                <h2>Pembayaran</h2>
                @foreach ($payments as $p)
                    <label class="opt"><input type="radio" name="bayar" value="{{ $p }}" @checked($loop->first)><span><strong>{{ $p === 'cod' ? 'COD (bayar di tempat)' : 'Transfer bank' }}</strong><br>
                        <span class="muted" style="font-size:13px">{{ $p === 'cod' ? ($codConfirm ? 'Bayar saat paket diterima. Kami minta konfirmasi lewat WhatsApp sebelum dikirim.' : 'Bayar saat paket diterima.') : 'Nomor rekening dan nominal (dengan kode unik bila ada) tampil setelah pesanan dibuat dan dikirim ke WhatsApp.' }}</span></span></label>
                @endforeach
                <div class="err" data-err="bayar"></div>
            </div>
            <div class="box">
                <h2 style="margin-top:0">Ringkasan</h2>
                <div data-lines class="muted">Memuat…</div>
                <table class="sum" style="width:100%;border-top:1px solid var(--line);margin-top:8px;padding-top:8px">
                    <tr><td>Subtotal</td><td data-sub>-</td></tr>
                    <tr><td>Ongkir</td><td data-ship>-</td></tr>
                    <tr><td><strong>Total</strong></td><td><strong data-total>-</strong></td></tr>
                </table>
                <p class="muted" style="font-size:12px">Harga, ongkir, dan total dihitung oleh sistem dari katalog toko.</p>
                <div class="err" data-err="cart"></div>
                <button class="btn alt block" type="submit" data-submit disabled>Buat pesanan</button>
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
        document.querySelector('[data-lines]').innerHTML = cart.lines.map(function (l) { return '<div class="row" style="justify-content:space-between;font-size:14px"><span>' + esc(l.name) + (l.variant ? ' (' + esc(l.variant) + ')' : '') + ' × ' + l.quantity + (l.error ? '<br><span class="err">' + esc(l.error) + '</span>' : '') + '</span><span>' + esc(l.line_total_text) + '</span></div>'; }).join('') || '<p class="muted">Keranjang kosong. <a href="/produk">Belanja</a></p>';
        document.querySelector('[data-sub]').textContent = cart.subtotal_text;
    }
    function totals() {
        var o = picked; document.querySelector('[data-ship]').innerHTML = o ? (o.normal_text ? '<span class="was">' + esc(o.normal_text) + '</span> ' : '') + esc(o.ongkir_text) : '-';
        document.querySelector('[data-total]').textContent = o ? o.total_text : '-';
        document.querySelector('[data-submit]').disabled = !o;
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
                box.innerHTML = r.options.map(function (o, i) { return '<label class="opt"><input type="radio" name="kurir" value="' + i + '"' + (o.kurir === picked.kurir ? ' checked' : '') + '><span style="flex:1"><strong>' + esc(o.kurir) + '</strong>' + (o.promo ? '<br><span class="muted" style="font-size:12px">' + esc(o.promo) + '</span>' : '') + '</span><span>' + (o.normal_text ? '<span class="was">' + esc(o.normal_text) + '</span> ' : '') + esc(o.ongkir_text) + '</span></label>'; }).join('');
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
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var btn = document.querySelector('[data-submit]'); btn.disabled = true; btn.textContent = 'Memproses…';
        form.querySelectorAll('[data-err]').forEach(function (el) { el.textContent = ''; });
        document.querySelector('[data-errors]').textContent = '';
        var body = Object.assign({}, Toko.attr(), { k: KEY, lf_ts: STAMP, cart: Toko.cart(), bayar: (form.querySelector('[name=bayar]:checked') || {}).value, kurir: picked ? picked.kurir : null,
            f: { nama: form.nama.value, whatsapp: form.whatsapp.value, alamat: address(), catatan: form.catatan.value } });
        body[TRAP] = form.querySelector('[name="' + TRAP + '"]').value;
        Toko.post('/checkout', body).then(function (r) {
            if (r.ok) { Toko.clear(); location.href = r.url; return; }
            var all = [];
            Object.keys(r.errors || {}).forEach(function (k) { var msg = [].concat(r.errors[k]).join(' '), el = form.querySelector('[data-err="' + k + '"]') || form.querySelector('[data-err="' + k.split('.').slice(0, 2).join('.') + '"]'); if (el) { el.textContent = msg; } all.push(msg); });
            if (r._status === 429) all.push('Terlalu banyak percobaan. Tunggu sebentar lalu coba lagi.');
            document.querySelector('[data-errors]').textContent = all.join(' ');
            window.scrollTo({ top: 0, behavior: 'smooth' });
            btn.disabled = false; btn.textContent = 'Buat pesanan';
        }).catch(function () { btn.disabled = false; btn.textContent = 'Buat pesanan'; document.querySelector('[data-errors]').textContent = 'Koneksi terputus. Coba lagi.'; });
    });
    Toko.post('/keranjang/hitung', { cart: Toko.cart() }).then(function (r) { lines(r); if (!r.lines.length) { document.querySelector('[data-submit]').disabled = true; } Toko.px('InitiateCheckout', { value: r.subtotal, currency: 'IDR', num_items: r.count }); });
})();
</script>
@endpush
