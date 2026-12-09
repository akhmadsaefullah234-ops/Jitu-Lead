<?php

namespace Database\Seeders;

use App\Automation\RetailStages;
use App\Enums\AiMode;
use App\Enums\Interest;
use App\Enums\MessageStatus;
use App\Enums\WaChannelStatus;
use App\Enums\WaChannelType;
use App\LandingPages\Templates;
use App\LeadForms\FormTemplates;
use App\Models\Affiliate;
use App\Models\AffiliateCommission;
use App\Models\AffiliateProgram;
use App\Models\AiDraft;
use App\Models\AiKnowledgeItem;
use App\Models\CarrierAccount;
use App\Models\CustomerReview;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\LostReason;
use App\Models\MediaAsset;
use App\Models\MediaFolder;
use App\Models\Property;
use App\Models\Shipment;
use App\Models\Store;
use App\Models\StoreCustomer;
use App\Models\StoreOrder;
use App\Models\Tenant;
use App\Models\TrackingSetting;
use App\Models\WaChannel;
use App\Models\WaConversation;
use App\Reviews\ChatPicture;
use App\Shipping\Carriers\ShipmentStatus;
use App\Store\Affiliates\Commissions;
use App\Store\Affiliates\ProgramSettings;
use App\Support\CurrentTenant;
use Database\Seeders\Demo\DemoSeeder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * "Toko Demo" (retail, slug toko-demo): the shop the tutorial screenshots come from. Three bags, a short order
 * form, a landing page, twelve leads across the stages, WhatsApp chats (welcome, form message, AI reply, one
 * handoff), AI knowledge, five parcels and one member of each role. All of it is made up; see DemoSeeder.
 *
 *   php artisan db:seed --class=TokoDemoSeeder
 */
class TokoDemoSeeder extends DemoSeeder
{
    protected function slug(): string
    {
        return 'toko-demo';
    }

    protected function name(): string
    {
        return 'Toko Demo';
    }

    protected function industry(): string
    {
        return 'retail';
    }

