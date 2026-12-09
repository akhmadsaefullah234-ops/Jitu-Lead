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
        :root { --p: {{ $primary }}; --a: {{ $accent }}; --bg: #f3f4f6; --card: #fff; --line: #e5e7eb; --muted: #6b7280; --ink: #111827; --ok: #15803d; --warn: #b45309; --bad: #b91c1c; --navh: 60px; --r: 12px; }
        *, *::before, *::after { box-sizing: border-box; }
        [hidden] { display: none !important; }
        html { -webkit-text-size-adjust: 100%; }
        body { margin: 0; font: 15px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; background: var(--bg); color: var(--ink); -webkit-tap-highlight-color: transparent; }
        body.has-nav { padding-bottom: calc(var(--navh) + env(safe-area-inset-bottom)); }
        body.has-bar { padding-bottom: calc(72px + env(safe-area-inset-bottom)); }
        body.has-nav.has-bar { padding-bottom: calc(var(--navh) + 72px + env(safe-area-inset-bottom)); }
        a { color: inherit; }
        img { max-width: 100%; display: block; }
        svg.i { width: 22px; height: 22px; flex: none; fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }
        .wrap { max-width: 1180px; margin: 0 auto; padding: 0 12px; }
        .bar { background: var(--a); color: #fff; text-align: center; font-size: 12.5px; padding: 6px 12px; }
        header.top { background: var(--p); color: #fff; position: sticky; top: 0; z-index: 30; box-shadow: 0 1px 0 rgba(0,0,0,.08); }
        header.top .wrap { display: grid; grid-template-columns: minmax(0, 1fr) auto; grid-template-areas: "logo cart" "search search"; align-items: center; gap: 8px 10px; padding-top: 8px; padding-bottom: 10px; }
        .logo { grid-area: logo; display: flex; align-items: center; gap: 10px; text-decoration: none; font-weight: 700; font-size: 17px; min-width: 0; }
        .logo img { height: 32px; width: auto; max-width: 120px; object-fit: contain; border-radius: 6px; background: #fff; }
        .logo span { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .search { grid-area: search; position: relative; margin: 0; }
        .search svg { position: absolute; left: 11px; top: 50%; transform: translateY(-50%); color: var(--muted); width: 18px; height: 18px; }
        .search input { width: 100%; border: 0; border-radius: 10px; padding: 10px 12px 10px 36px; font: inherit; font-size: 15px; background: #fff; color: var(--ink); min-height: 42px; }
        .search input:focus { outline: 2px solid var(--a); outline-offset: 1px; }
        .acts { grid-area: cart; display: flex; gap: 8px; }
        .cart-link { position: relative; display: inline-flex; align-items: center; justify-content: center; text-decoration: none; width: 42px; height: 42px; border-radius: 10px; background: rgba(255,255,255,.14); }
        .count { position: absolute; top: -5px; right: -5px; background: var(--a); color: #fff; border: 2px solid var(--p); border-radius: 999px; font-size: 11px; font-weight: 700; min-width: 20px; height: 20px; line-height: 16px; text-align: center; padding: 0 4px; font-style: normal; }
        .count:empty { display: none; }
        nav.cats { background: #fff; border-bottom: 1px solid var(--line); overflow-x: auto; white-space: nowrap; -webkit-overflow-scrolling: touch; scrollbar-width: none; }
        nav.cats::-webkit-scrollbar { display: none; }
        nav.cats a { display: inline-block; padding: 11px 12px; text-decoration: none; color: var(--muted); font-size: 14px; }
        nav.cats a.on { color: var(--ink); font-weight: 600; box-shadow: inset 0 -2px 0 var(--a); }
        main { padding: 12px 0 28px; min-height: 60vh; }
        h1 { font-size: 20px; line-height: 1.3; margin: 4px 0 12px; }
        h2 { font-size: 17px; margin: 0; }
        .sec { margin-top: 20px; }
        .sec-h { display: flex; align-items: baseline; justify-content: space-between; gap: 12px; margin-bottom: 10px; }
        .sec-h a { font-size: 14px; color: var(--p); font-weight: 600; text-decoration: none; white-space: nowrap; }
        .grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
        .rail { display: grid; grid-auto-flow: column; grid-auto-columns: 42%; gap: 8px; overflow-x: auto; scroll-snap-type: x mandatory; padding-bottom: 4px; scrollbar-width: none; }
        .rail::-webkit-scrollbar { display: none; }
        .rail > * { scroll-snap-align: start; }
        .card { background: var(--card); border-radius: var(--r); overflow: hidden; text-decoration: none; display: flex; flex-direction: column; box-shadow: 0 1px 2px rgba(0,0,0,.06); transition: box-shadow .15s; }
        .card:hover { box-shadow: 0 4px 14px rgba(0,0,0,.1); }
        .card .ph { aspect-ratio: 1 / 1; background: #f1f5f9; position: relative; overflow: hidden; }
        .card .ph img { display: block; width: 100%; height: 100%; object-fit: contain; position: relative; }
        .ph.load::before { content: ""; position: absolute; inset: 0; background: linear-gradient(100deg, #eef1f5 30%, #f8fafc 50%, #eef1f5 70%); background-size: 200% 100%; animation: shim 1.2s linear infinite; }
        .ph .none { position: absolute; inset: 0; display: grid; place-items: center; color: #94a3b8; }
        .ph .none svg { width: 40px; height: 40px; stroke-width: 1.4; }
        @keyframes shim { from { background-position: 200% 0; } to { background-position: -200% 0; } }
        @media (prefers-reduced-motion: reduce) { .ph.load::before { animation: none; } }
        .card .soldout { position: absolute; inset: 0; background: rgba(255,255,255,.55); display: grid; place-items: center; }
        .card .soldout span { background: rgba(17,24,39,.85); color: #fff; font-weight: 700; font-size: 13px; border-radius: 999px; padding: 4px 12px; }
        .card .bd { padding: 8px 10px 10px; display: flex; flex-direction: column; gap: 3px; flex: 1; }
        .card .nm { font-size: 13.5px; line-height: 1.35; min-height: 2.7em; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; overflow-wrap: anywhere; }
        .card .price { font-size: 15.5px; }
        .card .meta { display: flex; flex-wrap: wrap; align-items: center; gap: 4px; margin-top: auto; padding-top: 2px; }
        .price { font-weight: 700; color: var(--ink); }
        .was { color: var(--muted); text-decoration: line-through; font-size: 12.5px; font-weight: 400; }
        .off { display: inline-block; background: #fee2e2; color: var(--bad); font-size: 11.5px; font-weight: 700; border-radius: 4px; padding: 0 5px; }
        .tag { position: absolute; left: 0; top: 8px; background: var(--a); color: #fff; font-size: 11.5px; font-weight: 700; border-radius: 0 6px 6px 0; padding: 2px 8px; }
        .chip { display: inline-flex; align-items: center; gap: 3px; font-size: 11px; font-weight: 600; border-radius: 4px; padding: 1px 6px; line-height: 1.5; }
        .chip.ship { background: #dcfce7; color: #166534; }
        .chip.low { background: #fef3c7; color: #92400e; }
        .st { font-size: 13px; }
        .st.low { color: var(--warn); } .st.out { color: var(--bad); } .st.ok { color: var(--ok); }
        .btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; border: 0; border-radius: 10px; padding: 11px 16px; font: inherit; font-weight: 600; cursor: pointer; text-decoration: none; background: var(--p); color: #fff; min-height: 46px; }
        .btn.alt { background: var(--a); }
        .btn.line { background: #fff; color: var(--ink); border: 1px solid #d1d5db; }
        .btn.ghost { background: #fff; color: var(--a); border: 1.5px solid var(--a); }
        .btn.wa { background: #16a34a; }
        .btn[disabled] { opacity: .45; cursor: not-allowed; }
        .btn.block { width: 100%; }
        .box { background: #fff; border-radius: var(--r); padding: 16px; box-shadow: 0 1px 2px rgba(0,0,0,.05); }
        .muted { color: var(--muted); }
        .chips { display: flex; gap: 8px; overflow-x: auto; padding-bottom: 4px; }
        .chips a { flex: none; border: 1px solid var(--line); background: #fff; border-radius: 999px; padding: 6px 12px; text-decoration: none; font-size: 14px; }
        .empty { text-align: center; padding: 36px 16px; }
        .empty svg { width: 56px; height: 56px; color: #9ca3af; margin: 0 auto 8px; stroke-width: 1.4; }
        .empty h2 { margin-bottom: 6px; }
        .empty p { margin: 0 auto 16px; max-width: 340px; }
        footer { background: #fff; border-top: 1px solid var(--line); padding: 24px 0 28px; font-size: 14px; color: var(--muted); }
        footer .links { display: flex; flex-wrap: wrap; gap: 8px 16px; margin: 8px 0 12px; }
        footer a { text-decoration: none; }
        nav.bottom { position: fixed; left: 0; right: 0; bottom: 0; z-index: 40; background: #fff; border-top: 1px solid var(--line); display: grid; grid-template-columns: repeat(4, 1fr); padding-bottom: env(safe-area-inset-bottom); }
        nav.bottom a { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 2px; height: var(--navh); font-size: 11px; text-decoration: none; color: var(--muted); }
        nav.bottom a.on { color: var(--p); font-weight: 600; }
        nav.bottom .ic { position: relative; display: block; }
        nav.bottom .count { top: -6px; right: -12px; border-color: #fff; }
        input.f, select.f, textarea.f { width: 100%; border: 1px solid #d1d5db; border-radius: 8px; padding: 10px 12px; font: inherit; background: #fff; min-height: 44px; color: var(--ink); }
        input.f:focus, select.f:focus, textarea.f:focus { outline: 2px solid var(--p); outline-offset: 0; border-color: transparent; }
        .f.bad { border-color: var(--bad); background: #fef2f2; }
        label.l { display: block; font-weight: 600; font-size: 14px; margin: 12px 0 4px; }
        .err { color: var(--bad); font-size: 13px; margin-top: 4px; }
        .err:empty { display: none; }
        .row { display: flex; gap: 12px; align-items: center; }
        .qty { display: inline-flex; border: 1px solid #d1d5db; border-radius: 8px; overflow: hidden; background: #fff; }
        .qty button { border: 0; background: #f3f4f6; width: 38px; height: 38px; font-size: 18px; cursor: pointer; color: var(--ink); }
        .qty input { width: 44px; text-align: center; border: 0; font: inherit; -moz-appearance: textfield; }
        .qty input::-webkit-inner-spin-button { -webkit-appearance: none; }
        .buybar { position: fixed; left: 0; right: 0; bottom: 0; z-index: 40; background: #fff; border-top: 1px solid var(--line); padding: 10px 12px calc(10px + env(safe-area-inset-bottom)); display: flex; gap: 8px; align-items: center; box-shadow: 0 -4px 16px rgba(0,0,0,.06); }
        body.has-nav .buybar { bottom: calc(var(--navh) + env(safe-area-inset-bottom)); padding-bottom: 10px; }
        .pager { display: flex; gap: 8px; justify-content: center; margin-top: 20px; }
        .crumb { font-size: 13px; margin: 0 0 8px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .crumb a { text-decoration: none; color: var(--p); }
        .rich p { margin: 0 0 12px; } .rich ul, .rich ol { padding-left: 20px; }
        @media (min-width: 720px) {
            .wrap { padding: 0 20px; }
            header.top .wrap { grid-template-columns: auto minmax(0, 1fr) auto; grid-template-areas: "logo search cart"; gap: 24px; padding-top: 10px; }
            .search { max-width: 640px; width: 100%; justify-self: center; }
            .grid { grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
            .rail { grid-auto-columns: 24%; gap: 12px; }
            h1 { font-size: 24px; } h2 { font-size: 19px; }
        }
        @media (min-width: 960px) {
            body.has-nav, body.has-bar, body.has-nav.has-bar { padding-bottom: 0; }
            nav.bottom { display: none; }
            .grid { grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 14px; }
            .rail { grid-auto-columns: calc(20% - 11.2px); gap: 14px; }
            .buybar, body.has-nav .buybar { position: static; box-shadow: none; border: 0; padding: 0; margin-top: 16px; background: transparent; }
        }
    </style>
    @include('public.partials.tracking', ['tracking' => $tracking ?? null])
</head>
@php
    $tab = $tab ?? null;
    $wa = $brand->whatsapp();
    $chatUrl = $wa !== '' ? 'https://wa.me/'.$wa.'?text='.rawurlencode($chatText ?? 'Halo '.$brand->brand().', saya mau tanya.') : null;
@endphp
<body class="{{ empty($noBottomNav) ? 'has-nav' : '' }} {{ $bodyClass ?? '' }}">
    @if (filled($brand->get('announcement')))<div class="bar">{{ $brand->get('announcement') }}</div>@endif
    <header class="top">
        <div class="wrap">
            <a class="logo" href="/">@if ($logo)<img src="{{ $logo }}" alt="" width="32" height="32">@endif<span>{{ $brand->brand() }}</span></a>
            <form class="search" action="/produk" method="get" role="search">
                <svg class="i" viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                <input type="search" name="q" placeholder="Cari di {{ $brand->brand() }}" value="{{ $q ?? '' }}" maxlength="60" aria-label="Cari produk" enterkeyhint="search">
            </form>
            <div class="acts">
                {{-- Prompt AX: the same link for everyone (pages stay cacheable); /akun sends a visitor without an account to /masuk. --}}
                <a class="cart-link" href="/akun" aria-label="Akun saya" title="Akun saya">
                    <svg class="i" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 20.5c1.5-3.8 4.5-5.5 8-5.5s6.5 1.7 8 5.5"/></svg>
                </a>
                <a class="cart-link" href="/keranjang" aria-label="Keranjang">
                    <svg class="i" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 4h2l2.2 10.2a1.5 1.5 0 0 0 1.5 1.2h8.6a1.5 1.5 0 0 0 1.5-1.1L20.5 8H6"/><circle cx="9.5" cy="19.5" r="1.3"/><circle cx="17" cy="19.5" r="1.3"/></svg>
                    <i class="count" data-cart-count></i>
                </a>
            </div>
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
                <a href="/kategori">Kategori</a>
                <a href="/akun">Akun saya</a>
                @foreach ($pages as $slug => $label)<a href="/{{ $slug }}">{{ $label }}</a>@endforeach
                {{-- Prompt AY: only while the agency's affiliate programme is on (turning it on or off renews the cached pages). --}}
                @if (\App\Models\AffiliateProgram::live() !== null)<a href="/afiliasi">Program afiliasi</a>@endif
            </div>
            @if ($chatUrl)<a class="btn wa" href="https://wa.me/{{ $wa }}" rel="noopener">Chat WhatsApp</a>@endif
            @if (filled($brand->get('footer')))<p>{{ $brand->get('footer') }}</p>@endif
        </div>
    </footer>
    @yield('bar')
    @if (empty($noBottomNav))
        <nav class="bottom" aria-label="Menu">
            <a href="/" class="{{ $tab === 'home' ? 'on' : '' }}"><svg class="i" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V20h14V9.5"/><path d="M10 20v-6h4v6"/></svg>Beranda</a>
            <a href="/kategori" class="{{ $tab === 'cats' ? 'on' : '' }}"><svg class="i" viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="4" width="6.5" height="6.5" rx="1.5"/><rect x="13.5" y="4" width="6.5" height="6.5" rx="1.5"/><rect x="4" y="13.5" width="6.5" height="6.5" rx="1.5"/><rect x="13.5" y="13.5" width="6.5" height="6.5" rx="1.5"/></svg>Kategori</a>
            <a href="/keranjang" class="{{ $tab === 'cart' ? 'on' : '' }}"><span class="ic"><svg class="i" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 4h2l2.2 10.2a1.5 1.5 0 0 0 1.5 1.2h8.6a1.5 1.5 0 0 0 1.5-1.1L20.5 8H6"/><circle cx="9.5" cy="19.5" r="1.3"/><circle cx="17" cy="19.5" r="1.3"/></svg><i class="count" data-cart-count></i></span>Keranjang</a>
            @if ($chatUrl)
                <a href="{{ $chatUrl }}" rel="noopener"><svg class="i" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 11.5a8 8 0 0 1-11.6 7.1L4 20l1.4-4.2A8 8 0 1 1 20 11.5z"/></svg>Chat</a>
            @else
                <a href="/kontak"><svg class="i" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 11.5a8 8 0 0 1-11.6 7.1L4 20l1.4-4.2A8 8 0 1 1 20 11.5z"/></svg>Kontak</a>
            @endif
        </nav>
    @endif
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
            // Photo frames shimmer until their picture arrives (lazy images load as they scroll in).
            function frames() { document.querySelectorAll('.ph.load img').forEach(function (img) { var done = function () { img.parentNode.classList.remove('load'); }; if (img.complete && img.naturalWidth) { done(); } else { img.addEventListener('load', done); img.addEventListener('error', done); } }); }
            document.addEventListener('DOMContentLoaded', function () { count(); frames(); });
            return { cart: cart, save: save, add: add, count: count, attr: attr, rupiah: rupiah, post: post, px: px, clear: function () { save([]); }, frames: frames };
        })();
    </script>
    @stack('scripts')
</body>
</html>
