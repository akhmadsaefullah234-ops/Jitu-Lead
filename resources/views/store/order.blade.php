@extends('store.layout', ['noindex' => true])
@section('content')
    @php
        $cod = $order->payment_type === 'cod';
        $wa = $brand->whatsapp();
        $amount = $order->payment_amount ?: $order->total;
    @endphp
    <div class="box" style="max-width:640px;margin:0 auto">
        <p class="muted" style="margin:0">Nomor pesanan</p>
        <h1 style="margin:0 0 8px">{{ $order->number }}</h1>
        @if ($order->status === \App\Models\StoreOrder::CANCELLED)
            <p class="err">Pesanan ini dibatalkan. Hubungi kami lewat WhatsApp bila ada pertanyaan.</p>
        @elseif ($order->status === \App\Models\StoreOrder::COD_CHECK)
            <p><strong>Satu langkah lagi:</strong> kami kirim pesan konfirmasi ke WhatsApp Anda. Balas <strong>OK</strong> agar pesanan COD diproses dan dikirim.</p>
        @elseif ($order->status === \App\Models\StoreOrder::REVIEW)
            <p>Terima kasih! Pesanan diterima. Tim kami akan menghubungi lewat WhatsApp untuk konfirmasi.</p>
        @elseif ($cod)
            <p>Terima kasih! Pesanan COD Anda diproses. Bayar saat paket diterima.</p>
        @else
            <p>Terima kasih! Selesaikan pembayaran agar pesanan diproses.</p>
        @endif

        <table style="width:100%;border-collapse:collapse;font-size:14px;margin:12px 0">
            @foreach ((array) $order->items as $l)
                <tr><td style="padding:6px 0;border-bottom:1px solid var(--line)">{{ $l['name'] }}{{ filled($l['variant'] ?? null) ? ' ('.$l['variant'].')' : '' }} × {{ $l['quantity'] }}</td><td style="text-align:right;border-bottom:1px solid var(--line)">{{ $rupiah($l['line_total']) }}</td></tr>
            @endforeach
            <tr><td style="padding:6px 0">Ongkir {{ $order->courier }}</td><td style="text-align:right">{{ $order->shipping_cost ? $rupiah($order->shipping_cost) : 'Gratis' }}</td></tr>
            @if ($order->affiliate_discount > 0)
                <tr><td style="padding:6px 0">Potongan afiliasi</td><td style="text-align:right">-{{ $rupiah($order->affiliate_discount) }}</td></tr>
            @endif
            <tr><td style="padding:6px 0"><strong>Total</strong></td><td style="text-align:right"><strong>{{ $rupiah($order->total) }}</strong></td></tr>
        </table>

        @if (! $cod && $order->status === \App\Models\StoreOrder::RECORDED && $accounts !== [])
            <div class="box" style="background:#f8fafc">
                <p style="margin:0">Transfer tepat sebesar</p>
                <p style="font-size:26px;font-weight:800;margin:0;color:var(--a)">{{ $rupiah($amount) }}</p>
                @if ($order->unique_code)<p class="muted" style="margin:0 0 8px;font-size:13px">Termasuk kode unik {{ $order->unique_code }} agar pembayaran mudah dicocokkan.</p>@endif
                @foreach ($accounts as $a)
                    <p style="margin:8px 0 0"><strong>{{ $a['bank'] }}</strong> {{ $a['number'] }}<br><span class="muted">a.n. {{ $a['holder'] }}</span></p>
                @endforeach
                <p class="muted" style="font-size:13px">Instruksi yang sama juga dikirim ke WhatsApp Anda. Kirim bukti transfer di chat WhatsApp.</p>
            </div>
        @elseif (! $cod && $order->status === \App\Models\StoreOrder::RECORDED)
            <p>Rekening pembayaran kami kirim lewat WhatsApp.</p>
        @endif

        @if ($wa !== '')
            <p style="margin-top:16px"><a class="btn wa block" href="https://wa.me/{{ $wa }}?text={{ rawurlencode($waText) }}" rel="noopener">{{ $order->status === \App\Models\StoreOrder::COD_CHECK ? 'Konfirmasi lewat WhatsApp' : 'Chat WhatsApp' }}</a></p>
        @endif
        {{-- Prompt AX: offered only in the tab that just placed the order (the details wait in sessionStorage), never required. --}}
        @if ($signedIn || $canSignIn)
            <div class="box" data-keep hidden style="background:#f8fafc;margin-top:16px;border:1px solid var(--line);box-shadow:none">
                <h2 style="font-size:16px;margin-bottom:4px">{{ $signedIn ? 'Simpan alamat ini ke akun Anda?' : 'Simpan data saya' }}</h2>
                <p class="muted" style="font-size:13.5px;margin:0 0 10px">{{ $signedIn ? 'Checkout berikutnya terisi otomatis.' : 'Simpan nama dan alamat agar checkout berikutnya terisi otomatis, dan lihat status pesanan di "Pesanan saya". Masuk dengan kode WhatsApp, tanpa kata sandi.' }}</p>
                <div class="row" style="flex-wrap:wrap;gap:8px">
                    <a class="btn" href="{{ $signedIn ? '/akun/alamat/baru?simpan=1' : '/masuk?lanjut=simpan' }}">{{ $signedIn ? 'Simpan alamat' : 'Simpan data saya' }}</a>
                    <button class="btn line" type="button" data-keep-no>Tidak, terima kasih</button>
                </div>
            </div>
        @endif
        <p style="text-align:center"><a href="/produk">Lanjut belanja</a></p>
    </div>
@endsection
@push('scripts')
<script>
(function () {
    var box = document.querySelector('[data-keep]'), kept = null;
    try { kept = sessionStorage.getItem('toko_simpan'); } catch (e) {}
    if (!box || !kept) return;
    box.hidden = false;
    box.querySelector('[data-keep-no]').addEventListener('click', function () { try { sessionStorage.removeItem('toko_simpan'); } catch (e) {} box.hidden = true; });
})();
</script>
@endpush
