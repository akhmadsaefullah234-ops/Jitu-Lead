@extends('store.layout')
@section('content')
    @php $name = $brand->brand().' Partner'; @endphp
    <h1>Syarat program afiliasi {{ $name }}</h1>
    <div class="box rich">
        <p><strong>Gratis dan sukarela.</strong> Tidak ada biaya pendaftaran dan tidak ada kewajiban membeli. Satu nomor WhatsApp untuk satu akun afiliasi.</p>
        <p><strong>Komisi.</strong> Komisi dihitung per paket produk program yang <em>diterima</em> pembeli dari pesanan lewat tautan Anda. Nilainya mengikuti pengaturan saat pesanan dibuat. Komisi berstatus menunggu sampai paket diterima dan lewat {{ $settings->holdDays() }} hari tanpa retur, lalu sah. Pesanan batal, paket gagal antar, dan retur tidak mendapat komisi. Tambahan tingkat dan bonus dicatat terpisah.</p>
        <p><strong>Atribusi.</strong> Tautan afiliasi terakhir yang dibuka pembeli dalam {{ \App\Store\Affiliates\ProgramSettings::attributionDays() }} hari yang dihitung. Cookie atribusi hanya dipasang saat tautan afiliasi dibuka dan berlaku {{ \App\Store\Affiliates\ProgramSettings::attributionDays() }} hari.</p>
        <p><strong>Pembayaran.</strong> Dibayar manual oleh {{ $brand->brand() }} tiap {{ $settings->payoutDay() }} ke rekening atau e-wallet yang Anda daftarkan, untuk komisi sah minimal {{ $rupiah($settings->minPayout()) }}. Sisanya terbawa ke minggu berikutnya. Pastikan nama pemilik rekening benar.</p>
        <p><strong>Dilarang.</strong> Merujuk diri sendiri (nomor, alamat, atau perangkat yang sama), membuat iklan atas nama merek atau berpura-pura sebagai toko resmi, memakai nama merek {{ $brand->brand() }} sebagai kata kunci iklan berbayar, spam, dan klaim palsu tentang produk. Pelanggaran membuat komisi terkait gugur dan akun ditangguhkan.</p>
        <p><strong>Data.</strong> Kami menyimpan nomor WhatsApp akun Anda, nama panggilan, kanal utama, dan rekening pembayaran. Rekening disimpan terenkripsi dan hanya dilihat admin {{ $brand->brand() }} untuk membayar komisi. Peringkat hanya menampilkan nama panggilan dan jumlah paket. Anda tidak pernah melihat nama, nomor, atau alamat pembeli.</p>
        <p><strong>Berhenti.</strong> Anda bisa berhenti kapan saja dari dasbor afiliasi. Tautan Anda berhenti dihitung; komisi yang sudah sah tetap dibayar. {{ $brand->brand() }} dapat mengubah angka program untuk pesanan berikutnya; komisi pesanan yang sudah dibuat tidak berubah.</p>
    </div>
    <p><a class="btn" href="/afiliasi">Kembali ke program afiliasi</a></p>
@endsection
