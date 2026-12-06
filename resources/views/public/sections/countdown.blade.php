@if (($p['mode'] ?? 'date') === 'visit')
    @php
        // Each visitor gets a timer of their own: the browser remembers when they first came (landing-js), nothing is sent to the server.
        $hours = (int) ($p['hours'] ?? 24);
        $hours = $hours >= 1 && $hours <= 168 ? $hours : 24;
        $cdKey = preg_replace('/[^a-z0-9]/i', '', (string) ($p['key'] ?? '')) ?: 's'.($loop->iteration ?? 1);
        $ended = filled($p['ended_text'] ?? null) ? $p['ended_text'] : \App\LandingPages\Sections::COUNTDOWN_ENDED['visit'];
    @endphp
    <section class="{{ $cls }}"><div class="wrap">
        @if (filled($p['heading'] ?? null))<h2>{{ $p['heading'] }}</h2>@endif
        <div class="count" data-visit-hours="{{ $hours }}" data-visit-key="{{ ($preview ?? false) ? '' : 'jl_cd_'.$page->getKey().'_'.$cdKey }}" data-ended="{{ $ended }}">
            @if ($hours > 24)<div><b data-u="d">-</b>hari</div>@endif<div><b data-u="h">-</b>jam</div><div><b data-u="m">-</b>menit</div><div><b data-u="s">-</b>detik</div>
        </div>
        <noscript><p>Harga promo berlaku {{ $hours }} jam sejak Anda membuka halaman ini</p></noscript>
    </div></section>
@else
@php($end = filled($p['ends_at'] ?? null) ? \Illuminate\Support\Carbon::parse($p['ends_at'], 'Asia/Jakarta') : null)
@if ($end)
    <section class="{{ $cls }}"><div class="wrap">
        @if (filled($p['heading'] ?? null))<h2>{{ $p['heading'] }}</h2>@endif
        @if ($end->isPast())
            <p>{{ $p['ended_text'] ?? 'Promo telah berakhir.' }}</p>
        @else
            <div class="count" data-count="{{ $end->toIso8601String() }}" data-ended="{{ $p['ended_text'] ?? 'Promo telah berakhir.' }}">
                <div><b data-u="d">-</b>hari</div><div><b data-u="h">-</b>jam</div><div><b data-u="m">-</b>menit</div><div><b data-u="s">-</b>detik</div>
            </div>
            <noscript><p>Berakhir {{ $end->translatedFormat('j F Y H:i') }} WIB</p></noscript>
        @endif
    </div></section>
@endif
@endif
