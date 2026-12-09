{{-- Prompt AX: styles of the account pages. --}}
<style>
    .acc { max-width: 720px; margin: 0 auto; display: grid; gap: 12px; }
    .acc-tabs { display: flex; gap: 6px; overflow-x: auto; scrollbar-width: none; }
    .acc-tabs a { flex: none; padding: 8px 14px; border-radius: 999px; background: #fff; border: 1px solid var(--line); text-decoration: none; font-size: 14px; color: var(--muted); }
    .acc-tabs a.on { background: var(--p); border-color: var(--p); color: #fff; font-weight: 600; }
    .note { border-radius: 10px; padding: 10px 12px; font-size: 14px; }
    .note.ok { background: #f0fdf4; border: 1px solid #bbf7d0; color: #166534; }
    .note.bad { background: #fef2f2; border: 1px solid #fecaca; color: var(--bad); }
    .note.info { background: #eff6ff; border: 1px solid #bfdbfe; color: #1e3a8a; }
    .pill { display: inline-block; font-size: 12px; font-weight: 600; border-radius: 999px; padding: 2px 9px; }
    .pill.ok { background: #dcfce7; color: #166534; } .pill.wait { background: #fef3c7; color: #92400e; } .pill.bad { background: #fee2e2; color: var(--bad); } .pill.main { background: color-mix(in srgb, var(--p) 12%, #fff); color: var(--p); }
    .check { display: flex; gap: 10px; align-items: flex-start; font-size: 14px; margin-top: 12px; cursor: pointer; }
    .check input { margin-top: 3px; width: 18px; height: 18px; accent-color: var(--p); flex: none; }
    .linkbtn { background: none; border: 0; padding: 0; font: inherit; color: var(--p); cursor: pointer; text-decoration: underline; }
    .actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 12px; }
    .actions form { margin: 0; }
</style>