    protected function fill(Tenant $tenant, array $team): void
    {
        $tenant->forceFill(['shipping' => [
            'enabled' => true, 'provider' => 'zone', 'origin' => 'Kota Bandung, Jawa Barat',
            'couriers' => ['JNE REG', 'SiCepat REG'], 'primary_courier' => 'JNE REG',
            // Zone prices (the same table as the starting preset), so forms show their order summary.
            'zones' => (array) config('shipping.presets.quicker-sport.zones'),
        ] + (array) $tenant->shipping])->save();

        // Fake keys: the demo never reaches Everpro or Meta.
        // While screenshots are taken, App\Tutorials\CaptureFakes answers for Everpro with made-up rates and places.
        CarrierAccount::create(['provider' => 'everpro', 'sandbox' => true, 'balance' => 750000, 'balance_at' => now()->subMinutes(10),
            'credentials' => ['client_key' => 'demo-key', 'client_secret' => 'demo-secret', 'callback_key' => 'demo-callback'],
            'settings' => ['sender_name' => 'Toko Demo', 'sender_phone' => self::phone(2), 'sender_address' => 'Jl. Gudang Contoh No. 1, Coblong, Kota Bandung',
                'origin_id' => 'DEMO-ORIGIN', 'origin_label' => 'Coblong, Coblong, Kota Bandung, Jawa Barat 40132', 'origin_postal' => '40132',
                'service' => 'JNE REG', 'shipment_type' => 'PICKUP', 'low_balance' => 100000]]);
        TrackingSetting::create(['meta_pixel_id' => '000000000000000', 'credentials' => ['meta_capi_token' => 'demo-token']]);

        $channel = WaChannel::create([
            'type' => WaChannelType::Gateway, 'name' => 'WA Toko', 'phone' => '+628990000001', 'status' => WaChannelStatus::Connected, 'position' => 1,
            'ai_mode' => AiMode::Auto, 'credentials' => ['base_url' => 'https://gateway.contoh.test', 'api_key' => 'demo', 'signing_secret' => 'demo'],
        ]);

        $bags = [
            ['Tas Raket Pro Demo', 249000, 299000, 900, 'Hitam, Merah, Biru'],
            ['Tas Ransel Sport Demo', 189000, null, 700, 'Hitam, Abu-abu'],
            ['Tas Selempang Mini Demo', 99000, 129000, 300, 'Hitam, Krem, Hijau'],
        ];

        $products = array_map(fn (array $b) => Property::create([
            'name' => $b[0], 'property_type' => 'Tas', 'price_from' => $b[1], 'compare_price' => $b[2], 'weight_grams' => $b[3],
            'length_cm' => 40, 'width_cm' => 30, 'height_cm' => 10, 'status' => 'available', 'details' => ['Warna' => $b[4]],
        ]), $bags);
        [$raket, $ransel, $mini] = $products;

        $form = FormTemplates::createOrderForm($raket->name, ['Hitam', 'Merah', 'Biru']);
        $form->forceFill(['name' => 'Form order singkat', 'slug' => 'order-tas-raket', 'is_primary' => true, 'property_id' => $raket->getKey(),
            'fields' => array_map(fn (array $f) => ($f['type'] ?? null) === 'address' ? ['address_options' => ['hide_postal', 'rt_choice']] + $f : $f, $form->fields)])->save();

        $pageA = LandingPage::create([
            'title' => 'Tas Raket Pro Demo', 'slug' => 'tas-raket-pro', 'status' => 'published', 'published_at' => now()->subDays(2),
            'template' => 'produk_varian', 'property_id' => $raket->getKey(), 'color' => '#7c3aed', 'font' => 'modern',
            'blocks' => Templates::blocks('produk_varian'), 'description' => 'Tas raket badminton muat 6 raket.',
        ]);
        // Version B for the "Uji A/B" chapter: a copy that stays a draft, served 50:50 with A at ?v=auto.
        $pageB = LandingPage::create([
            'title' => 'Tas Raket Pro Demo (versi B)', 'slug' => 'tas-raket-pro-b', 'status' => 'draft',
            'template' => 'produk_varian', 'property_id' => $raket->getKey(), 'color' => '#7c3aed', 'font' => 'modern',
            'blocks' => Templates::blocks('produk_varian'), 'description' => 'Tas raket badminton muat 6 raket.',
        ]);
        $pageA->forceFill(['ab_test' => ['enabled' => true, 'partner_id' => $pageB->getKey()], 'ab_views' => 48])->save();
        $pageB->forceFill(['ab_views' => 46])->save();

        foreach ([
            ['Harga dan varian Tas Raket Pro Demo', 'Tas Raket Pro Demo harganya Rp 249.000 (normal Rp 299.000). Warna: hitam, merah, biru. Muat 6 raket dan sepatu.'],
            ['Cara bayar', 'Bisa transfer bank atau COD (bayar di tempat) untuk seluruh Indonesia.'],
            ['Jam operasional', 'Admin membalas setiap hari pukul 08.00 sampai 21.00 WIB. Pesanan sebelum pukul 15.00 dikirim hari itu juga.'],
        ] as [$title, $content]) {
            AiKnowledgeItem::create(['title' => $title, 'content' => $content, 'source' => 'manual', 'active' => true]);
        }

        $stages = new RetailStages;
        $source = fn (string $name) => LeadSource::query()->where('name', $name)->value('id');
        $address = fn (string $street, string $kel, string $kec, string $kota, string $prov, string $pos) => [
            'shipping_address' => "{$street}, RT 001/RW 002, {$kel}, {$kec}, {$kota}, {$prov} {$pos}", 'shipping_province' => $prov,
            'shipping_address_parts' => ['street' => $street, 'rt_rw' => '001/002', 'kelurahan' => $kel, 'kecamatan' => $kec, 'kota' => $kota, 'provinsi' => $prov, 'kode_pos' => $pos],
        ];
        $order = fn (Property $p, string $variant, int $qty) => ['property_id' => $p->getKey(), 'variant' => $variant, 'quantity' => $qty,
            'order_items' => [['product_id' => $p->getKey(), 'name' => $p->name, 'variant' => $variant, 'quantity' => $qty, 'price' => (int) $p->price_from]]];

        // [name, stage, product, variant, qty, source, owner, extra]
        $rows = [
            ['Budi Contoh', RetailStages::INQUIRY, $raket, 'Hitam', 1, 'Iklan Meta', 'agent', []],
            ['Citra Contoh', RetailStages::INQUIRY, $mini, 'Krem', 1, 'Instagram', 'agent2', []],
            ['Dedi Contoh', RetailStages::ORDER, $raket, 'Merah', 1, 'Formulir web', 'agent', $address('Jl. Contoh Raya No. 1', 'Sukajadi', 'Sukajadi', 'Kota Bandung', 'Jawa Barat', '40162')],
            ['Eka Contoh', RetailStages::ORDER, $ransel, 'Abu-abu', 2, 'Iklan Meta', 'agent2', $address('Jl. Percontohan No. 7', 'Wenang Utara', 'Wenang', 'Kota Manado', 'Sulawesi Utara', '95111')],
            ['Fani Contoh', RetailStages::PAYMENT, $mini, 'Hijau', 1, 'TikTok', 'agent', $address('Jl. Demo No. 3', 'Lowokwaru', 'Lowokwaru', 'Kota Malang', 'Jawa Timur', '65141') + ['payment_type' => 'transfer', 'courier' => 'JNE REG', 'shipping_cost' => 18000]],
            ['Gilang Contoh', RetailStages::SHIPPING, $raket, 'Biru', 1, 'Formulir web', 'agent', $address('Jl. Uji Coba No. 9', 'Coblong', 'Coblong', 'Kota Bandung', 'Jawa Barat', '40132') + ['payment_type' => 'cod', 'courier' => 'JNE REG', 'shipping_cost' => 12000]],
            ['Hana Contoh', RetailStages::SHIPPING, $ransel, 'Hitam', 1, 'Iklan Meta', 'agent2', $address('Jl. Simulasi No. 4', 'Tebet Barat', 'Tebet', 'Kota Jakarta Selatan', 'DKI Jakarta', '12810') + ['payment_type' => 'cod', 'courier' => 'JNE REG', 'shipping_cost' => 15000]],
            ['Indra Contoh', RetailStages::SHIPPING, $mini, 'Hitam', 2, 'WhatsApp', 'agent', $address('Jl. Latihan No. 2', 'Gubeng', 'Gubeng', 'Kota Surabaya', 'Jawa Timur', '60281') + ['payment_type' => 'transfer', 'paid_at' => now()->subDay(), 'courier' => 'JNE REG', 'shipping_cost' => 16000]],
            ['Joko Contoh', RetailStages::SHIPPING, $raket, 'Hitam', 1, 'Iklan Meta', 'agent2', $address('Jl. Peraga No. 5', 'Kotabaru', 'Gondokusuman', 'Kota Yogyakarta', 'DI Yogyakarta', '55224') + ['payment_type' => 'cod', 'courier' => 'JNE REG', 'shipping_cost' => 14000]],
            ['Kiki Contoh', RetailStages::SHIPPING, $ransel, 'Abu-abu', 1, 'Formulir web', 'agent', $address('Jl. Teladan No. 8', 'Medan Baru', 'Medan Baru', 'Kota Medan', 'Sumatera Utara', '20153') + ['payment_type' => 'cod', 'courier' => 'JNE REG', 'shipping_cost' => 32000]],
            ['Lina Contoh', RetailStages::DONE, $mini, 'Krem', 1, 'Referral', 'agent2', $address('Jl. Panutan No. 6', 'Banjarsari', 'Banjarsari', 'Kota Surakarta', 'Jawa Tengah', '57131') + ['payment_type' => 'transfer', 'paid_at' => now()->subDays(6), 'courier' => 'JNE REG', 'shipping_cost' => 14000, 'tracking_number' => 'DEMO0000000011', 'shipped_at' => now()->subDays(5)]],
            ['Maya Contoh', RetailStages::CANCELLED, $raket, 'Merah', 1, 'Iklan Meta', 'agent', []],
            ['Nina Contoh', RetailStages::SHIPPING, $mini, 'Krem', 1, 'Iklan Meta', 'agent2', $address('Jl. Peragaan No. 10', 'Klojen', 'Klojen', 'Kota Malang', 'Jawa Timur', '65111') + ['payment_type' => 'cod', 'courier' => 'JNE REG', 'shipping_cost' => 16000]],
        ];

        $leads = [];

        foreach ($rows as $i => [$name, $stage, $product, $variant, $qty, $from, $owner, $extra]) {
            $leads[$name] = Lead::create($extra + $order($product, $variant, $qty) + [
                'name' => $name, 'phone' => self::phone($i + 11), 'lead_source_id' => $source($from), 'stage_id' => $stages->stage($stage)->getKey(),
                'stage_entered_at' => now()->subHours(30 - 2 * $i), 'owner_id' => $team[$owner]->getKey(), 'interest' => $i % 3 === 0 ? Interest::Hot : Interest::Warm,
                'next_action' => $stages->stage($stage)->default_action, 'next_action_due_at' => now()->addHours($i - 3),
                'lead_form_id' => $from === 'Formulir web' ? $form->getKey() : null,
            ]);
        }

        $leads['Maya Contoh']->forceFill(['lost_reason_id' => LostReason::query()->where('label', 'Ongkir mahal')->value('id')])->save();

        $this->chats($channel, $team, $leads, $raket);
        $this->parcels($leads);
        $this->media($raket);
        $this->store($products, $leads['Dedi Contoh']);
        $this->reviews($channel, $leads['Lina Contoh'], $mini, $raket);
    }

