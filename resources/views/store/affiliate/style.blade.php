{{-- Prompt AY: styles of the affiliate pages. --}}
@include('store.account.nav-style')
<style>
    .aff { max-width: 860px; margin: 0 auto; display: grid; gap: 14px; }
    .aff-hero { background: linear-gradient(135deg, var(--p), color-mix(in srgb, var(--p) 60%, #000)); color: #fff; border-radius: 16px; padding: 22px 18px; }
    .aff-hero h1 { color: #fff; margin: 0 0 6px; font-size: 24px; line-height: 1.25; }
    .aff-hero p { margin: 0 0 14px; opacity: .92; }
    .aff-hero .btn { background: #fff; color: var(--p); }
    .aff-steps { display: grid; gap: 10px; grid-template-columns: 1fr; counter-reset: s; margin: 0; padding: 0; list-style: none; }
    .aff-steps li { background: #fff; border: 1px solid var(--line); border-radius: 12px; padding: 12px 12px 12px 48px; position: relative; font-size: 14px; }
    .aff-steps li::before { counter-increment: s; content: counter(s); position: absolute; left: 12px; top: 12px; width: 26px; height: 26px; border-radius: 50%; background: var(--p); color: #fff; font-weight: 700; display: grid; place-items: center; font-size: 13px; }
    table.t { width: 100%; border-collapse: collapse; font-size: 14px; }
    table.t th, table.t td { text-align: left; padding: 8px 6px; border-bottom: 1px solid var(--line); vertical-align: top; }
    table.t th { font-size: 12px; text-transform: uppercase; letter-spacing: .03em; color: var(--muted); font-weight: 600; }
    table.t td.n, table.t th.n { text-align: right; white-space: nowrap; }
    .stats { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
    .stat { background: #fff; border: 1px solid var(--line); border-radius: 12px; padding: 10px 12px; }
    .stat small { display: block; color: var(--muted); font-size: 12px; }
    .stat b { font-size: 18px; color: var(--ink); }
    .bar-p { height: 8px; border-radius: 999px; background: #e5e7eb; overflow: hidden; margin: 8px 0 4px; }
    .bar-p i { display: block; height: 100%; background: var(--p); border-radius: 999px; }
    .copy { display: flex; gap: 6px; align-items: stretch; margin-top: 6px; }
    .copy input { flex: 1; min-width: 0; font-size: 13px; }
    .copy .btn { padding: 0 12px; min-height: 44px; font-size: 13px; white-space: nowrap; }
    .kit { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
    .kit a { display: block; border: 1px solid var(--line); border-radius: 10px; overflow: hidden; background: #fff; text-decoration: none; color: var(--ink); font-size: 13px; }
    .kit img { width: 100%; aspect-ratio: 1; object-fit: contain; background: #f9fafb; display: block; }
    .kit span { display: block; padding: 6px 8px; }
    .cap { white-space: pre-wrap; background: #f9fafb; border: 1px solid var(--line); border-radius: 10px; padding: 10px; font-size: 14px; margin: 8px 0 6px; }
    details.faq { background: #fff; border: 1px solid var(--line); border-radius: 12px; padding: 12px 14px; }
    details.faq summary { font-weight: 600; cursor: pointer; }
    details.faq p { margin: 8px 0 0; font-size: 14px; color: var(--muted); }
    @media (min-width: 720px) {
        .aff-hero { padding: 32px 28px; } .aff-hero h1 { font-size: 30px; }
        .aff-steps { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        .stats { grid-template-columns: repeat(4, minmax(0, 1fr)); }
        .kit { grid-template-columns: repeat(4, minmax(0, 1fr)); }
    }
</style>
