@extends('store.layout', ['noindex' => true])
@section('content')
    <h1>Keranjang</h1>
    <div data-cart class="box"><p class="muted">Memuat…</p></div>
    <div class="sticky-cta" data-cta hidden>
        <div style="flex:1"><div class="muted" style="font-size:13px">Subtotal</div><strong data-sub></strong></div>
        <a class="btn alt" href="/checkout" data-go>Checkout</a>
    </div>
@endsection
@push('scripts')
<script>
(function () {
    var box = document.querySelector('[data-cart]'), cta = document.querySelector('[data-cta]');
    function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
    function load() {
        var lines = Toko.cart();
        if (!lines.length) { box.innerHTML = '<p class="muted">Keranjang masih kosong.</p><a class="btn" href="/produk">Belanja sekarang</a>'; cta.hidden = true; return; }
        Toko.post('/keranjang/hitung', { cart: lines }).then(function (r) {
            // Lines the server no longer sells are dropped from the browser's cart too.
            Toko.save(r.lines.map(function (l) { return { p: l.product_id, v: l.variant_id, q: l.quantity }; }));
            box.innerHTML = r.lines.map(function (l, i) {
                return '<div class="row" style="padding:10px 0;border-bottom:1px solid var(--line);align-items:flex-start">'
                    + (l.image ? '<img src="' + esc(l.image) + '" alt="" width="64" height="64" style="width:64px;height:64px;object-fit:cover;border-radius:8px" loading="lazy">' : '<div style="width:64px;height:64px;background:#f1f5f9;border-radius:8px"></div>')
                    + '<div style="flex:1;min-width:0"><a href="/produk/' + esc(l.slug) + '" style="text-decoration:none;font-weight:600">' + esc(l.name) + '</a>'
                    + (l.variant ? '<div class="muted" style="font-size:13px">' + esc(l.variant) + '</div>' : '')
                    + '<div class="price">' + esc(l.price_text) + '</div>'
                    + (l.error ? '<div class="err">' + esc(l.error) + '</div>' : '')
                    + '<div class="row" style="margin-top:6px"><div class="qty"><button type="button" data-i="' + i + '" data-d="-1">−</button><input value="' + l.quantity + '" readonly aria-label="Jumlah"><button type="button" data-i="' + i + '" data-d="1">+</button></div>'
                    + '<button type="button" class="btn line" style="min-height:36px;padding:6px 10px" data-rm="' + i + '">Hapus</button></div></div></div>';
            }).join('') + r.errors.filter(function (e) { return !r.lines.some(function (l) { return l.error === e; }); }).map(function (e) { return '<p class="err">' + esc(e) + '</p>'; }).join('');
            document.querySelector('[data-sub]').textContent = r.subtotal_text;
            cta.hidden = !r.lines.length;
            document.querySelector('[data-go]').toggleAttribute('hidden', r.errors.length > 0);
        });
    }
    box.addEventListener('click', function (e) {
        var b = e.target.closest('button'); if (!b) return;
        var lines = Toko.cart();
        if (b.dataset.rm !== undefined) { lines.splice(+b.dataset.rm, 1); }
        if (b.dataset.d !== undefined) { var l = lines[+b.dataset.i]; l.q = Math.max(1, Math.min(99, l.q + (+b.dataset.d))); }
        Toko.save(lines); load();
    });
    load();
})();
</script>
@endpush
