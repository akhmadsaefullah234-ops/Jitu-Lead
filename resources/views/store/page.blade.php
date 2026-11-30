@extends('store.layout')
@section('content')
    <h1>{{ $page['title'] }}</h1>
    <div class="box rich">{!! $page['html'] !!}</div>
    @if ($key === 'kontak' && $brand->whatsapp() !== '')
        <p><a class="btn wa" href="https://wa.me/{{ $brand->whatsapp() }}" rel="noopener">Chat WhatsApp {{ $brand->brand() }}</a></p>
    @endif
@endsection