    /** Toko online (Prompt AA): the demo agency's store switched on, with variants, stock and one COD order waiting. */
    private function store(array $products, Lead $buyer): void
    {
        [$raket, $ransel, $mini] = $products;
        $store = Store::create(['settings' => ['brand' => 'Toko Demo', 'tagline' => 'Tas olahraga untuk latihan dan turnamen', 'color_primary' => '#7c3aed',
            'announcement' => 'Gratis ongkir Pulau Jawa minggu ini', 'transfer' => true, 'cod' => true, 'cod_confirm' => true, 'low_stock' => 5]]);
        $store->forceFill(['enabled' => true, 'subdomain' => 'toko-demo'])->save();

        foreach ([$raket, $ransel, $mini] as $i => $product) {
            $product->forceFill(['store_visible' => true, 'store_featured' => $i === 0, 'store_description' => 'Contoh deskripsi produk di toko online.'])->save();
        }

        foreach ([['Hitam', 12], ['Merah', 3], ['Biru', 0]] as $i => [$name, $stock]) {
            $raket->variants()->create(['name' => $name, 'stock' => $stock, 'position' => $i + 1]);
        }
        $ransel->forceFill(['stock' => 20])->save();

        StoreOrder::create([
            'lead_id' => $buyer->getKey(), 'number' => 'TK-'.now()->format('dmy').'-DEMO', 'token' => Str::random(40), 'status' => StoreOrder::COD_CHECK,
            'items' => [['product_id' => $raket->getKey(), 'variant_id' => null, 'name' => $raket->name, 'variant' => 'Merah', 'quantity' => 1, 'price' => (int) $raket->price_from]],
            'subtotal' => (int) $raket->price_from, 'shipping_cost' => 12000, 'total' => (int) $raket->price_from + 12000, 'payment_type' => 'cod', 'courier' => 'JNE REG',
        ]);

        $this->affiliates($raket, $ransel);
    }

