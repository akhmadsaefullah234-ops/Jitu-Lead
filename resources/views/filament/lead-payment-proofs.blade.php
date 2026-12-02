@php($lead = $getRecord())
@if ($lead)
    <div style="display:flex;flex-wrap:wrap;gap:.75rem">
        @foreach (\App\Digital\PaymentProofs::all($lead) as $proof)
            @php($url = route('payment.proof.file', $proof->id))
            <div style="display:grid;gap:.25rem;width:11rem;font-size:.75rem;color:var(--gray-600);{{ $proof->rejected_at ? 'opacity:.55' : '' }}">
                <a href="{{ $url }}" target="_blank" rel="noopener">
                    @if ($proof->isPdf())
                        <iframe src="{{ $url }}" title="Bukti transfer PDF" loading="lazy" style="width:11rem;height:13rem;border:1px solid var(--gray-200);border-radius:.5rem;pointer-events:none"></iframe>
                    @else
                        <img src="{{ $url }}" alt="Bukti transfer" loading="lazy" style="width:11rem;height:13rem;object-fit:cover;border-radius:.5rem;border:1px solid var(--gray-200)">
                    @endif
                </a>
                <span>{{ $proof->created_at->timezone(app(\App\Support\CurrentTenant::class)->get()?->timezone ?: config('app.timezone'))->format('d/m H.i') }} · {{ $proof->isPdf() ? 'PDF' : 'Foto' }} · {{ $proof->rejected_at ? 'belum sesuai' : 'menunggu dicek' }}</span>
                <a href="{{ $url }}" target="_blank" rel="noopener" style="text-decoration:underline">Buka</a>
                @if (filled($proof->note))<span style="overflow-wrap:anywhere">Catatan pembeli: {{ $proof->note }}</span>@endif
            </div>
        @endforeach
    </div>
@endif
