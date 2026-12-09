@extends('store.layout', ['noindex' => true])
@section('content')
    <div class="acc">
        <h1 style="margin:4px 0 0">Pesanan saya</h1>
        @include('store.account.nav', ['on' => 'pesanan'])
        @forelse ($orders as $row)
            @php $o = $row['order']; @endphp
            <div class="box">
                <div class="row" style="justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:6px">
                    <div><strong>{{ $o->number }}</strong><br><span class="muted" style="font-size:13px">{{ $o->created_at->timezone(config('app.timezone'))->translatedFormat('j M Y, H:i') }}</span></div>
                    <span class="pill {{ $row['tone'] }}">{{ $row['status'] }}</span>
                </div>
                <p style="margin:10px 0 0;font-size:14px">
                    @foreach ((array) $o->items as $l){{ $l['name'] }}{{ filled($l['variant'] ?? null) ? ' ('.$l['variant'].')' : '' }} × {{ $l['quantity'] }}@if (! $loop->last), @endif @endforeach
                </p>
                <p style="margin:6px 0 0;font-size:14px"><span class="muted">Total</span> <strong>{{ $rupiah($o->total) }}</strong> · {{ $o->payment_type === 'cod' ? 'COD' : 'Transfer' }}</p>
                @if ($row['awb'])
                    <p style="margin:6px 0 0;font-size:14px"><span class="muted">Resi {{ $row['courier'] }}</span> <strong style="user-select:all">{{ $row['awb'] }}</strong></p>
                @endif
            </div>
        @empty
            <div class="box empty">
                <h2>Belum ada pesanan</h2>
                <p class="muted">Pesanan yang dibuat dengan nomor WhatsApp ini akan tampil di sini.</p>
                <a class="btn" href="/produk">Mulai belanja</a>
            </div>
        @endforelse
        <p class="muted" style="font-size:12.5px;text-align:center;margin:0">Hanya pesanan toko online dengan nomor WhatsApp akun ini. Ada pertanyaan? Chat kami lewat WhatsApp.</p>
    </div>
@endsection