    /** Afiliasi (Prompt AY): the programme saved and on, two active members with commissions and one waiting. */
    private function affiliates(Property $raket, Property $ransel): void
    {
        $program = AffiliateProgram::query()->firstOrNew();
        $program->forceFill(['enabled' => true, 'configured_at' => now(), 'settings' => [
            'commissions' => [['property_id' => $raket->getKey(), 'amount' => 25000], ['property_id' => $ransel->getKey(), 'amount' => 15000]],
        ] + array_diff_key(ProgramSettings::PROPOSAL, ['product_hints' => true])])->save();

        $members = [];

        foreach ([['Rizky Smash', 'RIZKY7QD', '+6289900001101', 'BCA', '1234500011', 'Rizky Contoh', 'instagram'], ['Dewi Badminton', 'DEWI4KP', '+6289900001102', 'DANA', '089900001102', 'Dewi Contoh', 'tiktok'],
            ['Andi Komunitas', 'ANDI9MX', '+6289900001103', 'BRI', '9876500033', 'Andi Contoh', 'whatsapp']] as $i => [$nick, $code, $phone, $bank, $number, $holder, $channel]) {
            $customer = StoreCustomer::create(['phone' => $phone, 'name' => $holder, 'verified_at' => now()]);
            $members[] = $affiliate = Affiliate::create([
                'store_customer_id' => $customer->getKey(), 'phone_hash' => $customer->phone_hash, 'code' => $code, 'nickname' => $nick, 'channel' => $channel,
                'payout_provider' => $bank, 'payout_number' => $number, 'payout_holder' => $holder, 'status' => $i === 2 ? Affiliate::PENDING : Affiliate::ACTIVE,
                'terms_accepted_at' => now()->subDays(20 - $i), 'approved_at' => $i === 2 ? null : now()->subDays(20 - $i),
            ]);

            foreach (range(1, [46, 17, 0][$i]) as $n) {
                if ($i < 2) {
                    $affiliate->clicks()->create(['token_hash' => hash('sha256', $code.$n), 'device_hash' => null, 'created_at' => now()->subDays($n % 15)]);
                }
            }
        }

        $month = Commissions::month();
        $rules = ['tiers' => ProgramSettings::PROPOSAL['tiers']];
        $line = fn (Affiliate $a, string $status, int $packages, int $each) => $a->commissions()->create([
            'type' => AffiliateCommission::ORDER, 'status' => $status, 'amount' => $packages * $each, 'packages' => $packages, 'rules' => $rules,
            'month' => $status === AffiliateCommission::PENDING ? null : $month, 'delivered_at' => $status === AffiliateCommission::PENDING ? null : now()->subDays(9),
            'approved_at' => $status === AffiliateCommission::PENDING ? null : now()->subDays(2),
        ]);

        [$rizky, $dewi] = $members;
        $payout = $rizky->payouts()->create(['amount' => 145000, 'paid_on' => now()->subDays(7)->toDateString(), 'note' => 'Transfer demo']);
        $line($rizky, AffiliateCommission::PAID, 5, 25000)->forceFill(['affiliate_payout_id' => $payout->getKey()])->save();
        $rizky->commissions()->create(['type' => AffiliateCommission::FIRST_SALE, 'status' => AffiliateCommission::PAID, 'amount' => 20000, 'month' => $month, 'affiliate_payout_id' => $payout->getKey()]);
        $line($rizky, AffiliateCommission::APPROVED, 6, 25000);
        $line($rizky, AffiliateCommission::PENDING, 2, 25000);
        $line($dewi, AffiliateCommission::APPROVED, 4, 15000);
        $dewi->commissions()->create(['type' => AffiliateCommission::FIRST_SALE, 'status' => AffiliateCommission::APPROVED, 'amount' => 20000, 'month' => $month]);
        $line($dewi, AffiliateCommission::PENDING, 1, 25000);
    }

