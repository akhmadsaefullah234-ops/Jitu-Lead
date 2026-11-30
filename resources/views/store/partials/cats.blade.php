@if ($categories->isNotEmpty())
    <nav class="cats"><div class="wrap">
        <a href="/produk" class="{{ empty($category) && empty($q) && ($active ?? '') === 'all' ? 'on' : '' }}">Semua</a>
        @foreach ($categories as $c)<a href="/kategori/{{ $c['slug'] }}" class="{{ ($category['slug'] ?? null) === $c['slug'] ? 'on' : '' }}">{{ $c['name'] }}</a>@endforeach
    </div></nav>
@endif
