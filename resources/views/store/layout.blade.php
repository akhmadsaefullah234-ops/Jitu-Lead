{{-- Toko online (Prompt AA): one layout for every store page. Mobile first, no framework, nothing personal. --}}
@php
    $primary = $brand->color('primary');
    $accent = $brand->color('accent');
    $logo = $brand->logoUrl();
@endphp
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
    <title>{{ $title ?? $brand->brand() }}{{ ($title ?? '') !== $brand->brand() ? ' · '.$brand->brand() : '' }}</title>
    @if (! empty($description))<meta name="description" content="{{ \Illuminate\Support\Str::limit(strip_tags($description), 160) }}">@endif
    @if (! empty($noindex))<meta name="robots" content="noindex,nofollow">@endif
    <meta name="theme-color" content="{{ $primary }}">
    @if ($logo)<link rel="icon" href="{{ $logo }}">@endif
    @stack('head')
    <style>
        :root { --p: {{ $primary }}; --a: {{ $accent }}; --bg: #f8fafc; --card: #fff; --line: #e5e7eb; --muted: #6b7280; --ink: #111827; --ok: #15803d; --warn: #b45309; --bad: #b91c1c; }
        *, *::before, *::after { box-sizing: border-box; }
        html { -webkit-text-size-adjust: 100%; }
        body { margin: 0; font: 15px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; background: var(--bg); color: var(--ink); }
        a { color: inherit; }
        img { max-width: 100%; display: block; }
        .wrap { max-width: 1120px; margin: 0 auto; padding: 0 16px; }
        .bar { background: var(--a); color: #fff; text-align: center; font-size: 13px; padding: 6px 16px; }
        header.top { background: var(--p); color: #fff; position: sticky; top: 0; z-index: 20; }
        header.top .wrap { display: flex; align-items: center; gap: 12px; min-height: 56px; }
        .logo { display: flex; align-items: center; gap: 10px; text-decoration: none; font-weight: 700; font-size: 17px; min-width: 0; }
        .logo img { height: 34px; width: auto; border-radius: 6px; background: #fff; }
        .logo span { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .grow { flex: 1; }
        .search { display: none; }
        .search input { width: 100%; border: 0; border-radius: 8px; padding: 9px 12px; font: inherit; }
        .cart-link { position: relative; display: inline-flex; align-items: center; gap: 6px; text-decoration: none; padding: 8px 10px; border-radius: 8px; background: rgba(255,255,255,.12); }
        .cart-link b { position: absolute; top: -4px; right: -4px; background: var(--a); color: #fff; border-radius: 999px; font-size: 11px; min-width: 18px; height: 18px; line-height: 18px; text-align: center; padding: 0 4px; }
        .cart-link b:empty { display: none; }
        nav.cats { background: #fff; border-bottom: 1px solid var(--line); overflow-x: auto; white-space: nowrap; -webkit-overflow-scrolling: touch; }
        nav.cats a { display: inline-block; padding: 10px 12px; text-decoration: none; color: var(--muted); font-size: 14px; }
        nav.cats a.on { color: var(--ink); font-weight: 600; box-shadow: inset 0 -2px 0 var(--a); }
        main { padding: 16px 0 32px; min-height: 60vh; }
        h1 { font-size: 22px; line-height: 1.25; margin: 4px 0 12px; }
        h2 { font-size: 18px; margin: 24px 0 12px; }
        .grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
        .card { background: var(--card); border: 1px solid var(--line); border-radius: 12px; overflow: hidden; text-decoration: none; display: flex; flex-direction: column; }
        .card .ph { aspect-ratio: 1 / 1; background: #f1f5f9; position: relative; overflow: hidden; }
        .card .ph img { display: block; width: 100%; height: 100%; object-fit: contain; }
        .card .bd { padding: 10px; display: flex; flex-direction: column; gap: 4px; flex: 1; }
        .card .nm { font-size: 14px; line-height: 1.35; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
        .price { font-weight: 700; color: var(--a); }
        .was { color: var(--muted); text-decoration: line-through; font-size: 13px; font-weight: 400; margin-left: 4px; }
        .tag { position: absolute; left: 8px; top: 8px; background: var(--a); color: #fff; font-size: 12px; font-weight: 700; border-radius: 6px; padding: 2px 6px; }
        .tag.out { background: #374151; }
        .st { font-size: 12px; }
        .st.low { color: var(--warn); } .st.out { color: var(--bad); } .st.ok { color: var(--ok); }
        .btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; border: 0; border-radius: 10px; padding: 12px 18px; font: inherit; font-weight: 600; cursor: pointer; text-decoration: none; background: var(--p); color: #fff; min-height: 46px; }
        .btn.alt { background: var(--a); }
        .btn.line { background: #fff; color: var(--ink); border: 1px solid var(--line); }
        .btn.wa { background: #16a34a; }
        .btn[disabled] { opacity: .5; cursor: not-allowed; }
        .btn.block { width: 100%; }
        .box { background: #fff; border: 1px solid var(--line); border-radius: 12px; padding: 16px; }
        .muted { color: var(--muted); }
        .hero { border-radius: 16px; overflow: hidden; background: var(--p); color: #fff; position: relative; margin-bottom: 8px; }
        .hero img { width: 100%; aspect-ratio: 16 / 7; object-fit: cover; opacity: .55; }
        .hero .tx { padding: 24px 20px; }
        .hero img + .tx { position: absolute; inset: auto 0 0 0; }
        .hero h1 { font-size: 24px; margin: 0 0 6px; }
        .chips { display: flex; gap: 8px; overflow-x: auto; padding-bottom: 4px; }
        .chips a { flex: none; border: 1px solid var(--line); background: #fff; border-radius: 999px; padding: 6px 12px; text-decoration: none; font-size: 14px; }
        footer { background: #fff; border-top: 1px solid var(--line); padding: 24px 0 40px; font-size: 14px; color: var(--muted); }
        footer .links { display: flex; flex-wrap: wrap; gap: 8px 16px; margin: 8px 0 12px; }
        footer a { text-decoration: none; }
        input.f, select.f, textarea.f { width: 100%; border: 1px solid #d1d5db; border-radius: 8px; padding: 10px 12px; font: inherit; background: #fff; min-height: 44px; }
        label.l { display: block; font-weight: 600; font-size: 14px; margin: 12px 0 4px; }
        .err { color: var(--bad); font-size: 13px; margin-top: 4px; }
        .row { display: flex; gap: 12px; align-items: center; }
        .qty { display: inline-flex; border: 1px solid var(--line); border-radius: 8px; overflow: hidden; }
        .qty button { border: 0; background: #f3f4f6; width: 36px; height: 36px; font-size: 18px; cursor: pointer; }
        .qty input { width: 44px; text-align: center; border: 0; font: inherit; }
        .sticky-cta { position: sticky; bottom: 0; background: #fff; border-top: 1px solid var(--line); padding: 10px 16px calc(10px + env(safe-area-inset-bottom)); margin: 16px -16px 0; display: flex; gap: 8px; z-index: 10; }
        .pager { display: flex; gap: 8px; justify-content: center; margin-top: 20px; }
        .rich p { margin: 0 0 12px; } .rich ul, .rich ol { padding-left: 20px; }
        @media (min-width: 640px) { .grid { grid-template-columns: repeat(3, minmax(0, 1fr)); } .search { display: block; flex: 1; max-width: 420px; } .grow { display: none; } }
        @media (min-width: 960px) { .grid { grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 16px; } h1 { font-size: 26px; } .sticky-cta { position: static; border: 0; padding: 0; margin: 16px 0 0; } }
    </style>
    @include('public.partials.tracking', ['tracking' => $tracking ?? null])
</head>
<body>
    @if (filled($brand->get('announcement')))<div class="bar">{{ $brand->get('announcement') }}</div>@endif
    <header class="top">
        <div class="wrap">
            <a class="logo" href="/">@if ($logo)<img src="{{ $logo }}" alt="" width="34" height="34">@endif<span>{{ $brand->brand() }}</span></a>
            <span class="grow"></span>
            <form class="search" action="/produk" method="get" role="search"><input type="search" name="q" placeholder="Cari produk" value="{{ $q ?? '' }}" maxlength="60" aria-label="Cari produk"></form>
            <a class="cart-link" href="/keranjang" aria-label="Keranjang">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 6h15l-1.5 9h-12z"/><path d="M6 6 5 3H2"/><circle cx="9" cy="20" r="1.5"/><circle cx="18" cy="20" r="1.5"/></svg>
                <b data-cart-count></b>
            </a>
        </div>
    </header>
    @yield('nav')
    <main><div class="wrap">@yield('content')</div></main>
    <footer>
        <div class="wrap">
            <strong style="color:var(--ink)">{{ $brand->brand() }}</strong>
            @if (filled($brand->get('tagline')))<div>{{ $brand->get('tagline') }}</div>@endif
            <div class="links">
                <a href="/produk">Semua produk</a>
                @foreach ($pages as $slug => $label)<a href="/{{ $slug }}">{{ $label }}</a>@endforeach
            </div>
            @if ($brand->whatsapp() !== '')<a class="btn wa" href="https://wa.me/{{ $brand->whatsapp() }}" rel="noopener">Chat WhatsApp</a>@endif
            @if (filled($brand->get('footer')))<p>{{ $brand->get('footer') }}</p>@endif
        </div>
    </footer>
    <script>
        // The cart lives in this browser only (per store address); prices always come from the server.
        window.Toko = (function () {
            var KEY = 'toko_cart_v1', ATTR = 'toko_attr_v1';
            function read(k, d) { try { return JSON.parse(localStorage.getItem(k)) || d; } catch (e) { return d; } }
            function write(k, v) { try { localStorage.setItem(k, JSON.stringify(v)); } catch (e) {} }
            function cart() { return read(KEY, []).filter(function (l) { return l && l.p; }); }
            function save(lines) { write(KEY, lines); count(); }
            function count() { var n = cart().reduce(function (s, l) { return s + (l.q || 0); }, 0); document.querySelectorAll('[data-cart-count]').forEach(function (el) { el.textContent = n > 0 ? n : ''; }); }
            function add(p, v, q) {
                var lines = cart(), found = lines.find(function (l) { return l.p === p && (l.v || null) === (v || null); });
                if (found) { found.q = Math.min(99, found.q + q); } else { lines.push({ p: p, v: v || null, q: q }); }
                save(lines);
            }
            // Ad tags of the visit (utm_*, ref, fbclid), kept 30 days and sent with the order.
            (function remember() {
                var s = new URLSearchParams(location.search), a = read(ATTR, {}), got = false;
                ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'ref'].forEach(function (k) { var v = s.get(k); if (v) { a[k] = v.slice(0, 200); got = true; } });
                if (s.get('fbclid')) { a.fbc = 'fb.1.' + Date.now() + '.' + s.get('fbclid').slice(0, 300); got = true; }
                if (got) { a.at = Date.now(); write(ATTR, a); }
                if (a.at && Date.now() - a.at > 30 * 864e5) { write(ATTR, {}); }
            })();
            function attr() { var a = read(ATTR, {}); delete a.at; var m = document.cookie.match(/(?:^|; )_fbp=([^;]+)/); if (m) { a.fbp = decodeURIComponent(m[1]); } return a; }
            function rupiah(n) { return 'Rp' + Number(n || 0).toLocaleString('id-ID'); }
            function post(url, body) { return fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' }, body: JSON.stringify(body) }).then(function (r) { return r.json().then(function (j) { j._status = r.status; return j; }); }); }
            function px(name, data) { try { if (window.fbq) { fbq('track', name, data || {}); } if (window.ttq) { ttq.track(name, data || {}); } } catch (e) {} }
            document.addEventListener('DOMContentLoaded', count);
            return { cart: cart, save: save, add: add, count: count, attr: attr, rupiah: rupiah, post: post, px: px, clear: function () { save([]); } };
        })();
    </script>
    @stack('scripts')
</body>
</html>