    /** Shop folders instead of the agency defaults (Foto rumah, Denah), with one product picture drawn here. */
    private function media(Property $raket): void
    {
        MediaFolder::query()->delete();
        $folders = collect(['Foto produk', 'Price list', 'Testimoni', 'Lainnya'])->mapWithKeys(fn ($name, $i) => [$name => MediaFolder::create(['name' => $name, 'position' => $i])]);

        $path = 'media-library/'.app(CurrentTenant::class)->id().'/demo-tas-raket.png';
        $image = imagecreatetruecolor(640, 480);
        imagefill($image, 0, 0, imagecolorallocate($image, 237, 233, 254));
        imagefilledrectangle($image, 170, 120, 470, 380, imagecolorallocate($image, 124, 58, 237));
        imagestring($image, 5, 220, 400, 'Tas Raket Pro Demo', imagecolorallocate($image, 76, 29, 149));
        ob_start();
        imagepng($image);
        Storage::disk('local')->put($path, (string) ob_get_clean());

        MediaAsset::create(['folder_id' => $folders['Foto produk']->getKey(), 'title' => 'Foto '.$raket->name, 'kind' => 'file', 'path' => $path,
            'original_name' => 'tas-raket-pro-demo.png', 'size_bytes' => Storage::disk('local')->size($path), 'active' => true,
            'description' => 'Kirim bila pembeli minta foto atau menanyakan warna '.$raket->name.'.']);
        MediaAsset::create(['folder_id' => $folders['Price list']->getKey(), 'title' => 'Katalog harga Toko Demo', 'kind' => 'link', 'url' => 'https://katalog.toko-demo.test',
            'active' => true, 'description' => 'Kirim bila pembeli menanyakan daftar harga semua tas.']);
    }

