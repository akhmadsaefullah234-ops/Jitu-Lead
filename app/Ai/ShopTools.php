<?php

namespace App\Ai;

use App\Leads\AddressCheck;
use App\Models\Lead;
use App\Models\Property;
use App\Models\Tenant;
use App\Payments\PaymentInstructions;
use App\Shipping\CourierChoice;
use App\Shipping\Shipping;
use App\Shipping\ShippingQuote;
use App\Shipping\ShippingSettings;

/**
 * The tools a shop's AI assistant may call: cek_ongkir prices a parcel and catat_pesanan records a confirmed
 * order. Both go through App\Shipping\Shipping, so the AI never prices anything itself. catat_pesanan is only
 * collected here; the caller applies it once the answer is really sent (App\Actions\RecordOrder).
 */
class ShopTools
{
    public const CHECK = 'cek_ongkir';

    public const RECORD = 'catat_pesanan';

    public const PAYMENTS = ['transfer', 'cod'];

    /**
     * Told with a transfer order of a shop that filled in its bank accounts (Pengaturan > Pembayaran): the system
     * sends the amount, the account and the deadline itself, so the AI never writes an account number.
     */
    public const SYSTEM_SENDS_NOTE = 'Pesanan dicatat, bayar transfer. Rekening tujuan, nominal transfer (bisa termasuk kode unik) dan batas bayar DIKIRIM OTOMATIS oleh sistem '
        .'di pesan berikutnya. Konfirmasi singkat bahwa pesanan dicatat dan sebut total dari hasil ini, lalu katakan instruksi pembayaran dikirim di pesan berikut. '
        .'Jangan menulis nomor rekening, nama bank, atau kode unik sendiri. Jangan menyatakan pembayaran diterima.';

    /** The rule in the shop prompt for the same shops. */
    public const SYSTEM_SENDS_RULE = 'REKENING: nomor rekening dan instruksi bayar transfer dikirim otomatis oleh sistem setelah pesanan transfer dikonfirmasi ('.self::RECORD.' status konfirmasi). '
        .'Jangan pernah menulis nomor rekening atau nama bank sendiri, walau ada di PENGETAHUAN; bila pembeli menanyakan rekening sebelum pesanan dikonfirmasi, katakan rekening dikirim setelah pesanan dikonfirmasi.';

    /** How many catalogue products the model is shown. */
    public const MAX_PRODUCTS = 60;

    /** Words that mean the answer talks about shipping cost. */
    private const SHIPPING_WORDS = '/ongkir|ongkos\s*kirim|biaya\s*(kirim|pengiriman)|tarif\s*(kirim|pengiriman)|total\s*(bayar|pembayaran)?/iu';

    /** @var list<array{name: string, input: array, result: array}> */
    private array $orders = [];

    /** "Konfirmasi ulang sebelum closing COD" is on (App\Ai\CodCheck): a COD order is held for the system's check. */
    private bool $holdsCod = false;

    /** A COD check already waits for its OK: a changed draft order gets a new check too. */
    private bool $codWaiting = false;

    /** @var list<array> the COD orders held in this answer, for the system's check (catat_pesanan input) */
    private array $checks = [];

    /** The buyer's last message only acknowledges ("siap", "ok", "terima kasih"): never a change to a closed order. */
    private bool $ack = false;

    /** Why a catat_pesanan of this answer asked to change a closed order (App\Ai\ClosedOrder): CS takes the chat. */
    private ?string $closedChange = null;

    /** What the buyer wrote in this chat, when known: a courier is priced only when the buyer asked for it. */
    private ?string $buyerText = null;

    /** @param  ?Lead  $lead  the chat's lead: a check for its own city uses its postal code and kelurahan */
    public function __construct(private Tenant $tenant, private ?Lead $lead = null) {}

    public static function for(Tenant $tenant, ?Lead $lead = null): ?self
    {
        return Shipping::available($tenant) ? new self($tenant, $lead) : null;
    }

    /** The buyer's messages so far. A cek_ongkir for another courier is then priced only when the buyer named one or asked for others. */
    public function buyerSaid(string $text): void
    {
        $this->buyerText = $text;
    }

