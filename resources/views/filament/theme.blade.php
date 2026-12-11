<style>
    /*
     * JITU LEAD panel theme (Prompt BB): one place for colour, spacing, corners, shadows and type. Layout patterns
     * follow common shipping dashboards (light page, white cards, grouped sidebar, dense tables); the brand stays
     * JITU LEAD red. Page-specific blocks (Pengiriman cards, Perlu ditindak) live in public/css/jitu/theme.css.
     */
    :root {
        --jl-red: #dc2626; --jl-red-dark: #b91c1c; --jl-red-deep: #991b1b; --jl-red-soft: #fef2f2; --jl-red-line: #fecaca;
        --jl-ink: #111827; --jl-muted: #6b7280; --jl-line: #e5e7eb; --jl-page: #f4f5f7; --jl-card: #fff;
        --jl-radius: .75rem; --jl-radius-sm: .5rem;
        --jl-shadow: 0 1px 2px rgba(17,24,39,.04), 0 1px 3px rgba(17,24,39,.06);
        --jl-space: 1rem;
    }
    body, .fi-body { background: var(--jl-page); color: var(--jl-ink); }
    .fi-main-ctn, .fi-main { background: transparent; }

    /* Sidebar: white, grouped, folding groups; the open page in brand red with a bar on its left */
    .fi-sidebar { background: #fff; border-inline-end: 1px solid var(--jl-line); }
    .fi-sidebar-header { background: #fff; box-shadow: none; border-bottom: 1px solid var(--jl-line); }
    .fi-sidebar-nav { background: transparent; row-gap: .75rem; }
    .fi-sidebar-item-button, .fi-sidebar-group-button { border-radius: var(--jl-radius-sm); }
    .fi-sidebar-item-label { color: #374151; font-weight: 500; }
    .fi-sidebar-item-icon { color: #9ca3af; }
    .fi-sidebar-group-label { text-transform: uppercase; letter-spacing: .07em; font-size: .7rem; font-weight: 700; color: #9ca3af; }
    .fi-sidebar-group-collapse-button { color: #9ca3af; }
    .fi-sidebar-item:not(.fi-active) .fi-sidebar-item-button:hover { background: #f3f4f6; }
    .fi-sidebar-item.fi-active .fi-sidebar-item-button { background: var(--jl-red-soft); box-shadow: inset 3px 0 0 var(--jl-red); }
    .fi-sidebar-item.fi-active .fi-sidebar-item-label, .fi-sidebar-item.fi-active .fi-sidebar-item-icon { color: var(--jl-red-dark); font-weight: 700; }
    .fi-sidebar .fi-badge { font-weight: 700; }
    .fi-sidebar .fi-badge.fi-color-danger { background: var(--jl-red); color: #fff; --tw-ring-color: transparent; }
    .fi-sidebar .fi-tenant-menu-trigger { border: 1px solid var(--jl-line); border-radius: var(--jl-radius-sm); }

    /* Top bar: white with a thin brand line */
    .fi-topbar { background: #fff; border-bottom: 2px solid var(--jl-red); box-shadow: none; }
    .fi-topbar nav { background: #fff; }

    /* Headings, cards, tables */
    .fi-header-heading { font-weight: 800; letter-spacing: -.015em; color: var(--jl-ink); font-size: 1.5rem; }
    .fi-section, .fi-ta-ctn, .fi-wi-stats-overview-stat, .fi-wi-chart, .fi-wi-widget > .fi-section {
        background: var(--jl-card); border-radius: var(--jl-radius); box-shadow: var(--jl-shadow); --tw-ring-color: var(--jl-line); }
    .fi-ta-header-cell { background: #f9fafb; font-size: .75rem; text-transform: uppercase; letter-spacing: .04em; color: var(--jl-muted); }
    .fi-ta-row:hover { background: #fafafa; }
    .fi-ta-text-item, .fi-ta-cell { font-size: .875rem; }
    .fi-tabs { border-radius: var(--jl-radius); box-shadow: var(--jl-shadow); }
    .fi-btn { border-radius: var(--jl-radius-sm); }
    .fi-btn.fi-color-primary:not(.fi-outlined) { background: var(--jl-red); }
    .fi-btn.fi-color-primary:not(.fi-outlined):hover { background: var(--jl-red-dark); }
    .fi-input-wrp { border-radius: var(--jl-radius-sm); }
    /* Period picker (App\Support\Period::fields): a dropdown, full width on phones, about 220px from tablets up, with its dates beside it */
    .jl-period-row { gap: .25rem .75rem; }
    .jl-period-select { width: 100%; }
    @media (min-width: 768px) { .jl-period-select { width: 14rem; } }
    .jl-period-caption { line-height: 1.25rem; }
    @media (min-width: 768px) { .jl-period-caption { padding-bottom: .55rem; } }
    /* Toggle buttons (interest): only the chosen one is filled */
    .fi-fo-toggle-buttons-input:not(:checked) + .fi-btn.fi-color-primary,
    .fi-fo-toggle-buttons-input:not(:checked) + .fi-btn.fi-color-primary:hover { background: #fff; color: var(--gray-700); box-shadow: inset 0 0 0 1px var(--gray-300); }
    .fi-fo-toggle-buttons-input:not(:checked) + .fi-btn.fi-color-primary:hover { background: var(--gray-50); }
    .dark .fi-fo-toggle-buttons-input:not(:checked) + .fi-btn.fi-color-primary { background: var(--gray-900); color: var(--gray-200); box-shadow: inset 0 0 0 1px var(--gray-700); }

</style>
<link rel="stylesheet" href="{{ asset('css/jitu/theme.css') }}?v={{ @filemtime(public_path('css/jitu/theme.css')) }}">
{{-- Phone and tablet layout for every panel page: public/css/jitu/responsive.css (see docs/ui-audit.md) --}}
<link rel="stylesheet" href="{{ asset('css/jitu/responsive.css') }}?v={{ @filemtime(public_path('css/jitu/responsive.css')) }}">
{{-- --jl-vvh: the height of the part of the screen that is visible, above the on-screen keyboard (iOS Safari keeps
     100dvh at full height while the keyboard is up). A field that is typed in stays in sight when the keyboard opens. --}}
<script>
    (function () {
        var vv = window.visualViewport, root = document.documentElement;
        if (!vv) return;
        function update() {
            root.style.setProperty('--jl-vvh', Math.round(vv.height) + 'px');
            var el = document.activeElement;
            if (el && /^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName) && window.matchMedia('(max-width: 1023px)').matches) {
                el.scrollIntoView({ block: 'nearest' });
            }
        }
        vv.addEventListener('resize', update);
        update();
    })();
    // On touch screens a tap also opens a button's tooltip, which then stays on screen over what the button opened
    // (Inbox "Aksi lain" over the avatar). The button's label stays available to screen readers (aria-label).
    document.addEventListener('pointerdown', function (e) {
        if (e.pointerType !== 'touch') return;
        var el = e.target.closest && e.target.closest('button, a, [role="button"]');
        if (el && el._tippy) { el._tippy.setProps({ touch: false }); el._tippy.hide(); }
    }, true);
</script>
