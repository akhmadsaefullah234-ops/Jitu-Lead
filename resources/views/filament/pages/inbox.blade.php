<x-filament-panels::page>
    <style>
        .wa { display: grid; grid-template-columns: 20rem 1fr; gap: 1rem; min-height: 32rem; }
        @media (max-width: 800px) {
            .wa { grid-template-columns: 1fr; min-height: 0; }
            .wa--open .wa-list, .wa:not(.wa--open) .wa-chat { display: none; }
            .wa-list, .wa-chat { max-height: none; }
            /* The chat fills the screen under the top bar: messages scroll, the compose box stays at the bottom,
               also while the keyboard is open (the viewport resizes with it, see pwa-head). */
            .wa .wa-chat { height: calc(100vh - 4.9rem); height: calc(var(--jl-vvh, 100dvh) - 4.9rem); max-height: none; margin-inline: -.75rem; border-radius: 0; border-inline: 0; }
            .fi-page:has(.wa--open) .fi-header { display: none; }
            .fi-page:has(.wa--open) .fi-page-header-main-ctn { padding-block: .3rem 0; row-gap: 0; }
            .wa .wa-compose { padding-bottom: calc(.7rem + env(safe-area-inset-bottom)); }
            .wa .wa-compose textarea { max-height: 30vh; max-height: 30dvh; }
        }
        /* Chat header: one compact row (back, name, stage, product, ⋯); the lead's details fold out under the name. */
        .wa-head { flex: none; padding: .45rem .6rem; border-bottom: 1px solid var(--gray-200); min-width: 0; }
        .wa-bar { display: flex; align-items: center; gap: .4rem; min-height: 2.5rem; min-width: 0; }
        .wa-back { display: none; flex: none; width: 2rem; height: 2rem; align-items: center; justify-content: center; border-radius: 9999px; color: var(--gray-700); }
        .wa-back:hover { background: var(--gray-100); }
        @media (max-width: 800px) { .wa-back { display: inline-flex; } }
        .wa-name { flex: 1 1 auto; min-width: 0; min-height: 2.75rem; display: flex; align-items: center; gap: .3rem; text-align: left; padding: .2rem 0; }
        .wa-name strong { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: .95rem; }
        .wa-name .chev { flex: none; width: 1rem; height: 1rem; color: var(--gray-400); transition: transform .15s; }
        .wa-name[aria-expanded="true"] .chev { transform: rotate(180deg); }
        .wa-dot { flex: none; width: .55rem; height: .55rem; border-radius: 9999px; background: #f59e0b; }
        .wa-chip { flex: 0 1 auto; min-width: 0; max-width: 6rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: .75rem; font-weight: 600; color: var(--gray-700); background: var(--gray-100); border-radius: 9999px; padding: .1rem .5rem; }
        .wa-chip-prod { flex: 0 1 auto; min-width: 0; max-width: 6rem; display: flex; }
        .wa-chip-prod .fi-badge { max-width: 100%; min-width: 0; }
        .wa-chip-prod .fi-badge-label-ctn, .wa-chip-prod .fi-badge-label { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .wa-more { flex: none; }
        .wa-name { min-width: 5.5rem; }
        /* The stage chip as a button, and its panel: a popover under it on wide screens, a bottom sheet on phones. */
        .wa-stage { position: relative; flex: 0 1 auto; min-width: 0; max-width: 7rem; display: flex; }
        .wa-stage .wa-chip { max-width: 100%; }
        .wa-chip-btn { display: inline-flex; align-items: center; gap: .15rem; min-height: 1.75rem; cursor: pointer; border: 1px solid transparent; }
        .wa-chip-btn:hover, .wa-chip-btn[aria-expanded="true"] { border-color: var(--gray-300); background: var(--gray-200); }
        .wa-chip-btn:focus-visible { outline: 2px solid var(--primary-600); outline-offset: 1px; }
        .wa-chip-t { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .wa-chip-chev { flex: none; width: .9rem; height: .9rem; color: var(--gray-500); transition: transform .15s; }
        .wa-chip-btn[aria-expanded="true"] .wa-chip-chev { transform: rotate(180deg); }
        .wa-stage-back { display: none; }
        .wa-stage-pop { position: absolute; top: calc(100% + .35rem); right: 0; z-index: 40; width: 16rem; max-height: min(24rem, 60vh); overflow-y: auto; padding: .3rem; background: white; border: 1px solid var(--gray-200); border-radius: .65rem; box-shadow: 0 10px 25px -5px rgb(0 0 0 / .15), 0 4px 8px -4px rgb(0 0 0 / .1); }
        .wa-stage-h { display: flex; justify-content: space-between; align-items: center; padding: .35rem .5rem .4rem; font-size: .75rem; font-weight: 600; color: var(--gray-500); }
        .wa-stage-k { font-weight: 500; color: var(--gray-400); }
        .wa-stage-opt { display: flex; align-items: center; gap: .55rem; width: 100%; min-height: 2.5rem; padding: .35rem .5rem; border-radius: .45rem; text-align: left; font-size: .875rem; color: var(--gray-800); }
        .wa-stage-opt:hover:not([disabled]), .wa-stage-opt:focus-visible { background: var(--gray-100); outline: none; }
        .wa-stage-opt[aria-current="true"] { background: var(--primary-50); color: var(--primary-700); font-weight: 600; cursor: default; }
        .wa-stage-n { flex: none; width: 1.25rem; height: 1.25rem; display: inline-flex; align-items: center; justify-content: center; border: 1px solid var(--gray-300); border-radius: .3rem; font-size: .7rem; color: var(--gray-500); }
        .wa-stage-n:empty { border-color: transparent; }
        .wa-stage-name { flex: 1 1 auto; min-width: 0; overflow-wrap: anywhere; }
        .wa-stage-now { flex: none; font-size: .7rem; font-weight: 600; color: var(--primary-700); }
        .dark .wa-stage-pop { background: var(--gray-900); border-color: var(--gray-700); }
        .dark .wa-stage-opt { color: var(--gray-100); }
        .dark .wa-stage-opt:hover:not([disabled]) { background: var(--gray-800); }
        .dark .wa-stage-opt[aria-current="true"] { background: var(--gray-800); color: var(--primary-300); }
        .dark .wa-chip-btn:hover, .dark .wa-chip-btn[aria-expanded="true"] { background: var(--gray-700); border-color: var(--gray-600); }
        @media (max-width: 800px) {
            .wa-stage-back { display: block; position: fixed; inset: 0; z-index: 60; background: rgb(0 0 0 / .4); }
            .wa-stage-pop { position: fixed; top: auto; left: 0; right: 0; bottom: 0; z-index: 61; width: auto; max-height: 75vh; max-height: 75dvh; border-radius: 1rem 1rem 0 0; padding: .5rem .5rem calc(.75rem + env(safe-area-inset-bottom)); }
            .wa-stage-h { padding: .4rem .6rem .6rem; font-size: .875rem; color: var(--gray-700); }
            .wa-stage-h::before { content: ""; position: absolute; top: .35rem; left: 50%; width: 2.5rem; height: .25rem; margin-left: -1.25rem; border-radius: 9999px; background: var(--gray-300); }
            .wa-stage-pop .wa-stage-h { padding-top: .9rem; }
            .wa-stage-k, .wa-stage-n { display: none; }
            .wa-stage-opt { min-height: 3rem; font-size: .95rem; padding-inline: .75rem; }
        }
        @media (max-width: 420px) { .wa-chip, .wa-chip-prod { max-width: 4.5rem; } .wa-stage { max-width: 5.25rem; } .wa-chip-prod .fi-badge { padding-inline: .4rem; } .wa-chip-prod .fi-badge .fi-icon { display: none; } }
        @media (min-width: 1024px) { .wa-chip, .wa-chip-prod, .wa-stage { max-width: 14rem; } }
        .wa-details { padding: .3rem 0 .15rem; font-size: .75rem; color: var(--gray-500); line-height: 1.5; overflow-wrap: anywhere; }
        .wa-details a { text-decoration: underline; }
        /* What the route means for this message: a quiet line, or a warning that opens to the full explanation. */
        .wa-route { flex: none; margin: 0 .7rem; padding: .3rem 0 0; font-size: .75rem; color: var(--gray-500); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .wa-route.warn { padding: 0; margin: .35rem .7rem 0; white-space: normal; border-radius: .45rem; background: #fffbeb; color: #92400e; border: 1px solid #fde68a; }
        .wa-route.warn summary { cursor: pointer; list-style: none; padding: .3rem .55rem; font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .wa-route.warn summary::-webkit-details-marker { display: none; }
        .wa-route.warn summary::before { content: "⚠ "; }
        .wa-route.warn[open] summary { white-space: normal; }
        .wa-route.warn p { margin: 0; padding: 0 .55rem .4rem; }
        .wa-paused { flex: none; margin: .3rem .7rem 0; font-size: .75rem; color: var(--gray-500); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .dark .wa-route.warn { background: #451a03; color: #fde68a; border-color: #78350f; }
        .dark .wa-chip { background: var(--gray-800); color: var(--gray-200); }
        .wa-list, .wa-chat { background: white; border: 1px solid var(--gray-200); border-radius: .75rem; overflow: hidden; }
        .wa-list { overflow-y: auto; max-height: calc(100vh - 12rem); max-height: calc(100dvh - 12rem); }
        .wa-item { display: block; width: 100%; text-align: left; padding: .7rem .9rem; border-bottom: 1px solid var(--gray-100); }
        .wa-item[aria-current="true"] { background: var(--gray-100); }
        .wa-item .n { display: flex; justify-content: space-between; font-weight: 600; font-size: .875rem; }
        .wa-item .p { font-size: .75rem; color: var(--gray-500); }
        .wa-prod { display: inline-block; margin-top: .2rem; font-size: .75rem; font-weight: 600; color: var(--primary-700); background: var(--primary-50); border-radius: 9999px; padding: .05rem .5rem; max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .wa-prod.none { color: var(--gray-500); background: var(--gray-100); }
        .dark .wa-prod { background: var(--gray-800); color: var(--primary-300); }
        .wa-act { background: #ffe4e6; color: #9f1239; font-weight: 600; border-radius: 9999px; padding: 0 .45rem; font-size: .75rem; white-space: nowrap; }
        .wa-search { position: sticky; top: 0; z-index: 1; background: white; padding: .5rem .6rem; border-bottom: 1px solid var(--gray-200); }
        .wa-search input { width: 100%; min-width: 0; border: 1px solid var(--gray-300); border-radius: .5rem; padding: .45rem .7rem; font-size: 1rem; background: transparent; }
        @media (min-width: 801px) { .wa-search input { font-size: .875rem; } }
        .dark .wa-search { background: var(--gray-900); border-color: var(--gray-700); }
        .dark .wa-search input { border-color: var(--gray-700); color: var(--gray-100); }
        .wa-filter { display: flex; flex-wrap: wrap; gap: .35rem; padding: .5rem .6rem; border-bottom: 1px solid var(--gray-200); }
        .wa-fchip { display: inline-flex; align-items: center; gap: .3rem; border: 1px solid var(--gray-300); border-radius: 9999px; padding: .2rem .65rem; font-size: .75rem; font-weight: 500; background: transparent; }
        .wa-fchip[aria-pressed="true"] { background: var(--primary-600); border-color: var(--primary-600); color: white; }
        .dark .wa-filter { border-color: var(--gray-700); }
        /* The one shipping mark on a chat card: an unhandled closing. Same size as the unread badge, so the card keeps its height. */
        .wa-item .n .wa-tags { display: inline-flex; gap: .25rem; align-items: center; flex: none; }
        .wa-ok { background: #15803d; color: white; border-radius: 9999px; padding: 0 .45rem; font-size: .75rem; font-weight: 700; }
        .dark .wa-ok { background: #22c55e; color: #052e16; }
        /* A failed pickup: red, same size as OK. */
        .wa-fail { background: #b91c1c; color: white; border-radius: 9999px; padding: 0 .45rem; font-size: .75rem; font-weight: 700; white-space: nowrap; }
        .dark .wa-fail { background: #f87171; color: #450a0a; }
        .wa-failline { color: #991b1b; font-weight: 600; }
        .wa-failline span { color: var(--gray-600); font-weight: 400; }
        .dark .wa-failline { color: #fca5a5; } .dark .wa-failline span { color: var(--gray-400); }
        .wa-faildet { display: flex; flex-wrap: wrap; align-items: center; gap: .25rem .5rem; }
        .wa-faildet code { font-size: .8125rem; overflow-wrap: anywhere; }
        .wa-faildet button { border: 1px solid var(--gray-300); border-radius: 9999px; padding: .1rem .6rem; font-size: .75rem; font-weight: 600; }
        .dark .wa-faildet button { border-color: var(--gray-600); }
        .wa-fchip { flex-wrap: wrap; }
        .wa-risk { font-size: .8125rem; color: var(--gray-700); }
        .wa-risk[data-level="high"] b { color: #b91c1c; } .wa-risk[data-level="attention"] b { color: #b45309; }
        .wa-make-review { text-decoration: underline; color: inherit; font: inherit; }
        .dark .wa-risk { color: var(--gray-300); } .dark .wa-risk[data-level="high"] b { color: #fca5a5; } .dark .wa-risk[data-level="attention"] b { color: #fcd34d; }
        .wa-fchip .fail { color: #b91c1c; font-weight: 600; }
        .wa-fchip[aria-pressed="true"] .fail { color: inherit; }
        .wa-okline { color: #166534; font-weight: 600; }
        .wa-okline span { color: var(--gray-600); font-weight: 400; }
        .dark .wa-okline { color: #86efac; } .dark .wa-okline span { color: var(--gray-400); }
        .wa-print { background: #fef3c7; color: #92400e; font-weight: 600; border-radius: 9999px; padding: 0 .45rem; font-size: .75rem; white-space: nowrap; }
        .wa-spam { background: #fef3c7; color: #92400e; border-radius: 9999px; padding: 0 .45rem; font-size: .75rem; white-space: nowrap; }
        .wa-act { background: #ffe4e6; color: #9f1239; border-radius: 9999px; padding: 0 .45rem; font-size: .75rem; font-weight: 600; white-space: nowrap; }
        .dark .wa-act { background: #4c0519; color: #fecdd3; }
        .wa-badge { background: var(--primary-600); color: white; border-radius: 9999px; padding: 0 .45rem; font-size: .75rem; }
        .wa-chat { display: flex; flex-direction: column; max-height: calc(100vh - 12rem); max-height: calc(100dvh - 12rem); }
        .wa-proof { font-size: .75rem; font-weight: 600; color: #92400e; background: #fef3c7; border-radius: 9999px; padding: .15rem .55rem; }
        .wa-msgs { flex: 1; overflow-y: auto; padding: 1rem; display: flex; flex-direction: column; gap: .4rem; background: var(--gray-50); }
        .wa-m { max-width: 75%; padding: .45rem .7rem; border-radius: .7rem; font-size: .875rem; word-break: break-word; background: white; border: 1px solid var(--gray-200); }
        .wa-m.out { align-self: flex-end; background: #dcfce7; border-color: #bbf7d0; }
        .wa-m.out.gw { background: #dbeafe; border-color: #bfdbfe; }
        .wa-m .b { white-space: pre-wrap; }
        .wa-m .meta { font-size: .75rem; color: var(--gray-500); margin-top: .15rem; }
        .wa-m.failed { border-color: var(--danger-600); }
        .wa-m { position: relative; }
        /* A sticker stands on its own, without a bubble behind it. */
        .wa-m.sticker, .dark .wa-m.sticker, .dark .wa-m.out.sticker { background: none; border: 0; padding: 0; }
        .wa-m.sticker img { display: block; max-width: 140px; max-height: 140px; }
        .wa-m.has-react { margin-bottom: .55rem; }
        .wa-react { position: absolute; bottom: -.7rem; right: .4rem; display: flex; gap: .1rem; font-size: .8rem; line-height: 1; background: white; border: 1px solid var(--gray-200); border-radius: 9999px; padding: .1rem .3rem; }
        .wa-m.out .wa-react { right: auto; left: .4rem; }
        .dark .wa-react { background: var(--gray-800); border-color: var(--gray-700); }
        .wa-vn-label { font-size: .75rem; font-weight: 600; color: var(--gray-600); margin-bottom: .2rem; }
        .wa-m audio { display: block; width: min(16rem, 62vw); max-width: 100%; height: 2.5rem; }
        .wa-m video { display: block; max-width: 100%; max-height: 18rem; border-radius: .5rem; background: black; }
        .wa-transcript { margin-top: .25rem; font-size: .75rem; color: var(--gray-600); font-style: italic; white-space: pre-wrap; }
        .wa-card { display: block; min-width: 11rem; border-radius: .5rem; background: var(--gray-50); border: 1px solid var(--gray-200); padding: .4rem .55rem; font-size: .8rem; }
        .wa-card + .wa-card { margin-top: .3rem; }
        .wa-card a, .wa-card button { font-weight: 600; text-decoration: underline; }
        .dark .wa-card { background: var(--gray-800); border-color: var(--gray-700); }
        /* The compose box never shrinks; the messages and a long AI suggestion give up room (and scroll) instead,
           so the send and attach buttons stay on screen. */
        .wa-compose { flex: none; padding: .6rem .7rem .7rem; border-top: 1px solid var(--gray-200); min-width: 0; }
        .wa-msgs { min-height: 2.5rem; }
        /* A short chat sits just above the compose box, like WhatsApp, instead of leaving an empty band under it */
        .wa-msgs > :first-child { margin-top: auto; }
        .ai-draft { flex: none; max-height: 22vh; overflow-y: auto; }
        .ai-draft-body { white-space: pre-wrap; margin: .35rem 0; }
        .wa-quick { display: flex; gap: .35rem; margin: 0 0 .45rem; overflow-x: auto; scrollbar-width: none; min-width: 0; }
        .wa-quick::-webkit-scrollbar { display: none; }
        .wa-quick > * { flex: none; }
        .wa-quick .fi-btn, .wa-quick-stage { min-height: 2rem; padding: .25rem .65rem; border-radius: 9999px; font-size: .8125rem; box-shadow: inset 0 0 0 1px var(--gray-300); background: #fff; }
        .wa-quick-stage { display: inline-flex; align-items: center; gap: .3rem; font-weight: 600; color: var(--gray-700); }
        .wa-quick-stage:hover { background: var(--gray-50); }
        .wa-quick:not(:has(button, a)) { display: none; }
        .wa-compose-row { display: flex; align-items: flex-start; gap: .35rem; min-width: 0; }
        /* Level with the top of the text: a long message (e.g. an AI suggestion) never pushes them out of sight. */
        .wa-compose-row > .wa-compose-btn { flex: none; margin-top: .1rem; }
        /* 3 lines to start, grows with the text (see grow() below) up to 28% of the screen or 10 lines, then scrolls */
        .wa-compose textarea { flex: 1 1 auto; min-width: 0; width: 100%; box-sizing: border-box; border: 1px solid var(--gray-300); border-radius: .5rem; padding: .45rem .7rem; font-size: .875rem; line-height: 1.5; resize: none; overflow-y: auto; max-height: min(28vh, calc(15em + .9rem + 2px)); max-height: min(28dvh, calc(15em + .9rem + 2px)); }
        .wa-compose-hint { margin: .25rem 0 0 2.6rem; font-size: .75rem; color: var(--gray-500); }
        @media (hover: none) and (pointer: coarse) { .wa-compose-hint { display: none; } }
        .wa-empty { padding: 2rem 1rem; text-align: center; color: var(--gray-500); font-size: .875rem; }
        /* No chat open (desktop): the panel shows a centred prompt instead of one line at the top of an empty box */
        .wa-empty--chat { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: .4rem; color: var(--gray-500); }
        .wa-empty--chat strong { color: var(--gray-800); font-size: 1rem; }
        .wa-empty--chat span { max-width: 18rem; }
        .wa-empty--chat .fi-icon { color: var(--gray-400); }
        .dark .wa-empty--chat strong { color: var(--gray-200); }
        .dark .wa-list, .dark .wa-chat, .dark .wa-m { background: var(--gray-900); border-color: var(--gray-700); }
        .dark .wa-msgs { background: var(--gray-950); }
        .dark .wa-m.out { background: #14532d; } .dark .wa-m.out.gw { background: #1e3a8a; }
        .dark .wa-item[aria-current="true"] { background: var(--gray-800); }
        .dark .wa-compose textarea { background: var(--gray-900); border-color: var(--gray-700); }
    </style>

    <div class="wa {{ $conversation ? 'wa--open' : '' }}" wire:poll.10s>
        <aside class="wa-list" aria-label="Daftar percakapan">
            <div class="wa-search" role="search">
                <input type="search" wire:model.live.debounce.400ms="search" placeholder="Cari nama atau nomor" aria-label="Cari nama atau nomor" autocomplete="off" enterkeyhint="search">
            </div>
            @if ($closingCount > 0 && ! $searching)
                <div class="wa-filter" role="group" aria-label="Saring chat">
                    <button type="button" class="wa-fchip" aria-pressed="{{ $activeFilter === 'all' ? 'true' : 'false' }}" wire:click="$set('filter', 'all')">Semua</button>
                    <button type="button" class="wa-fchip" aria-pressed="{{ $activeFilter === 'closing' ? 'true' : 'false' }}" wire:click="$set('filter', 'closing')" title="{{ \App\Shipping\Shipments\InboxShipping::FILTER_TOOLTIP }}">Closing ({{ $closingCount }})@if ($pickupFailedCount > 0)<span class="fail">· {{ $pickupFailedCount }} gagal jemput</span>@endif</button>
                </div>
            @endif
            @forelse ($conversations as $c)
                <button type="button" class="wa-item" wire:key="c-{{ $c->id }}" wire:click="open({{ $c->lead_id }})" aria-current="{{ $conversation?->id === $c->id ? 'true' : 'false' }}">
                    <div class="n"><span>{{ $c->lead->name }}</span>@if ($c->lead->spamReasons())<span class="wa-spam" title="{{ implode(', ', $c->lead->spamReasons()) }}">Dicurigai spam</span>@endif@if ($why = $parcelAttention[$c->lead_id] ?? null)<span class="wa-act" title="Follow-up paket berhenti: {{ $why }}">Perlu tindakan</span>@endif@if (isset($closings[$c->lead_id]) || $c->unread_count)<span class="wa-tags">@if (($closings[$c->lead_id]['kind'] ?? null) === \App\Shipping\Shipments\InboxShipping::PICKUP_FAILED)<span class="wa-fail" title="{{ \App\Shipping\Shipments\InboxShipping::PICKUP_FAILED_TOOLTIP }}" aria-label="{{ \App\Shipping\Shipments\InboxShipping::PICKUP_FAILED_TOOLTIP }}">Gagal jemput</span>@elseif (isset($closings[$c->lead_id]))<span class="wa-ok" title="{{ \App\Shipping\Shipments\InboxShipping::TOOLTIP }}" aria-label="{{ \App\Shipping\Shipments\InboxShipping::TOOLTIP }}">OK</span>@endif @if ($c->unread_count)<span class="wa-badge">{{ $c->unread_count }}</span>@endif</span>@endif</div>
                    <div class="p">{{ $c->lead->phone }} · {{ $c->last_message_at?->diffForHumans() }}</div>
                    @if ($preview = \App\WhatsApp\MessageContent::preview($c->latestMessage))<div class="p wa-last" style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap">{{ $c->latestMessage->direction === 'out' ? 'Anda: ' : '' }}{{ $preview }}</div>@endif
                    @if ($seesAll && $c->lead->owner)<div class="p">Agen: {{ $c->lead->owner->name }}</div>@endif
                    @if ($c->lead->property)<span class="wa-prod" title="Produk yang ditanyakan">{{ $c->lead->property->name }}</span>@endif
                </button>
            @empty
                @if ($searching)
                    <div class="wa-empty">Tidak ditemukan. Coba nama lain, atau nomor seperti 0812… atau 4 digit terakhir.</div>
                @else
                    <div class="wa-empty">Belum ada percakapan. Buka chat dari kartu lead, atau tunggu pesan masuk.</div>
                @endif
            @endforelse
        </aside>

        <section class="wa-chat" aria-label="Chat">
            @if ($conversation)
                @php($lead = $conversation->lead)
                {{-- Details open by default on wide screens only; the choice is kept per user and screen size. --}}
                <div class="wa-head" x-data="{
                        open: false,
                        key: 'jl.inbox.details.{{ auth()->id() }}.' + (window.matchMedia('(min-width: 1024px)').matches ? 'wide' : 'narrow'),
                        init() { let v = null; try { v = localStorage.getItem(this.key) } catch (e) {} this.open = v === null ? this.key.endsWith('wide') : v === '1' },
                        toggle() { this.open = ! this.open; try { localStorage.setItem(this.key, this.open ? '1' : '0') } catch (e) {} },
                    }">
                    <div class="wa-bar">
                        <button type="button" class="wa-back" wire:click="close" aria-label="Semua chat" title="Semua chat">
                            <x-filament::icon icon="heroicon-m-arrow-left" class="h-5 w-5" />
                        </button>
                        <button type="button" class="wa-name" x-on:click="toggle()" x-bind:aria-expanded="open ? 'true' : 'false'" aria-controls="wa-details" title="Detail lead">
                            <strong>{{ $lead->name }}</strong>
                            @if ($why = $parcelAttention[$lead->id] ?? null)
                            <div><span class="wa-act">Perlu tindakan</span> Follow-up paket berhenti: {{ $why }}. Balas pembeli dari sini untuk menghapus tanda ini.</div>
                        @elseif ($parcelFollowUp)
                            <div>Follow-up paket gagal antar aktif · terkirim {{ $parcelFollowUp->sent_count }} pesan</div>
                        @endif
                        @if ($buyerRisk && ($buyerRisk->level === \App\Shipping\Buyers\BuyerRisk::HIGH || $buyerRisk->level === \App\Shipping\Buyers\BuyerRisk::ATTENTION || $buyerRisk->area))
                            <div class="wa-risk" data-level="{{ $buyerRisk->level }}" title="Hanya untuk tim; tidak terlihat oleh pembeli dan AI">
                                @if ($buyerRisk->label())<b>Riwayat kirim: {{ $buyerRisk->label() }}</b>@if ($buyerRisk->override) (dikoreksi admin)@endif @endif
                                @foreach (array_slice($buyerRisk->reasons, 0, 3) as $reason)<span> · {{ $reason }}</span>@endforeach
                                @if ($buyerRisk->area)<span class="wa-risk-area"> · {{ $buyerRisk->area }}</span>@endif
                            </div>
                        @endif
                        @if ($lead->payment_proof_at && ! $lead->paid_at)<span class="wa-dot" title="Bukti transfer masuk, perlu dicek"></span>@endif
                            <x-filament::icon icon="heroicon-m-chevron-down" class="chev" />
                        </button>
                        @if ($lead->stage && $stageChoices)
                            {{-- Stage panel (Prompt BB): closed until the chip is pressed (or T on a keyboard); a popover on wide
                                 screens, a bottom sheet on phones. A pick runs the Pipeline's own moveLead, dialog and rules included. --}}
                            <div class="wa-stage" wire:key="stage-{{ $lead->id }}" x-data="{
                                    open: false,
                                    typing(e) { const t = e.target; return t && (t.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(t.tagName)) },
                                    modal() { return !! document.querySelector('.fi-modal.fi-modal-open') },
                                    key(e) {
                                        if (e.ctrlKey || e.metaKey || e.altKey || e.isComposing) return;
                                        if (this.open && e.key === 'Escape') { e.preventDefault(); this.open = false; this.$refs.chip.focus(); return }
                                        if (this.typing(e) || this.modal()) return;
                                        if (! this.open && (e.key === 't' || e.key === 'T')) { e.preventDefault(); this.open = true; return }
                                        if (this.open && /^[1-9]$/.test(e.key)) { e.preventDefault(); this.$refs.list.querySelector('[data-n=\'' + e.key + '\']')?.click() }
                                    },
                                    pick(lead, stage, part) { this.open = false; this.$wire.moveLead(lead, stage, part) },
                                }" x-on:keydown.window="key($event)" x-on:click.outside="open = false" x-on:jl-stage-open.window="open = true">
                                <button type="button" class="wa-chip wa-chip-btn" x-ref="chip" x-on:click="open = ! open" aria-haspopup="true" x-bind:aria-expanded="open ? 'true' : 'false'" aria-controls="wa-stage-pop" title="Tahap: {{ $lead->stage->name }}. Klik untuk pindah tahap (T)">
                                    <span class="wa-chip-t">{{ $lead->stage->name }}</span>
                                    <x-filament::icon icon="heroicon-m-chevron-down" class="wa-chip-chev" />
                                </button>
                                <div class="wa-stage-back" x-show="open" x-cloak x-on:click="open = false" aria-hidden="true"></div>
                                <div class="wa-stage-pop" id="wa-stage-pop" x-show="open" x-cloak role="menu" aria-label="Pindah tahap" x-ref="list">
                                    <div class="wa-stage-h">Pindah tahap <span class="wa-stage-k">T · 1–9</span></div>
                                    @foreach ($stageChoices as $choice)
                                        <button type="button" role="menuitem" class="wa-stage-opt" data-n="{{ $loop->iteration <= 9 ? $loop->iteration : '' }}" @if ($choice['current']) aria-current="true" disabled @endif
                                            x-on:click="pick({{ $lead->id }}, {{ $choice['stage'] }}, @js($choice['part']))">
                                            <span class="wa-stage-n">{{ $loop->iteration <= 9 ? $loop->iteration : '' }}</span>
                                            <span class="wa-stage-name">{{ $choice['name'] }}</span>
                                            @if ($choice['current'])<span class="wa-stage-now">Saat ini</span>@endif
                                        </button>
                                    @endforeach
                                </div>
                            </div>
                        @elseif ($lead->stage)<span class="wa-chip" title="Tahap: {{ $lead->stage->name }}">{{ $lead->stage->name }}</span>@endif
                        @if ($lead->auto_shipment_state === \App\Shipping\Shipments\AutoShipments::SCHEDULED)<span class="wa-print">{{ $this->cancelAutoShipmentAction }}</span>@endif
                        <span class="wa-chip-prod">{{ $this->productAction }}</span>
                        <span class="wa-more">
                            <x-filament-actions::group :actions="[$this->paymentReceivedAction, $this->sendReviewAction, $this->approveRiskAction, $this->digitalPaymentReceivedAction, $this->digitalProofRejectedAction, $this->digitalPaymentLinkAction, $this->digitalAccessResendAction, $this->createShipmentAction, $this->retryShipmentAction, $this->linkShipmentAction, $this->trackShipmentAction, $this->shipmentLabelAction, $this->cancelShipmentAction, $this->stopParcelFollowUpAction, $this->trackingAction, $this->shippingQuoteAction, $this->openLeadAction]"
                                icon="heroicon-m-ellipsis-horizontal" label="Aksi lain" tooltip="Aksi lain" color="gray" :icon-button="true" dropdown-placement="bottom-end" />
                        </span>
                    </div>
                    <div class="wa-details" id="wa-details" x-show="open" x-cloak>
                        <div>{{ $conversation->phone }}@if ($lead->stage) · {{ $lead->stage->name }}@endif @if ($aiMode) · Pembalas: {{ $aiMode->getLabel() }}@endif</div>
                        @if ($lead->ad_title || $lead->ad_id)
                            <div>Dari iklan:
                                @if ($lead->ad_url && preg_match('#^https?://#i', $lead->ad_url))<a href="{{ $lead->ad_url }}" target="_blank" rel="noopener nofollow">{{ $lead->ad_title ?: 'ID '.$lead->ad_id }}</a>@else{{ $lead->ad_title ?: 'ID '.$lead->ad_id }}@endif
                            </div>
                        @endif
                        @if (($ok = $closings[$lead->id] ?? null) && $ok['kind'] === \App\Shipping\Shipments\InboxShipping::PICKUP_FAILED)
                            <div class="wa-failline">{{ $ok['label'] }}@if ($ok['reason'])<span> · Alasan kurir: {{ $ok['reason'] }}</span>@endif</div>
                            <div class="wa-faildet">
                                @if ($ok['awb'])<span>Resi <code>{{ $ok['awb'] }}</code></span><button type="button" x-data x-on:click="navigator.clipboard?.writeText(@js($ok['awb'])); $el.textContent = 'Tersalin'" aria-label="Salin nomor resi">Salin</button>@endif
                                <a href="{{ \App\Filament\Resources\Shipments\ShipmentResource::getUrl('index', ['tab' => 'pickup_failed']) }}">Buka tab Gagal dijemput</a>
                            </div>
                        @elseif ($ok)
                            <div class="wa-okline">{{ $ok['label'] }}@if ($ok['reason'])<span> · {{ $ok['reason'] }}</span>@endif</div>
                        @endif
                        @if ($lead->payment_proof_at && ! $lead->paid_at)
                            <div><span class="wa-proof">Bukti transfer masuk, perlu dicek</span>
                                @foreach (\App\Digital\PaymentProofs::waiting($lead) as $proof)
                                    <a href="{{ route('payment.proof.file', $proof->id) }}" target="_blank" rel="noopener" style="margin-left:.4rem;font-size:.8rem;text-decoration:underline">Lihat bukti {{ $loop->iteration }}{{ $proof->isPdf() ? ' (PDF)' : '' }}</a>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </div>
                {{-- Down to the newest message when one arrives or another chat opens; any other refresh (a stage move, the poll)
                     keeps the reader where they are. --}}
                <div class="wa-msgs" x-data="{ last: null, mark() { return $el.lastElementChild?.getAttribute('wire:key') } }" x-init="last = mark(); $el.scrollTop = $el.scrollHeight"
                    x-on:livewire:updated.window="$nextTick(() => { const k = mark(); if (k !== last) { last = k; $el.scrollTop = $el.scrollHeight } })">
                    @php($reviewsOn = \App\Reviews\ReviewSettings::enabled())
                    @forelse ($conversation->messages as $m)
                        @php($reactions = array_filter((array) $m->reactions, fn ($e) => is_string($e) && $e !== ''))
                        <div wire:key="m-{{ $m->id }}" class="wa-m {{ $m->direction === 'out' ? 'out' : '' }} {{ $m->channel && ! $m->channel->isOfficial() ? 'gw' : '' }} {{ $m->status === \App\Enums\MessageStatus::Failed ? 'failed' : '' }} {{ $m->type === 'sticker' && isset($m->media['path']) ? 'sticker' : '' }} {{ $reactions ? 'has-react' : '' }}">
                            @if ($m->type === 'image')
                                @if (isset($m->media['path']))
                                    <a href="{{ route('wa.media', $m->id) }}" target="_blank" rel="noopener"><img src="{{ route('wa.media', $m->id) }}" alt="Gambar dari chat" loading="lazy" style="display:block;max-width:100%;max-height:18rem;border-radius:.5rem"></a>
                                @else
                                    <div class="b">{{ \App\WhatsApp\MessageContent::unavailable($m) }}</div>
                                @endif
                                @if (filled($m->body))<div class="b" style="margin-top:.25rem">{{ $m->body }}</div>@endif
                            @elseif ($m->type === 'audio')
                                @php($duration = \App\WhatsApp\MessageContent::duration($m))
                                <div class="wa-vn-label">{{ \App\WhatsApp\MessageContent::isVoiceNote($m) ? '🎤 Voice note' : '🎵 Audio' }}{{ $duration ? ' '.$duration : '' }}</div>
                                @if (isset($m->media['path']))
                                    <audio controls preload="none" src="{{ route('wa.media', $m->id) }}" aria-label="Putar voice note"></audio>
                                @else
                                    <div class="b">{{ \App\WhatsApp\MessageContent::unavailable($m) }}</div>
                                @endif
                                @if (filled($m->transcript))<div class="wa-transcript" title="Transkripsi otomatis">“{{ $m->transcript }}”</div>@endif
                            @elseif ($m->type === 'sticker')
                                @if (isset($m->media['path']))
                                    <img src="{{ route('wa.media', $m->id) }}" alt="Stiker" loading="lazy">
                                @else
                                    <div class="b">{{ \App\WhatsApp\MessageContent::unavailable($m) }}</div>
                                @endif
                            @elseif ($m->type === 'video')
                                @if (isset($m->media['path']))
                                    <video controls preload="metadata" playsinline src="{{ route('wa.media', $m->id) }}"></video>
                                @else
                                    <div class="b">{{ \App\WhatsApp\MessageContent::unavailable($m) }}</div>
                                @endif
                                @if (filled($m->body))<div class="b" style="margin-top:.25rem">{{ $m->body }}</div>@endif
                            @elseif ($m->type === 'location')
                                @php($place = \App\WhatsApp\MessageContent::location($m->media))
                                <div class="wa-card">
                                    <div>📍 {{ $place ? (implode(' · ', array_filter([$place['name'] ?? null, $place['address'] ?? null])) ?: (($place['live'] ?? false) ? 'Lokasi terkini' : 'Lokasi')) : ($m->body ?: 'Lokasi') }}</div>
                                    @if ($maps = \App\WhatsApp\MessageContent::mapsUrl($m))<a href="{{ $maps }}" target="_blank" rel="noopener nofollow">Buka di Google Maps</a>@endif
                                </div>
                            @elseif ($m->type === 'contacts')
                                @forelse (\App\WhatsApp\MessageContent::contacts($m->media['contacts'] ?? null) ?? [] as $card)
                                    <div class="wa-card">
                                        <div>👤 <strong>{{ $card['name'] ?? 'Kontak' }}</strong></div>
                                        @foreach ($card['phones'] as $phone)
                                            <div>{{ $phone }} <button type="button" x-data x-on:click="navigator.clipboard?.writeText(@js($phone)); $el.textContent = 'Tersalin'" style="margin-left:.35rem">Salin</button></div>
                                        @endforeach
                                    </div>
                                @empty
                                    <div class="b">[Kartu kontak]</div>
                                @endforelse
                            @elseif ($m->type === 'document' && isset($m->media['path']))
                                <a class="b" href="{{ route('wa.media', $m->id) }}" target="_blank" rel="noopener" style="display:block;font-weight:600;text-decoration:underline">&#128206; {{ $m->media['filename'] ?? 'Dokumen' }}</a>
                                @if (filled($m->body))<div class="b" style="margin-top:.25rem">{{ $m->body }}</div>@endif
                            @elseif ($m->type === 'unsupported')
                                <div class="b">[Jenis pesan ini belum bisa ditampilkan di sini. Lihat di WhatsApp HP.]</div>
                            @else
                                <div class="b">{{ $m->body ?? '['.$m->type.']' }}</div>
                            @endif
                            @if ($reactions)<span class="wa-react" title="Reaksi">@foreach ($reactions as $emoji)<span>{{ $emoji }}</span>@endforeach</span>@endif
                            <div class="meta">
                                {{ $m->sent_at?->format('d M H:i') }}
                                @if ($m->channel) · {{ $m->channel->name }}@endif
                                @if ($m->is_intro) · perkenalan @endif
                                @if ($m->origin === 'welcome' && ! $m->is_intro) · Sambutan otomatis @elseif ($m->origin === 'shipping') · Status kiriman @endif
                                @if ($m->from_phone) · dari WhatsApp HP @endif
                                @if ($m->is_paid) · berbayar @endif
                                @if ($m->direction === 'out') · {{ $m->status->value }}@endif
                                @if ($m->error) · {{ $m->error }}@endif
                                @if ($reviewsOn && $m->direction === 'in' && in_array($m->type, ['text', 'image', 'video'], true)) · <button type="button" class="wa-make-review" wire:click="mountAction('makeReview', { message: {{ $m->id }} })" title="Jadikan review pelanggan">Jadikan review</button>@endif
                            </div>
                        </div>
                    @empty
                        <div class="wa-empty">Belum ada pesan.</div>
                    @endforelse
                </div>
                @if ($aiDraft)
                    <div class="ai-draft" style="margin:.5rem .7rem;padding:.6rem .75rem;border:1px solid #fecaca;background:#fef2f2;border-radius:.6rem;font-size:.85rem">
                        @if ($aiDraft->status === \App\Models\AiDraft::HANDOFF)
                            <strong>AI menyerahkan chat ini ke Anda.</strong> {{ $aiDraft->reason }}.
                            <button type="button" wire:click="discardAiDraft({{ $aiDraft->id }})" style="margin-left:.5rem;text-decoration:underline">Tutup</button>
                        @else
                            <strong>Saran balasan AI</strong>
                            @if ($aiDraft->reason) <span style="color:#6b7280">({{ $aiDraft->reason }})</span> @endif
                            @if ($usedAiDraft === $aiDraft->id)
                                <span style="color:#6b7280">sudah dimasukkan ke kolom pesan, silakan ubah lalu kirim.</span>
                            @else
                                <div class="ai-draft-body">{{ $aiDraft->body }}</div>
                            @endif
                            @foreach ($aiDraft->actions ?? [] as $action)
                                @if (($action['type'] ?? null) === 'order' && ! ($action['applied'] ?? false))
                                    <div style="margin:.25rem 0;font-size:.8rem;color:#6b7280">Bila dikirim, pesanan ikut dicatat di lead ({{ $action['result']['kurir'] ?? '' }}, ongkir {{ $action['result']['ongkir_teks'] ?? '' }}{{ isset($action['result']['total_teks']) ? ', total '.$action['result']['total_teks'] : '' }}) dan lead pindah ke Menunggu pembayaran.</div>
                                @endif
                            @endforeach
                            @foreach ($aiDraft->actions ?? [] as $action)
                                @if (($action['type'] ?? null) === 'product' && ! ($action['applied'] ?? false))
                                    <div style="margin:.25rem 0;font-size:.8rem;color:#6b7280">Bila dikirim, produk lead diganti ke {{ implode(', ', $action['names'] ?? []) }}.</div>
                                @endif
                                @if (($action['type'] ?? null) === 'survey' && ! ($action['applied'] ?? false))
                                    <div style="margin:.25rem 0;font-size:.8rem;color:#6b7280">Bila dikirim, survei dijadwalkan {{ \Carbon\CarbonImmutable::parse($action['survey_at'])->timezone((app(\App\Support\CurrentTenant::class)->get()?->timezone ?: config('app.timezone')))->locale('id')->translatedFormat('l, j F Y H.i') }} di {{ $action['survey_location'] ?? '' }}.</div>
                                @endif
                                @if (($action['type'] ?? null) === 'needs' && ! ($action['applied'] ?? false))
                                    <div style="margin:.25rem 0;font-size:.8rem;color:#6b7280">Bila dikirim, kebutuhan klien dicatat di lead ({{ implode(', ', array_keys($action['changes'] ?? [])) }}).</div>
                                @endif
                            @endforeach
                            @if ($aiDraft->suggestedAssets()->isNotEmpty())
                                <div style="margin:.25rem 0;font-size:.8rem;color:#6b7280">Ikut terkirim: {{ $aiDraft->suggestedAssets()->pluck('title')->implode(', ') }}</div>
                            @endif
                            @if ($usedAiDraft !== $aiDraft->id)
                                <button type="button" wire:click="useAiDraft({{ $aiDraft->id }})" style="font-weight:600;color:#b91c1c">Pakai saran ini</button>
                            @endif
                            <button type="button" wire:click="discardAiDraft({{ $aiDraft->id }})" style="margin-left:.75rem;color:#6b7280">Buang</button>
                        @endif
                    </div>
                @endif
                @if ($aiPausedUntil && $conversation->lead)
                    <div class="wa-paused" title="AI dijeda di chat ini sampai {{ $aiPausedUntil->format('H:i:s') }} karena Anda sedang membalas. Setelah itu AI aktif lagi sendiri.">AI dijeda sampai {{ $aiPausedUntil->format('H:i') }} karena Anda sedang membalas</div>
                @endif
                @if ($routeLine = $decision->summary())
                    @if ($decision->needsAttention())
                        <details class="wa-route warn">
                            <summary>{{ $routeLine }}</summary>
                            <p><b>{{ $decision->title }}.</b> {{ $decision->note }}</p>
                        </details>
                    @else
                        <div class="wa-route" title="{{ $decision->title }}. {{ $decision->note }}">{{ $routeLine }}</div>
                    @endif
                @endif
                <div class="wa-compose">
                    {{-- Quick actions (Prompt BB): the ones used most, as small buttons by the reply box. The same actions as
                         "Aksi lain" (that menu stays); each shows only where it already would. --}}
                    <div class="wa-quick" aria-label="Aksi cepat">
                        @if ($lead?->stage && $stageChoices)
                            <button type="button" class="wa-quick-stage" x-data x-on:click="setTimeout(() => $dispatch('jl-stage-open'))" title="Pindah tahap (T)">
                                <x-filament::icon icon="heroicon-m-arrows-right-left" class="h-4 w-4" /> Tahap
                            </button>
                        @endif
                        @foreach ([$this->shippingQuoteAction, $this->trackShipmentAction, $this->createShipmentAction] as $quick)
                            @if ($quick->isVisible()){{ $quick }}@endif
                        @endforeach
                    </div>
                    @if ($decision->isPaid())
                        {{ $this->sendPaidTemplateAction }}
                    @elseif ($decision->canSend())
                        {{-- Enter is a new line; only the send button or Ctrl/Cmd+Enter sends. wire:ignore.self keeps the height
                             grow() set when the page polls; the text itself still follows $wire.draft. --}}
                        <div class="wa-compose-row">
                            <span class="wa-compose-btn">{{ $this->sendAttachmentAction }}</span>
                            <textarea rows="3" wire:model.live.debounce.1500ms="draft" wire:ignore.self placeholder="Tulis pesan" aria-label="Pesan" enterkeyhint="enter"
                                x-data="{ grow() { $el.style.height = 'auto'; $el.style.height = ($el.scrollHeight + $el.offsetHeight - $el.clientHeight) + 'px' } }"
                                x-init="$nextTick(() => grow())" x-effect="$wire.draft; $nextTick(() => grow())" x-on:input="grow()"
                                x-on:keydown.ctrl.enter.prevent="$wire.send()"
                                x-on:keydown.meta.enter.prevent="$wire.send()"></textarea>
                            <span class="wa-compose-btn">
                                <x-filament::icon-button :icon="\Filament\Support\Icons\Heroicon::PaperAirplane" size="lg" label="Kirim" tooltip="Kirim"
                                    wire:click="send" wire:loading.attr="disabled" wire:target="send" />
                            </span>
                        </div>
                        <p class="wa-compose-hint" x-data x-text="/Mac|iP(hone|ad)/.test(navigator.platform) ? 'Cmd+Enter untuk kirim' : 'Ctrl+Enter untuk kirim'">Ctrl+Enter untuk kirim</p>
                    @else
                        <span class="wa-empty" style="padding:.3rem">Hubungkan nomor di Pengaturan & Alat > Koneksi WhatsApp.</span>
                    @endif
                </div>
            @else
                <div class="wa-empty wa-empty--chat">
                    <x-filament::icon icon="heroicon-o-chat-bubble-left-right" class="h-10 w-10" />
                    <strong>Pilih percakapan</strong>
                    <span>Klik salah satu chat di daftar kiri untuk membaca dan membalasnya di sini.</span>
                </div>
            @endif
        </section>
    </div>

    <x-filament-actions::modals />
</x-filament-panels::page>
