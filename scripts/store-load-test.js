// Toko online load test (Prompt AA). k6: https://k6.io
//
// ONLY for a test or staging environment, NEVER production: checkouts create real leads, hold stock and send
// WhatsApp messages. Run against a staging store with a test product, WhatsApp gateway and Everpro in sandbox.
//
//   STORE=https://quicker.staging.example PRODUCT=12 VARIANT=34 k6 run scripts/store-load-test.js
//
// Scenarios: shoppers browsing the cached public pages, and a burst of concurrent checkouts for one variant to
// see that stock never goes below zero (check the variant's stock and stock_movements afterwards). The checkout needs
// a signed form stamp: set STAMP to a fresh value printed by `php artisan tinker` on staging:
//   $t = now()->timestamp - 10; echo $t.'.'.substr(hash_hmac('sha256', 'lead-form-stamp:'.$t, config('app.key')), 0, 16);
// Per-phone and per-IP daily limits apply: raise STORE_ORDERS_PER_PHONE_PER_DAY, STORE_ORDERS_PER_IP_PER_DAY and
// STORE_CHECKOUT_PER_MINUTE on staging for the run, and put them back afterwards.
import http from 'k6/http';
import { check, sleep } from 'k6';

const STORE = __ENV.STORE;
const PRODUCT = Number(__ENV.PRODUCT || 0);
const VARIANT = __ENV.VARIANT ? Number(__ENV.VARIANT) : null;
const SLUG = __ENV.SLUG || '';

if (!STORE || /quicker\.id|jitulead\.id/i.test(STORE) && !__ENV.I_AM_ON_STAGING) {
    throw new Error('Set STORE to a staging store address. Production hosts are refused (set I_AM_ON_STAGING=1 only if this host really is staging).');
}

export const options = {
    scenarios: {
        browse: { executor: 'ramping-vus', exec: 'browse', startVUs: 0, stages: [{ duration: '30s', target: 50 }, { duration: '1m', target: 50 }, { duration: '15s', target: 0 }] },
        checkout: { executor: 'shared-iterations', exec: 'checkout', vus: Number(__ENV.CHECKOUT_VUS || 20), iterations: Number(__ENV.CHECKOUTS || 40), startTime: '20s' },
    },
    thresholds: {
        'http_req_duration{scenario:browse}': ['p(95)<800'],
        'http_req_failed{scenario:browse}': ['rate<0.01'],
    },
};

export function browse() {
    const pages = ['/', '/produk', SLUG ? `/produk/${SLUG}` : '/produk?urut=murah', '/tentang'];
    for (const path of pages) {
        const res = http.get(STORE + path);
        check(res, { 'page 200': (r) => r.status === 200 });
        sleep(Math.random() * 2);
    }
}

export function checkout() {
    const phone = '0812' + String(10000000 + ((__VU * 1000 + __ITER) % 89999999)).padStart(8, '0');
    const body = {
        k: `load-${__VU}-${__ITER}-${Date.now()}`,
        lf_ts: __ENV.STAMP,
        cart: [Object.assign({ p: PRODUCT, q: 1 }, VARIANT ? { v: VARIANT } : {})],
        bayar: 'transfer',
        kurir: __ENV.COURIER || undefined,
        f: {
            nama: 'Uji Beban ' + __VU,
            whatsapp: phone,
            alamat: { street: 'Jl. Uji No. 1', rt_rw: '001/002', kelurahan: 'Cihapit', kecamatan: 'Bandung Wetan', kota: 'Bandung', provinsi: 'Jawa Barat', kode_pos: '40114' },
        },
    };
    const res = http.post(`${STORE}/checkout`, JSON.stringify(body), { headers: { 'Content-Type': 'application/json', Accept: 'application/json' } });
    check(res, {
        'order placed or refused cleanly': (r) => r.status === 200 || r.status === 422 || r.status === 429,
        'never a server error': (r) => r.status < 500,
    });
}