    /** Chats: a welcome, a form message with the AI's summary, an AI answer, and one handed to an agent. */
    private function chats(WaChannel $channel, array $team, array $leads, Property $raket): void
    {
        $chat = function (Lead $lead, array $messages, int $unread = 0) use ($channel): WaConversation {
            $conversation = WaConversation::create(['lead_id' => $lead->getKey(), 'phone' => $lead->phone, 'unread_count' => $unread]);
            $last = null;

            foreach ($messages as [$minutesAgo, $direction, $body, $userId]) {
                $last = $conversation->messages()->create([
                    'channel_id' => $channel->getKey(), 'user_id' => $userId, 'direction' => $direction, 'type' => 'text', 'body' => $body,
                    'status' => $direction === 'in' ? MessageStatus::Delivered : MessageStatus::Read, 'sent_at' => now()->subMinutes($minutesAgo),
                ]);
                $last->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();

                if ($direction === 'in') {
                    $conversation->forceFill(['last_inbound_at' => now()->subMinutes($minutesAgo), 'last_inbound_channel_id' => $channel->getKey(),
                        'free_window_ends_at' => now()->subMinutes($minutesAgo)->addDay()])->save();
                }
            }

            $conversation->forceFill(['last_message_at' => $last?->sent_at])->save();

            return $conversation;
        };
        $agent = $team['agent']->getKey();

        // Form order: the buyer's form message, the AI's summary (sent automatically).
        $dedi = $leads['Dedi Contoh'];
        $c = $chat($dedi, [
            [50, 'in', "Halo admin, saya Dedi Contoh mau order {$raket->name}:\nVarian: Merah\nJumlah: 1\nPembayaran: COD (bayar di tempat)\nAlamat: {$dedi->shipping_address}\nCatatan: -\nMohon info total dan ongkirnya.", null],
            [49, 'out', "Halo kak Dedi, terima kasih 🙏 Pesanan sudah kami catat sebagai draft:\n- {$raket->name} Merah x 1\nOngkir JNE REG: Rp 12.000\nTotal: Rp 261.000\nMohon balas OK/SESUAI bila sudah benar ya kak.", $agent],
        ]);
        $this->aiDraft($c, AiDraft::SENT);

        // Asking about a product: a welcome, then the AI's answer from the knowledge.
        $c = $chat($leads['Budi Contoh'], [
            [30, 'in', 'Kak, tas raket masih ada warna hitam?', null],
            [29, 'out', 'Halo kak Budi, selamat datang di Toko Demo 👋 Tas Raket Pro Demo warna hitam ready ya kak, harganya Rp 249.000 (normal Rp 299.000). Muat 6 raket dan sepatu.', $agent],
            [12, 'in', 'Bisa kirim ke Bandung?', null],
        ], 1);
        $this->aiDraft($c, AiDraft::SENT);

        // Handed to an agent: a question the AI must not answer alone.
        $c = $chat($leads['Eka Contoh'], [
            [20, 'in', 'Kak kalau beli 10 bisa harga grosir? Untuk klub badminton kantor', null],
        ], 1);
        $this->aiDraft($c, AiDraft::HANDOFF, 'Di luar pengetahuan AI: pembeli menanyakan harga grosir');
        $leads['Eka Contoh']->activities()->create(['type' => 'ai_handoff', 'body' => 'AI menyerahkan chat ke agen: Di luar pengetahuan AI: pembeli menanyakan harga grosir']);
        $c->forceFill(['ai_paused_until' => null])->save();

        $chat($leads['Citra Contoh'], [[90, 'in', 'Selempang mini ada warna krem?', null], [88, 'out', 'Ada kak, krem ready 😊', $team['agent2']->getKey()]]);
        $chat($leads['Gilang Contoh'], [[300, 'in', 'OK sesuai, COD ya kak', null], [298, 'out', 'Siap kak, pesanan segera kami kemas 🙏', $agent]]);
    }

    private function aiDraft(WaConversation $conversation, string $status, ?string $reason = null): void
    {
        $inbound = $conversation->messages()->where('direction', 'in')->latest('id')->first();

        AiDraft::create(['conversation_id' => $conversation->getKey(), 'message_id' => $inbound->getKey(), 'status' => $status, 'reason' => $reason, 'api_call' => true,
            'body' => $status === AiDraft::SENT ? $conversation->messages()->where('direction', 'out')->latest('id')->value('body') : null]);
    }

