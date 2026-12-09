{{--
    The checkout's address parts (App\Store\CheckoutForm), shared by the checkout and the saved addresses of an account
    (Prompt AX). Each input has a name (alamat[part], for a plain form post) and data-part / data-region (for the
    checkout's script). Region dropdowns are filled by TokoAlamat (store.partials.address-script). $errs: server errors.
--}}
@php
    $errs = $errs ?? [];
    $parts = \App\LeadForms\FormFields::addressParts($address);
    $label = fn ($p) => \App\LeadForms\FormFields::partLabel($address, $p);
    $hint = fn ($p) => \App\LeadForms\FormFields::partPlaceholder($address, $p);
    $err = fn ($k) => $errs['f.alamat.'.$k][0] ?? '';
@endphp
@if ($regions)
    @foreach (['provinsi', 'kota', 'kecamatan', 'kelurahan'] as $level)
        <label class="l" for="a-{{ $level }}">{{ $label($level) }}</label>
        <select class="f {{ $err($level) ? 'bad' : '' }}" id="a-{{ $level }}" name="alamat[{{ $level }}]" data-region="{{ $level }}" @disabled($level !== 'provinsi')><option value="">Pilih {{ mb_strtolower($label($level)) }}</option></select>
        <div class="err" data-err="f.alamat.{{ $level }}">{{ $err($level) }}</div>
    @endforeach
    <div data-postal hidden><label class="l" for="a-kode_pos">Kode pos</label><input class="f" id="a-kode_pos" name="alamat[kode_pos]" data-part="kode_pos" inputmode="numeric" maxlength="5">
        <div class="err" data-err="f.alamat.kode_pos">{{ $err('kode_pos') }}</div></div>
@else
    @foreach (['provinsi', 'kota', 'kecamatan', 'kelurahan', 'kode_pos'] as $level)
        <label class="l" for="a-{{ $level }}">{{ $label($level) }}</label>
        <input class="f {{ $err($level) ? 'bad' : '' }}" id="a-{{ $level }}" name="alamat[{{ $level }}]" data-part="{{ $level }}" maxlength="100" @if ($level === 'kode_pos') inputmode="numeric" @endif>
        <div class="err" data-err="f.alamat.{{ $level }}">{{ $err($level) }}</div>
    @endforeach
@endif
@foreach (['street', 'rt_rw', 'dusun', 'landmark'] as $part)
    @if (in_array($part, $parts, true))
        <label class="l" for="a-{{ $part }}">{{ $label($part) }}{{ in_array($part, ['dusun', 'landmark'], true) ? ' (bila ada)' : '' }}</label>
        <input class="f {{ $err($part) ? 'bad' : '' }}" id="a-{{ $part }}" name="alamat[{{ $part }}]" data-part="{{ $part }}" maxlength="200" placeholder="{{ $hint($part) }}" @if ($part === 'street') autocomplete="address-line1" @endif>
        <div class="err" data-err="f.alamat.{{ $part }}">{{ $err($part) }}</div>
    @endif
@endforeach
<div class="muted" style="font-size:12px;margin-top:4px">Alamat tanpa RT/RW perlu nomor rumah atau patokan.</div>
<div class="err" data-err="f.alamat">{{ $errs['f.alamat'][0] ?? '' }}</div>