    /**
     * Turns the COD check on for this chat (App\Ai\CodCheck): catat_pesanan never records a COD order then, it holds it
     * for the system's check; only the buyer's OK to that check records it (run with $checked).
     */
    public function holdCod(bool $waiting = false): void
    {
        $this->holdsCod = true;
        $this->codWaiting = $waiting;
    }

    /** The buyer's last message is only an acknowledgement. */
    public function buyerAcknowledges(bool $ack = true): void
    {
        $this->ack = $ack;
    }

    /** Set when this answer's catat_pesanan wanted to change or cancel an order that is already closed. */
    public function closedChange(): ?string
    {
        return $this->closedChange;
    }

    /** @return list<array> the COD orders held in this answer, newest last */
    public function checks(): array
    {
        return $this->checks;
    }

    /** @return list<array{name: string, description: string, input_schema: array}> */
    public function definitions(): array
    {
        $items = [
            'type' => 'array',
            'description' => 'Produk yang dipesan.',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'product_id' => ['type' => 'integer', 'description' => 'Id produk dari daftar PRODUK.'],
                    'produk' => ['type' => 'string', 'description' => 'Nama produk bila id tidak diketahui.'],
                    'varian' => ['type' => 'string', 'description' => 'Ukuran atau varian, mis. L, Hitam.'],
                    'jumlah' => ['type' => 'integer', 'minimum' => 1],
                ],
                'required' => ['jumlah'],
            ],
        ];
        $destination = [
            'kota' => ['type' => 'string', 'description' => 'Kota atau kabupaten tujuan, mis. Kab. Bekasi.'],
            'provinsi' => ['type' => 'string', 'description' => 'Provinsi tujuan bila diketahui.'],
            'kecamatan' => ['type' => 'string', 'description' => 'Kecamatan tujuan bila diketahui.'],
            'kelurahan' => ['type' => 'string', 'description' => 'Kelurahan/desa tujuan bila diketahui.'],
            'kode_pos' => ['type' => 'string', 'description' => 'Kode pos tujuan bila diketahui.'],
        ];
        $primary = ShippingSettings::of($this->tenant)->primaryCourier();

        return [
            [
                'name' => self::CHECK,
                'description' => 'Hitung ongkir toko untuk produk dan tujuan tertentu, dengan kurir utama toko ('.$primary.') kecuali pembeli meminta kurir lain. '
                    .'Mengembalikan ongkir, estimasi, dan total, atau status tujuan_belum_jelas / perlu_konfirmasi_admin. Satu-satunya sumber angka ongkir dan total.',
                'input_schema' => ['type' => 'object', 'properties' => ['items' => $items] + $destination + [
                    'kurir' => ['type' => 'string', 'description' => 'Isi HANYA bila pembeli sendiri menyebut ekspedisi tertentu (mis. SiCepat, J&T) atau bertanya kurir lain (isi "'.CourierChoice::ALL.'"). '
                        .'Kosongkan untuk kurir utama toko.'],
                ], 'required' => ['items', 'kota']],
            ],
            [
                'name' => self::RECORD,
                'description' => 'Catat pesanan ke data lead. status "draft": data pesanan sudah lengkap (nama, alamat dengan RT/RW, atau nomor rumah/patokan bila tanpa RT/RW, '
                    .'produk, warna/varian, jumlah) tapi pembeli belum konfirmasi; lead pindah ke Order masuk. status "konfirmasi": pembeli sudah memastikan pesanan '
                    .'dan cara bayar; ongkir dan total dihitung ulang oleh sistem, lalu lead pindah ke Menunggu pembayaran (transfer) atau Dikemas & dikirim (cod).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => ['items' => $items] + $destination + [
                        'status' => ['type' => 'string', 'enum' => ['draft', 'konfirmasi'], 'description' => 'draft bila belum dikonfirmasi pembeli, konfirmasi bila sudah.'],
                        'nama' => ['type' => 'string', 'description' => 'Nama penerima.'],
                        'alamat' => ['type' => 'string', 'description' => 'Alamat kirim lengkap: nama jalan, nomor rumah atau patokan, RT/RW (atau dusun), kelurahan.'],
                        'kurir' => ['type' => 'string', 'description' => 'Kurir yang diminta pembeli, persis seperti di hasil cek_ongkir. Kosongkan bila pembeli tidak menyebut kurir: kurir utama toko ('.$primary.') dipakai.'],
                        'pembayaran' => ['type' => 'string', 'enum' => self::PAYMENTS, 'description' => 'Cara bayar yang dipilih pembeli: transfer atau cod (bayar di tempat). Bawaan transfer.'],
                        'pesanan_baru' => ['type' => 'boolean', 'description' => 'true HANYA bila pembeli yang pesanannya sudah tercatat/dikirim jelas memesan lagi (format order baru, tambahan unit di luar pesanan sebelumnya, '
                            .'atau pesan lagi setelah pesanan selesai/batal). Bukan untuk mengubah pesanan yang sudah ada.'],
                    ],
                    'required' => ['items', 'kota', 'alamat', 'status'],
                ],
            ],
        ];
    }

    /**
     * Runs one tool call. catat_pesanan is checked (priced again, courier and address present) but not written
     * yet: it is kept in orders() for the caller. With the COD check on, a COD order is not even kept: it is held in
     * checks() for the system's check, unless $checked (the buyer's OK to that check). Must run inside the tenant.
     */
    public function run(string $name, array $input, bool $checked = false): array
    {
        $courier = filled($input['kurir'] ?? null) ? trim((string) $input['kurir']) : null;

        // Another courier is priced only when the buyer asked for one; the AI never offers a choice on its own.
        if ($name === self::CHECK && $courier !== null && $this->buyerText !== null && CourierChoice::fromText($this->buyerText) === null) {
            $courier = null;
        }

        $place = LeadQuote::exactPlace($this->lead, $input['kota'] ?? null);
        $quote = Shipping::quote($this->tenant, $input['kota'] ?? null, $input['provinsi'] ?? null, (array) ($input['items'] ?? []), $input['kecamatan'] ?? null,
            $courier, $input['kode_pos'] ?? $place['kode_pos'] ?? null, $input['kelurahan'] ?? $place['kelurahan'] ?? null, $this->lead);

        if ($name === self::CHECK) {
            return $quote->toArray();
        }

        if ($name !== self::RECORD) {
            return ['status' => 'error', 'pesan' => 'Tool tidak dikenal.'];
        }

        if (! $quote->ok()) {
            return $quote->toArray();
        }

        if (($input['status'] ?? null) === 'draft') {
            if ($problem = self::orderProblem($input, $this->lead)) {
                // "bagian": the one part of the address still asked (App\Ai\OrderConfirmation::problem).
                return array_filter(['status' => 'data_belum_lengkap', 'pesan' => $problem,
                    'bagian' => in_array($problem, [self::ASK_RT_RW, self::ASK_LANDMARK], true) ? self::addressGap((string) $input['alamat'], self::addressParts($this->lead, (string) $input['alamat'])) : null]);
            }

            // A closed order is not drafted again (nor written over).
            if ($this->lead !== null && ClosedOrder::closed($this->lead)
                && ($closed = $this->closedResult(ClosedOrder::content($quote->items, ClosedOrder::address((string) $input['alamat'], $input['kecamatan'] ?? null, $quote), null, $input['pembayaran'] ?? null), $input)) !== null) {
                return $closed;
            }

            $result = ['status' => 'draft_tercatat', 'pesan' => 'Data pesanan dicatat. Rangkum pesanannya dengan kurir '.($quote->options[0]->courier ?? 'utama toko')
                .' lalu minta pembeli konfirmasi dan pilih cara bayar (transfer atau COD). Jangan menanyakan kurir.'];

            // A COD order changed while its check waits: the details are written and the check goes out again.
            if ($this->holdsCod && $this->codWaiting) {
                $result['pesan'] = 'Data pesanan dicatat. '.CodCheck::HELD_RESULT;
                $this->checks[] = ['pembayaran' => 'cod'] + $input;
            }

            $this->orders[] = ['name' => $name, 'input' => $input, 'result' => $result];

            return $result;
        }

        // No courier named: the shop's primary courier, the only one priced.
        $option = $courier === null ? ($quote->options[0] ?? null) : $quote->option($courier);

        if ($option === null) {
            return ['status' => 'kurir_belum_dipilih', 'pesan' => 'Tanyakan kurir: '.implode(', ', array_map(fn ($o) => $o->courier, $quote->options)).'.'];
        }

        if (blank($input['alamat'] ?? null)) {
            return ['status' => 'alamat_belum_lengkap', 'pesan' => 'Tanyakan alamat kirim lengkap.'];
        }

        // The way of paying as RecordOrder reads it: what the model passed, else what the lead already holds.
        $payment = in_array($input['pembayaran'] ?? null, self::PAYMENTS, true) ? $input['pembayaran'] : $this->lead?->payment_type;

        // Already closed or recorded with the same content: no COD check, no second record, no stage move (App\Ai\ClosedOrder).
        if ($this->lead !== null && ($closed = $this->closedResult(ClosedOrder::content($quote->items, ClosedOrder::address((string) $input['alamat'], $input['kecamatan'] ?? null, $quote),
            $option->courier, $payment ?? 'transfer'), $input)) !== null) {
            return $closed;
        }

        if ($this->holdsCod && ! $checked && $payment === 'cod') {
            $this->checks[] = ['pembayaran' => 'cod'] + $input;

            return ['status' => 'menunggu_konfirmasi_cod', 'pesan' => CodCheck::HELD_RESULT];
        }

        $total = $quote->subtotal() !== null ? $quote->subtotal() + $option->price : null;
        $result = array_filter([
            'status' => 'tercatat',
            'pesan' => ($input['pembayaran'] ?? null) === 'cod'
                ? 'Pesanan dicatat, bayar di tempat (COD). Sampaikan total yang dibayar saat paket diterima dan bahwa pesanan segera dikemas.'
                : (PaymentInstructions::applies($this->tenant) ? self::SYSTEM_SENDS_NOTE
                    : 'Pesanan dicatat. Minta pembeli transfer sebesar total. Jangan menyatakan pembayaran diterima.'),
            'kurir' => $option->courier,
            'ongkir' => $option->price,
            'ongkir_teks' => ShippingQuote::rupiah($option->price),
            'potongan_ongkir_teks' => $option->discount() > 0 ? ShippingQuote::rupiah($option->discount()) : null,
            'promo_ongkir' => $option->discount() > 0 ? $option->promo : null,
            'total' => $total,
            'total_teks' => $total !== null ? ShippingQuote::rupiah($total) : null,
        ], fn ($v) => $v !== null);

        $this->orders[] = ['name' => $name, 'input' => $input, 'result' => $result];

        return $result;
    }

    /** The result for an order that must not be written (App\Ai\ClosedOrder::verdict), or null to go on. */
    private function closedResult(array $isi, array $input): ?array
    {
        $verdict = ClosedOrder::verdict($this->lead, $isi, ($input['pesanan_baru'] ?? false) === true, $this->ack);

        if ($verdict === ClosedOrder::CHANGE) {
            $this->closedChange = 'Pembeli meminta perubahan atau pembatalan pesanan yang sudah closing ('.ClosedOrder::reason($this->lead).')';

            return ['status' => ClosedOrder::CHANGE, 'pesan' => ClosedOrder::CHANGE_RESULT];
        }

        return $verdict === ClosedOrder::SAME ? ['status' => ClosedOrder::SAME, 'pesan' => ClosedOrder::SAME_RESULT] : null;
    }

    /**
     * What is still missing before a draft order may be written: the buyer's name, the colour or
     * size and quantity of every item, and an address with RT/RW (or, without one, a house number or landmark). An
     * address the lead holds from the order form is judged by its parts (see addressParts()).
     */
    public static function orderProblem(array $input, ?Lead $lead = null): ?string
    {
        if (blank($input['nama'] ?? null)) {
            return 'Tanyakan nama penerima.';
        }

        foreach ((array) ($input['items'] ?? []) as $item) {
            if (blank($item['varian'] ?? null) || (int) ($item['jumlah'] ?? 0) < 1) {
                return 'Tanyakan warna/ukuran dan jumlah setiap produk.';
            }
        }

        $address = (string) ($input['alamat'] ?? '');

        return self::addressProblem($address, self::addressParts($lead, $address));
    }

    /** Told to the model when the address lacks only its RT/RW (or, without one, a house number or landmark). */
    public const ASK_RT_RW = 'Alamat kirim belum ada RT/RW. Tanyakan HANYA bagian itu, jangan meminta ulang seluruh alamat (jalan, kelurahan, kecamatan, kota sudah ada), mis. "RT/RW-nya berapa kak? Kalau tidak ada RT/RW, boleh nomor rumah atau patokannya."';

    /** Told to the model when an address without RT/RW lacks its house number or landmark. */
    public const ASK_LANDMARK = 'Alamat kirim tanpa RT/RW belum ada nomor rumah atau patokan. Tanyakan HANYA bagian itu, jangan meminta ulang seluruh alamat, mis. "Nomor rumah atau patokan rumahnya apa kak?"';

    /**
     * An address with RT/RW is enough (house number and landmark are optional). A dusun address without one (or with
     * RT/RW 0/000, or a house number typed in the form's RT/RW box) needs a house number or a landmark ("dekat masjid")
     * to reach the door; any other address is asked for its RT/RW. With the parts of the order form's address the
     * rule is the one of the lead list and resi otomatis (App\Leads\AddressCheck::leadNeedsLandmark).
     */
    public static function addressProblem(string $address, array $parts = []): ?string
    {
        return match (self::addressGap($address, $parts)) {
            'rt_rw' => self::ASK_RT_RW,
            'landmark' => self::ASK_LANDMARK,
            default => null,
        };
    }

    /** @return ?string the part of an address still missing: "rt_rw" (RT/RW, else a house number or landmark), "landmark", or null */
    public static function addressGap(string $address, array $parts = []): ?string
    {
        if ($parts !== []) {
            if (! AddressCheck::leadNeedsLandmark($address, $parts)) {
                return null;
            }

            return filled($parts['dusun'] ?? null) || AddressCheck::textHasDusun($address) ? 'landmark' : 'rt_rw';
        }

        if (AddressCheck::textHasRtRw($address)) {
            return null;
        }

        // A dusun, an RT/RW of zeros, or the form's RT/RW box holding something else ("RT/RW No 31").
        if (AddressCheck::textHasDusun($address) || preg_match(AddressCheck::RT_RW_PATTERN, $address) || preg_match(AddressCheck::RT_RW_LABELLED, $address)) {
            return AddressCheck::textHasLandmark($address) ? null : (AddressCheck::textHasDusun($address) ? 'landmark' : 'rt_rw');
        }

        return 'rt_rw';
    }

    /**
     * The parts of the lead's address (from the order form or the chat) when the order is sent to that address: the
     * same text, or one that keeps its RT/RW box and kelurahan. Empty for another address.
     */
    public static function addressParts(?Lead $lead, string $address): array
    {
        $parts = array_diff_key((array) ($lead?->shipping_address_parts ?? []), ['codes' => 1]);

        if ($parts === [] || trim($address) === '') {
            return [];
        }

        $flat = fn (?string $text) => trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower((string) $text)));
        $given = $flat($address);
        $held = $flat($lead->shipping_address);

        if ($held !== '' && (str_contains($given, $held) || str_contains($held, $given))) {
            return $parts;
        }

        $kept = array_filter([$parts['rt_rw'] ?? null, $parts['kelurahan'] ?? null], fn ($v) => is_scalar($v) && trim((string) $v) !== '');

        return $kept !== [] && array_filter($kept, fn ($v) => ! str_contains($given, $flat((string) $v))) === [] && filled($parts['rt_rw'] ?? null) ? $parts : [];
    }

    /** Drops the orders of an answer that was not used, before the model is asked again. */
    public function forget(): void
    {
        $this->orders = [];
        $this->checks = [];
        $this->closedChange = null;
    }

    /** @return list<array{name: string, input: array, result: array}> the orders the AI recorded in this answer */
    public function orders(): array
    {
        return $this->orders;
    }

    /** Extra system prompt for a shop: the shipping rules and the catalogue the tools refer to. */
    public function instructions(): string
    {
        $settings = ShippingSettings::of($this->tenant);
        $products = Property::query()->orderBy('name')->limit(self::MAX_PRODUCTS)->get()
            ->map(fn (Property $p) => "{$p->getKey()} | {$p->name} | ".($p->price_from !== null ? ShippingQuote::rupiah((int) $p->price_from) : 'harga belum diisi')
                .' | '.($p->weight_grams ? $p->weight_grams.' g' : 'berat bawaan'))
            ->implode("\n");

        return implode("\n", array_filter([
            'ONGKIR DAN PESANAN:',
            'Untuk ongkir WAJIB memanggil tool '.self::CHECK.'. Jangan menghitung, menjumlahkan, mengalikan, atau menebak ongkir maupun total sendiri. Sebut hanya angka yang tertulis di hasil tool, apa adanya.',
            'Ongkir di hasil tool sudah dipotong promo ongkir produk. Bila ada promo_ongkir, sebut promonya beserta ongkir_normal_teks dan potongan_ongkir_teks; jangan memotong ongkir lagi.',
            'Bila kota/kabupaten tujuan belum jelas, tanyakan kota atau kecamatannya dulu, jangan memanggil tool.',
            'Bila pembeli menulis singkatan atau nama tidak resmi (mis. Jaksel, Tangsel, Kab Bdg, Jogja), sebut tujuannya dengan nama resmi persis seperti kolom "tujuan" di hasil '.self::CHECK.', dan pakai nama resmi itu di alamat pesanan.',
            'Bila hasil tool berstatus '.ShippingQuote::NEEDS_ADMIN.' atau '.ShippingQuote::NOT_AVAILABLE.', panggil tool '.ReplySignals::HANDOFF_TOOL.'.',
            'KURIR: pakai kurir utama toko'.($settings->primaryCourier() ? ' ('.$settings->primaryCourier().')' : '').'. Jangan menawarkan pilihan kurir, jangan menyebut kurir lain, dan jangan menanyakan kurir. '
                .'Hanya bila pembeli sendiri menyebut ekspedisi tertentu (mis. SiCepat, J&T) atau bertanya kurir lain, panggil '.self::CHECK.' dengan kurir itu (atau "'.CourierChoice::ALL.'" untuk kurir lain).',
            'Begitu data pesanan lengkap (nama penerima, alamat dengan RT/RW, atau nomor rumah/patokan bila tanpa RT/RW, kota, produk, warna/ukuran, jumlah) tapi pembeli belum konfirmasi, panggil '.self::RECORD.' dengan status draft, lalu rangkum pesanannya dan minta pembeli konfirmasi dan pilih cara bayar (transfer atau COD).',
            'Setelah pembeli memastikan pesanan dan cara bayar, panggil '.self::RECORD.' dengan status konfirmasi dan pembayaran transfer atau cod, lalu sampaikan total dari hasil tool. Untuk transfer minta pembeli membayar; untuk COD sampaikan pesanan segera dikemas.',
            'Jangan pernah menyatakan pembayaran sudah diterima, sudah masuk, atau lunas. Bila pembeli mengirim atau menyebut bukti transfer, katakan admin akan mengeceknya dulu.',
            PaymentInstructions::applies($this->tenant) ? self::SYSTEM_SENDS_RULE : null,
            $this->holdsCod ? CodCheck::RULE : null,
            'Saat memakai tool, kamu boleh menulis satu kalimat singkat dulu. Bila tidak ada tool yang cocok untuk permintaan pembeli, katakan begitu, jangan menebak. Jangan menulis tag XML atau tag sistem apa pun di jawaban.',
            $settings->origin() ? 'Barang dikirim dari '.$settings->origin().'.' : null,
            $products !== '' ? "PRODUK (id | nama | harga | berat):\n".$products : null,
        ]));
    }

    /**
     * True when the answer quotes a shipping cost or total that no tool returned: it mentions shipping and holds an
     * amount of money that is neither in a tool result of this answer nor written in what the model was given
     * (the agency's knowledge and catalogue, and the chat so far).
     *
     * @param  list<array{name: string, input: array, result: array}>  $calls
     */
    public static function inventsShippingCost(string $answer, array $calls, string $given): bool
    {
        if (! preg_match(self::SHIPPING_WORDS, $answer)) {
            return false;
        }

        $amounts = self::amounts($answer);

        if ($amounts === []) {
            return false;
        }

        $allowed = array_merge(self::amounts($given), ...array_map(fn (array $c) => self::amounts(json_encode($c['result'], JSON_UNESCAPED_UNICODE)), $calls));

        return array_diff($amounts, $allowed) !== [];
    }

    /**
     * True when the answer tells the buyer their payment arrived ("pembayaran sudah kami terima", "transfer sudah
     * masuk", "sudah lunas"). Only a person who checked the account may say that, so such an answer is not sent as it is.
     * A payment word has to sit right next to the claim, in the same clause: "pesanan / data / alamat sudah kami
     * terima (catat)" is only an order being received, and "belum lunas" is the opposite of a claim.
     */
    public static function claimsPaymentReceived(string $answer): bool
    {
        $pay = '(?:pembayaran|transfer|dana|uang|bayaran|dp|bukti\s+(?:transfer|bayar|pembayaran))\w*';
        $got = '(?:sudah|telah|udah)\s+(?:kami\s+)?(?:terima|diterima|masuk)';

        return (bool) preg_match('/\b'.$pay.'\b(?:(?!pesanan|order|data|alamat)[^.!?,;\n]){0,30}?\b'.$got.'\b|\b'.$got.'\b\s+(?:ya\s+)?'.$pay.'\b|(?<!belum\s)(?<!tidak\s)\blunas\b/iu', $answer);
    }

    /** True when any shipping check in this answer came back "konfirmasi admin" (or not available). */
    public static function needsAdmin(array $calls): bool
    {
        return collect($calls)->contains(fn (array $c) => in_array($c['result']['status'] ?? null, [ShippingQuote::NEEDS_ADMIN, ShippingQuote::NOT_AVAILABLE], true));
    }

    /**
     * Why Everpro could not price a "konfirmasi admin" zone in this answer ("Everpro gagal atau tidak merespons saat
     * cek ongkir"), or null when Everpro was not tried (a shop without Everpro, or any other reason for an admin).
     */
    public static function adminReason(array $calls): ?string
    {
        foreach ($calls as $c) {
            if (($c['result']['status'] ?? null) === ShippingQuote::NEEDS_ADMIN && filled($c['result']['alasan_admin'] ?? null)) {
                return (string) $c['result']['alasan_admin'];
            }
        }

        return null;
    }

    /**
     * Amounts of money in a text, as whole rupiah: "Rp 11.000", "11000", "11rb", "1,5 juta". Small numbers
     * (kg, days, quantities) are left out.
     *
     * @return list<int>
     */
    public static function amounts(string $text): array
    {
        preg_match_all('/(?<![\d.,])(\d+(?:[.,]\d+)*)\s*(ribu|rb|k|juta|jt)?(?![\p{L}\d])/iu', $text, $m, PREG_SET_ORDER);
        $out = [];

        foreach ($m as $match) {
            [, $number, $unit] = $match + [2 => ''];
            $unit = mb_strtolower($unit);
            $multiplier = match ($unit) {
                'ribu', 'rb', 'k' => 1000, 'juta', 'jt' => 1000000, default => 1
            };
            $value = $multiplier === 1
                ? (int) preg_replace('/[.,]/', '', $number)
                : (int) round((float) str_replace(',', '.', preg_replace('/\.(?=\d{3}\b)/', '', $number)) * $multiplier);

            if ($value >= 1000) {
                $out[] = $value;
            }
        }

        return array_values(array_unique($out));
    }
}