    /** Eight parcels: two not printed yet, one waiting for its resi, one on its way, one failed delivery, one failed pickup, one cancelled, one delivered. */
    /**
     * Review Pelanggan (switched off, as for every agency): Lina's praise after her parcel arrived, as a chat picture
     * the admin approved and Lina allowed, a candidate quote, and a photo waiting for the buyer's answer.
     */
    private function reviews(WaChannel $channel, Lead $lina, Property $mini, Property $raket): void
    {
        $conversation = WaConversation::create(['lead_id' => $lina->getKey(), 'phone' => $lina->phone]);
        $messages = collect([
            [2900, 'in', 'Paketnya sudah sampai kak, tasnya bagus banget, warna kremnya lembut 😍'],
            [2895, 'out', 'Terima kasih kak Lina, senang tasnya cocok 🙏'],
            [2890, 'in', 'Muat dompet sama HP, jahitannya rapi. Recommended!'],
        ])->map(fn (array $m) => $conversation->messages()->create(['channel_id' => $channel->getKey(), 'direction' => $m[1], 'type' => 'text', 'body' => $m[2],
            'status' => $m[1] === 'in' ? MessageStatus::Delivered : MessageStatus::Read, 'sent_at' => now()->subMinutes($m[0])]));
        $conversation->forceFill(['last_inbound_at' => now()->subMinutes(2890), 'last_message_at' => now()->subMinutes(2890)])->save();
        $tenant = app(CurrentTenant::class)->get();

        CustomerReview::create(['lead_id' => $lina->getKey(), 'property_id' => $mini->getKey(), 'variant' => 'Krem', 'kind' => CustomerReview::CHAT,
            'path' => ChatPicture::draw($messages, $lina, $tenant->name, $tenant->getKey()), 'original_name' => 'review-chat.png', 'message_ids' => $messages->pluck('id')->all(),
            'source' => 'inbox', 'status' => CustomerReview::APPROVED, 'approved_at' => now()->subDays(1), 'permission' => 'granted', 'permission_at' => now()->subHours(20)]);
        CustomerReview::create(['lead_id' => $lina->getKey(), 'property_id' => $mini->getKey(), 'variant' => 'Krem', 'kind' => CustomerReview::QUOTE,
            'quote' => $messages[2]->body, 'message_ids' => [$messages[2]->getKey()], 'source' => 'auto', 'status' => CustomerReview::CANDIDATE]);

        $path = 'reviews/'.$tenant->getKey().'/demo-foto-pembeli.png';
        $image = imagecreatetruecolor(640, 480);
        imagefill($image, 0, 0, imagecolorallocate($image, 254, 243, 199));
        imagefilledrectangle($image, 170, 120, 470, 380, imagecolorallocate($image, 17, 24, 39));
        imagestring($image, 5, 210, 400, 'Foto pembeli (contoh)', imagecolorallocate($image, 120, 53, 15));
        ob_start();
        imagepng($image);
        Storage::disk('local')->put($path, (string) ob_get_clean());
        CustomerReview::create(['property_id' => $raket->getKey(), 'variant' => 'Hitam', 'kind' => CustomerReview::PHOTO, 'path' => $path, 'original_name' => 'review.png',
            'quote' => 'Tasnya kokoh, muat 6 raket', 'source' => 'upload', 'status' => CustomerReview::APPROVED, 'approved_at' => now()->subHours(5), 'permission' => 'none']);
    }

