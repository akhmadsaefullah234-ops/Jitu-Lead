@extends('store.layout', ['noindex' => true, 'tab' => 'cart', 'bodyClass' => 'has-bar'])
@section('content')
    <style>
        .cl { display: flex; gap: 12px; padding: 12px 0; border-bottom: 1px solid var(--line); align-items: flex-start; }
        .cl:last-child { border-bottom: 0; }
        .cl .pic { width: 76px; height: 76px; flex: none; border-radius: 8px; background: #f1f5f9; overflow: hidden; }
        .cl .pic img { width: 100%; height: 100%; object-fit: contain; }
        .cl .nm { font-weight: 600; text-decoration: none; font-size: 14px; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; overflow-wrap: anywhere; }
        .cl .rm { border: 0; background: none; color: var(--muted); font: inherit; font-size: 13px; cursor: pointer; padding: 6px; text-decoration: underline; }
        .sk { background: linear-gradient(100deg, #eef1f5 30%, #f8fafc 50%, #eef1f5 70%); background-size: 200% 100%; animation: shim 1.2s linear infinite; border-radius: 6px; }
        .cart-sum { display: none; }
        @media (min-width: 960px) {
            .cart-grid { display: grid; grid-template-columns: minmax(0, 1fr) 340px; gap: 20px; align-items: start; }
            .cart-sum { display: block; position: sticky; top: 90px; }
            .cart-grid .buybar { display: none; }
        }
    </style>
    <h1>Keranjang</h1>
    <div class="cart-grid">
        <div class="box" data-cart style="padding-top:4px;padding-bottom:4px">
            @for ($i = 0; $i < 2; $i++)
                <div class="cl" aria-hidden="true"><div class="pic sk"></div><div style="flex:1"><div class="sk" style="height:14px;width:80%;margin:4px 0 8px"></div><div class="sk" style="height:14px;width:40%"></div></div></div>
            @endfor
        </div>
        <div class="box cart-sum" data-side hidden>
            <h2 style="margin-bottom:10px">Ringkasan belanja</h2>
            <div class="row" style="justify-content:space-between"><span class="muted">Subtotal (<span data-n></span> barang)</span><strong data-sub></strong></div>
            <p class="muted" style="font-size:12.5px">Ongkir dihitung di langkah berikutnya.</p>
            <a class="btn alt block" href="/checkout" data-go>Lanjut ke checkout</a>
        </div>
        <div class="buybar" data-cta hidden>
            <div style="flex:1;min-width:0"><div class="muted" style="font-size:12px">Subtotal (<span data-n></span> barang)</div><strong data-sub style="font-size:17px"></strong></div>
            <a class="btn alt" href="/checkout" data-go style="min-width:150px">Checkout</a>
        </div>
    </div>
@endsection
@push('scripts')
<script>
(function () {
    var box = document.querySelector('[data-cart]'), cta = document.querySelector('[data-cta]');
    function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
    var side = document.querySelector('[data-side]');
    function all(sel, fn) { document.querySelectorAll(sel).forEach(fn); }
    function load() {
        var lines = Toko.cart();
        if (!lines.length) {
            box.innerHTML = '<div class="empty"><svg class="i" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 4h2l2.2 10.2a1.5 1.5 0 0 0 1.5 1.2h8.6a1.5 1.5 0 0 0 1.5-1.1L20.5 8H6"/><circle cx="9.5" cy="19.5" r="1.3"/><circle cx="17" cy="19.5" r="1.3"/></svg>'
                + '<h2>Keranjang masih kosong</h2><p class="muted">Yuk, pilih produk yang kamu suka lalu tekan "+ Keranjang".</p><a class="btn" href="/produk">Mulai belanja</a></div>';
            cta.hidden = true; side.hidden = true; document.body.classList.remove('has-bar'); return;
        }
        Toko.post('/keranjang/hitung', { cart: lines }).then(function (r) {
            // Lines the server no longer sells are dropped from the browser's cart too.
            Toko.save(r.lines.map(function (l) { return { p: l.product_id, v: l.variant_id, q: l.quantity }; }));
            if (!r.lines.length) { load(); return; }
            box.innerHTML = r.lines.map(function (l, i) {
                return '<div class="cl">'
                    + '<a class="pic" href="/produk/' + esc(l.slug) + '">' + (l.image ? '<img src="' + esc(l.image) + '" alt="" width="76" height="76" loading="lazy">' : '') + '</a>'
                    + '<div style="flex:1;min-width:0"><a class="nm" href="/produk/' + esc(l.slug) + '">' + esc(l.name) + '</a>'
                    + (l.variant ? '<div class="muted" style="font-size:13px">Varian: ' + esc(l.variant) + '</div>' : '')
                    + '<div class="price" style="margin-top:2px">' + esc(l.price_text) + '</div>'
                    + (l.error ? '<div class="err">' + esc(l.error) + '</div>' : '')
                    + '<div class="row" style="margin-top:8px;justify-content:space-between"><div class="qty"><button type="button" data-i="' + i + '" data-d="-1" aria-label="Kurangi">−</button><input value="' + l.quantity + '" readonly aria-label="Jumlah"><button type="button" data-i="' + i + '" data-d="1" aria-label="Tambah">+</button></div>'
                    + '<button type="button" class="rm" data-rm="' + i + '">Hapus</button></div></div></div>';
            }).join('') + r.errors.filter(function (e) { return !r.lines.some(function (l) { return l.error === e; }); }).map(function (e) { return '<p class="err">' + esc(e) + '</p>'; }).join('');
            all('[data-sub]', function (el) { el.textContent = r.subtotal_text; });
            all('[data-n]', function (el) { el.textContent = r.count; });
            cta.hidden = false; side.hidden = false; document.body.classList.add('has-bar');
            all('[data-go]', function (el) { el.toggleAttribute('hidden', r.errors.length > 0); });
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