    private function parcels(array $leads): void
    {
        $n = 0;
        $parcel = function (Lead $lead, array $attributes) use (&$n): Shipment {
            $n++;

            return Shipment::create($attributes + [
                'lead_id' => $lead->getKey(), 'provider' => 'everpro', 'client_order_no' => 'JL-DEMO-'.$n, 'courier' => 'JNE REG', 'rate_code' => 'REG23',
                'is_cod' => $lead->payment_type === 'cod', 'cod_amount' => $lead->payment_type === 'cod' ? 261000 : null, 'price' => (int) $lead->shipping_cost, 'charged' => (int) $lead->shipping_cost,
                'weight_grams' => 900, 'automatic' => $n === 1,
            ]);
        };

        $parcel($leads['Gilang Contoh'], ['state' => Shipment::SHIPPED, 'awb' => 'DEMO0000000001', 'status' => ShipmentStatus::AWB_CREATED]);
        $parcel($leads['Hana Contoh'], ['state' => Shipment::SHIPPED, 'awb' => 'DEMO0000000002', 'status' => ShipmentStatus::AWB_CREATED]);
        $parcel($leads['Joko Contoh'], ['state' => Shipment::ORDERED, 'order_id' => 'DEMO-ORDER-3']);
        $parcel($leads['Indra Contoh'], ['state' => Shipment::SHIPPED, 'awb' => 'DEMO0000000004', 'status' => ShipmentStatus::IN_TRANSIT, 'printed_at' => now()->subDay(), 'tracked_at' => now()->subHour()]);
        // Two failed delivery attempts (Pengiriman > Gagal dikirim), CS has not noted anything yet.
        $firstFail = now()->subDays(2)->setTime(15, 20);
        $parcel($leads['Kiki Contoh'], ['state' => Shipment::SHIPPED, 'awb' => 'DEMO0000000005', 'status' => ShipmentStatus::DELIVERY_FAILED, 'status_reason' => 'Rumah kosong (data demo)', 'printed_at' => now()->subDays(4), 'tracked_at' => now()->subHour(), 'events' => [
            ['at' => $firstFail->copy()->subDays(2)->toIso8601String(), 'code' => 'PICKED UP', 'status' => ShipmentStatus::PICKED_UP, 'description' => 'Paket diambil kurir'],
            ['at' => $firstFail->copy()->subHours(4)->toIso8601String(), 'code' => 'ON DELIVERY', 'status' => ShipmentStatus::OUT_FOR_DELIVERY, 'description' => 'Paket sedang diantar'],
            ['at' => $firstFail->toIso8601String(), 'code' => 'DELIVERY FAILED', 'status' => ShipmentStatus::DELIVERY_FAILED, 'description' => 'Penerima tidak di tempat'],
            ['at' => $firstFail->copy()->addDay()->subHours(4)->toIso8601String(), 'code' => 'ON DELIVERY', 'status' => ShipmentStatus::OUT_FOR_DELIVERY, 'description' => 'Paket sedang diantar'],
            ['at' => $firstFail->copy()->addDay()->toIso8601String(), 'code' => 'DELIVERY FAILED', 'status' => ShipmentStatus::DELIVERY_FAILED, 'description' => 'Rumah kosong (data demo)'],
        ]]);
        // Cancelled before pickup (the order was cancelled after the buyer changed their mind): the Dibatalkan tab's "Hapus".
        $parcel($leads['Maya Contoh'], ['state' => Shipment::CANCELLED, 'awb' => 'DEMO0000000006', 'status' => ShipmentStatus::CANCELLED, 'cancelled_at' => now()->subHours(3), 'final_at' => now()->subHours(3)]);

        // The courier came and could not collect it (Pengiriman > Gagal dijemput), not printed yet.
        $failedAt = now()->subDay()->setTime(14, 5);
        $parcel($leads['Nina Contoh'], ['state' => Shipment::SHIPPED, 'awb' => 'DEMO0000000007', 'status' => ShipmentStatus::PICKUP_FAILED, 'raw_status' => 'FAILED TO PICKUP',
            'status_reason' => 'SHIPMENT NOT READY', 'tracked_at' => now()->subHour(), 'events' => [
                ['at' => $failedAt->copy()->subHours(5)->toIso8601String(), 'code' => 'AWB', 'status' => ShipmentStatus::AWB_CREATED, 'description' => 'Resi DEMO0000000007 terbit (JNE REG)'],
                ['at' => $failedAt->toIso8601String(), 'code' => 'FAILED TO PICKUP', 'status' => ShipmentStatus::PICKUP_FAILED, 'description' => 'SHIPMENT NOT READY'],
            ]])->forceFill(['created_at' => $failedAt->copy()->subHours(5)])->save();

        // Delivered a few days ago (Riwayat Pembeli > Sukses diterima).
        $parcel($leads['Lina Contoh'], ['state' => Shipment::SHIPPED, 'awb' => 'DEMO0000000011', 'status' => ShipmentStatus::DELIVERED, 'is_cod' => false,
            'printed_at' => now()->subDays(6), 'tracked_at' => now()->subDays(3), 'final_at' => now()->subDays(3)]);

        foreach (['Gilang Contoh', 'Hana Contoh', 'Indra Contoh', 'Kiki Contoh', 'Nina Contoh'] as $i => $name) {
            $leads[$name]->forceFill(['tracking_number' => 'DEMO000000000'.[1, 2, 4, 5, 7][$i]])->save();
        }
    }
}
