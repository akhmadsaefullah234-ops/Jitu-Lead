'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const crypto = require('node:crypto');
const { SessionManager } = require('../src/sessions');
const { createServer } = require('../src/server');
const { sign, deliver } = require('../src/webhook');
const { toInbound } = require('../src/whatsapp');

const KEY = 'k'.repeat(32);
const SID = 'abcdefgh12345678';
const HOOK = { webhook_url: 'https://crm.test/webhooks/whatsapp/gateway/x', signing_secret: 'sec' };

async function boot(extra = {}) {
  const dataDir = fs.mkdtempSync(path.join(os.tmpdir(), 'gw-'));
  const posted = [];
  const sockets = [];
  const connector = ({ authDir, handlers }) => {
    fs.mkdirSync(authDir, { recursive: true });
    const sent = [];
    const conn = { handlers, sent, presences: [], loggedOut: false, presence: async (jid, state) => conn.presences.push([jid, state]), sendMedia: async (jid, m) => (sent.push({ jid, media: m }), 'wamid.m' + sent.length), send: async (jid, text) => (sent.push({ jid, text }), 'wamid.' + sent.length), logout: async () => { conn.loggedOut = true; }, end() {} };
    sockets.push(conn);
    return conn;
  };
  const config = { apiKey: KEY, dataDir, maxSessions: 2, webhookTimeoutMs: 100, labelResyncDelayMs: 10, ...extra };
  const sessions = new SessionManager({ config, connector, post: async (p) => posted.push(p.payload), retryDelayMs: 5 });
  const server = createServer({ config, sessions });
  await new Promise((r) => server.listen(0, '127.0.0.1', r));
  const base = `http://127.0.0.1:${server.address().port}`;
  const call = (method, url, body, headers = {}) => fetch(base + url, { method, headers: { Authorization: `Bearer ${KEY}`, 'X-Session-Id': SID, 'Content-Type': 'application/json', ...headers }, body: body ? JSON.stringify(body) : undefined }).then(async (r) => ({ status: r.status, body: await r.json() }));

  return { call, posted, sockets, sessions, server, dataDir, close: () => server.close() };
}

test('menolak permintaan tanpa API key yang benar atau tanpa session id', async () => {
  const g = await boot();
  assert.equal((await g.call('GET', '/session', null, { Authorization: 'Bearer salah' })).status, 401);
  assert.equal((await g.call('GET', '/session', null, { 'X-Session-Id': '../x' })).status, 400);
  assert.equal((await fetch(`http://127.0.0.1:${g.server.address().port}/health`)).status, 200);
  g.close();
});

test('alur QR: start, ambil QR, terhubung, kirim pesan', async () => {
  const g = await boot();
  assert.deepEqual((await g.call('GET', '/session')).body, { status: 'disconnected' });
  assert.equal((await g.call('POST', '/session/start', HOOK)).body.status, 'qr_required');

  g.sockets[0].handlers.onQr('kode-qr');
  const qr = (await g.call('GET', '/session/qr')).body;
  assert.equal(qr.qr, 'kode-qr');
  assert.equal(qr.status, 'qr_required');

  assert.equal((await g.call('POST', '/messages', { to: '+6281234567890', type: 'text', text: 'Halo' })).status, 503);

  g.sockets[0].handlers.onOpen();
  assert.deepEqual((await g.call('GET', '/session/qr')).body, { status: 'connected' });
  assert.deepEqual(g.posted.at(-1), { event: 'session', status: 'connected' });

  const sent = await g.call('POST', '/messages', { to: '+6281234567890', type: 'text', text: 'Halo' });
  assert.equal(sent.body.id, 'wamid.1');
  assert.equal(g.sockets[0].sent[0].jid, '6281234567890@s.whatsapp.net');
  g.close();
});

test('pesan masuk dan status diteruskan ke CRM', async () => {
  const g = await boot();
  await g.call('POST', '/session/start', HOOK);
  g.sockets[0].handlers.onMessage({ id: 'm1', from: '6281234567890', type: 'text', text: 'Halo', name: 'Budi', timestamp: 1790000000 });
  g.sockets[0].handlers.onStatus({ id: 'wamid.1', status: 'read' });
  assert.deepEqual(g.posted, [
    { event: 'message', id: 'm1', from: '6281234567890', type: 'text', text: 'Halo', name: 'Budi', timestamp: 1790000000 },
    { event: 'status', id: 'wamid.1', status: 'read' },
  ]);
  g.close();
});

test('validasi: start butuh webhook, nomor dan pesan dicek, kapasitas dibatasi', async () => {
  const g = await boot();
  assert.equal((await g.call('POST', '/session/start', {})).status, 400);
  assert.equal((await g.call('POST', '/session/start', { webhook_url: 'ftp://x', signing_secret: 's' })).status, 400);
  await g.call('POST', '/session/start', HOOK);
  g.sockets[0].handlers.onOpen();
  assert.equal((await g.call('POST', '/messages', { to: 'abc', text: 'x' })).status, 400);
  assert.equal((await g.call('POST', '/messages', { to: '+62811111111', text: '   ' })).status, 400);
  await g.call('POST', '/session/start', HOOK, { 'X-Session-Id': 'sesi-dua-12345' });
  assert.equal((await g.call('POST', '/session/start', HOOK, { 'X-Session-Id': 'sesi-tiga-12345' })).status, 503);
  g.close();
});

test('POST /presence menampilkan "mengetik" di chat; status dan nomor dicek', async () => {
  const g = await boot();
  await g.call('POST', '/session/start', HOOK);
  assert.equal((await g.call('POST', '/presence', { to: '+6281234567890', state: 'composing' })).status, 503);

  g.sockets[0].handlers.onOpen();
  assert.deepEqual((await g.call('POST', '/presence', { to: '+6281234567890', state: 'composing' })).body, { ok: true });
  assert.deepEqual(g.sockets[0].presences, [['6281234567890@s.whatsapp.net', 'composing']]);
  assert.equal((await g.call('POST', '/presence', { to: '+6281234567890', state: 'online' })).status, 400);
  assert.equal((await g.call('POST', '/presence', { to: '08xx', state: 'paused' })).status, 400);
  assert.equal(g.sockets[0].sent.length, 0, 'tidak ada pesan yang terkirim');
  g.close();
});

test('connector: presence memanggil sendPresenceUpdate Baileys', async () => {
  const f = await fakeConnector();
  const calls = [];
  f.sock.sendPresenceUpdate = async (state, jid) => calls.push([state, jid]);
  await f.conn.presence('6281@s.whatsapp.net', 'composing');
  assert.deepEqual(calls, [['composing', '6281@s.whatsapp.net']]);
});

test('logout menghapus sesi dan datanya', async () => {
  const g = await boot();
  await g.call('POST', '/session/start', HOOK);
  g.sockets[0].handlers.onOpen();
  assert.equal((await g.call('POST', '/session/logout')).status, 200);
  assert.equal(g.sockets[0].loggedOut, true);
  assert.equal(fs.existsSync(path.join(g.dataDir, 'sessions', SID)), false);
  assert.equal((await g.call('GET', '/session')).body.status, 'disconnected');
  g.close();
});

test('perangkat dilepas dari HP (logout 401 / device_removed) = perlu scan ulang dengan alasannya; putus biasa mencoba lagi', async () => {
  const g = await boot();
  await g.call('POST', '/session/start', HOOK);
  g.sockets[0].handlers.onOpen();
  g.sockets[0].handlers.onClose({ loggedOut: false });
  await new Promise((r) => setTimeout(r, 30));
  assert.equal(g.sockets.length, 2, 'menyambung ulang memakai login yang tersimpan');

  g.sockets[1].handlers.onClose({ loggedOut: true });
  assert.deepEqual(g.posted.at(-1), { event: 'session', status: 'needs_relink', reason: 'perangkat tertaut dilepas dari HP' });
  assert.equal((await g.call('GET', '/session')).body.status, 'needs_relink');
  assert.equal(fs.existsSync(path.join(g.dataDir, 'sessions', SID, 'needs_relink')), true, 'diingat walau gateway restart');
  g.sockets[1].handlers.onClose({ loggedOut: true });
  assert.equal(g.posted.filter((p) => p.status === 'needs_relink').length, 1, 'sekali per kejadian');

  // Scan ulang memulai login baru.
  assert.equal((await g.call('POST', '/session/start', HOOK)).body.status, 'qr_required');
  assert.equal(g.sockets.length, 3);

  // Login yang belum pernah tersambung (QR belum di-scan) cukup dihapus, tanpa kabar perlu scan ulang.
  const other = 'sesi-baru-12345';
  await g.call('POST', '/session/start', HOOK, { 'X-Session-Id': other });
  g.sockets.at(-1).handlers.onClose({ loggedOut: true });
  assert.deepEqual(g.posted.at(-1), { event: 'session', status: 'disconnected' });
  assert.equal(fs.existsSync(path.join(g.dataDir, 'sessions', other)), false);
  g.close();
});

test('logout dari CRM tidak dilaporkan sebagai perangkat dilepas', async () => {
  const g = await boot();
  await g.call('POST', '/session/start', HOOK);
  const sock = g.sockets[0];
  sock.handlers.onOpen();
  sock.logout = async () => sock.handlers.onClose({ loggedOut: true });
  await g.call('POST', '/session/logout');
  assert.deepEqual(g.posted.map((p) => p.status), ['connected']);
  g.close();
});

test('sesi dipulihkan setelah gateway restart', async () => {
  const g = await boot();
  await g.call('POST', '/session/start', HOOK);
  g.sockets[0].handlers.onOpen();
  const second = new SessionManager({ config: { apiKey: KEY, dataDir: g.dataDir, maxSessions: 2 }, connector: () => ({ send: async () => 'x', logout: async () => {}, end() {} }), post: async () => {} });
  second.restore();
  assert.equal(second.sessions.has(SID), true);
  g.close();
});

test('webhook ditandatangani HMAC-SHA256 dan tidak diulang untuk penolakan tetap', async () => {
  const body = '{"a":1}';
  assert.equal(sign(body, 'sec'), 'sha256=' + crypto.createHmac('sha256', 'sec').update(body).digest('hex'));

  let calls = 0;
  const ok = await deliver({ url: 'https://x', secret: 's', payload: { event: 'x' }, fetchImpl: async (u, o) => { calls++; assert.ok(o.headers['X-Gateway-Signature'].startsWith('sha256=')); return { ok: false, status: 401 }; }, sleep: async () => {} });
  assert.equal(ok, false);
  assert.equal(calls, 1);

  let tries = 0;
  const retried = await deliver({ url: 'https://x', secret: 's', payload: { event: 'x' }, fetchImpl: async () => (++tries < 3 ? { ok: false, status: 502 } : { ok: true, status: 200 }), sleep: async () => {} });
  assert.equal(retried, true);
  assert.equal(tries, 3);
});

test('kirim gambar, video, dan dokumen lewat POST /messages; data rusak, jenis asing, dan ukuran berlebih ditolak', async () => {
  const g = await boot();
  await g.call('POST', '/session/start', HOOK);
  g.sockets[0].handlers.onOpen();
  const data = Buffer.from('PDFDATA').toString('base64');

  const doc = await g.call('POST', '/messages', { to: '+6281234567890', type: 'document', text: 'Price list', media: { mime_type: 'application/pdf', filename: 'harga.pdf', data } });
  assert.equal(doc.status, 200);
  assert.equal(doc.body.id, 'wamid.m1');
  assert.deepEqual(g.sockets[0].sent[0].media, { type: 'document', buffer: Buffer.from('PDFDATA'), mimetype: 'application/pdf', filename: 'harga.pdf', caption: 'Price list' });
  assert.equal(g.sockets[0].sent[0].jid, '6281234567890@s.whatsapp.net');

  assert.equal((await g.call('POST', '/messages', { to: '+6281234567890', type: 'image', media: { mime_type: 'image/png', data } })).status, 200);
  const video = await g.call('POST', '/messages', { to: '+6281234567890', type: 'video', text: 'Video tas', media: { mime_type: 'video/mp4', filename: 'tas.mp4', data } });
  assert.equal(video.status, 200);
  assert.deepEqual(g.sockets[0].sent[2].media, { type: 'video', buffer: Buffer.from('PDFDATA'), mimetype: 'video/mp4', filename: 'tas.mp4', caption: 'Video tas' });
  assert.equal((await g.call('POST', '/messages', { to: '+6281234567890', type: 'sticker', media: { mime_type: 'image/webp', data } })).status, 400);
  assert.equal((await g.call('POST', '/messages', { to: '+6281234567890', type: 'image', media: { mime_type: 'bukan mime', data } })).status, 400);
  assert.equal((await g.call('POST', '/messages', { to: '+6281234567890', type: 'image', media: { mime_type: 'image/png', data: '' } })).status, 400);
  assert.equal((await g.call('POST', '/messages', { to: 'abc', type: 'image', media: { mime_type: 'image/png', data } })).status, 400);
  g.close();
});

test('toInbound melewatkan grup, status, dan broadcast; pesan sendiri (dari HP) diteruskan sebagai from_me', () => {
  const base = { key: { id: 'a', remoteJid: '6281@s.whatsapp.net' }, message: { conversation: 'hi' }, pushName: 'Siti', messageTimestamp: 1790000001 };
  assert.equal(toInbound(base).from, '6281');
  assert.equal(toInbound(base).text, 'hi');
  assert.equal(toInbound(base).from_me, undefined);
  assert.equal(toInbound({ ...base, key: { ...base.key, remoteJid: '123@g.us' } }), null);

  const own = toInbound({ ...base, key: { ...base.key, fromMe: true }, pushName: 'Agensi Saya' });
  assert.deepEqual(own, { id: 'a', from: '6281', type: 'text', text: 'hi', name: null, timestamp: 1790000001, from_me: true });

  for (const jid of ['123@g.us', 'status@broadcast', '1717@broadcast', '1203@newsletter']) {
    assert.equal(toInbound({ ...base, key: { ...base.key, fromMe: true, remoteJid: jid } }), null, jid);
  }
});

test('classify pesan sendiri: nomor pelanggan dari remoteJidAlt, bukan senderPn (itu nomor kita); catatan ke diri sendiri dilewati', () => {
  const own = (key) => ({ key: { id: 'o', fromMe: true, ...key }, message: { conversation: 'Siap, saya kirim brosurnya' }, messageTimestamp: 1790000002 });
  assert.equal(classify(own({ remoteJid: '1234567890@lid', remoteJidAlt: '6281234567890@s.whatsapp.net', senderPn: '6289999999999@s.whatsapp.net' })).inbound.from, '6281234567890');
  assert.deepEqual(classify(own({ remoteJid: '1234567890@lid', senderPn: '6289999999999@s.whatsapp.net' })), { action: 'lookup', lid: '1234567890@lid', own: true });
  assert.equal(classify(own({ remoteJid: '6289999999999@s.whatsapp.net' }), '6289999999999').reason, 'catatan_sendiri');
  assert.equal(classify({ key: { id: 'x', fromMe: true, remoteJid: '6281@s.whatsapp.net' }, message: { protocolMessage: {} } }).reason, 'pesan_sistem');
});

// --- LID, dekripsi, kesehatan sesi, auth atomik ---

const { classify, connector } = require('../src/whatsapp');
const { useAtomicAuthState } = require('../src/authState');

const msgFrom = (over = {}) => ({ key: { id: 'm1', remoteJid: '1234567890@lid', remoteJidAlt: '6281234567890@s.whatsapp.net', ...over.key }, message: { conversation: 'Halo' }, pushName: 'Budi', messageTimestamp: 1790000000, ...over, key: { id: 'm1', remoteJid: '1234567890@lid', remoteJidAlt: '6281234567890@s.whatsapp.net', ...over.key } });

test('chat @lid: nomor HP diambil dari remoteJidAlt (Baileys 7) atau senderPn (Baileys 6)', () => {
  assert.equal(toInbound(msgFrom()).from, '6281234567890');
  assert.equal(toInbound(msgFrom({ key: { remoteJidAlt: undefined, senderPn: '6285550001111:7@s.whatsapp.net' } })).from, '6285550001111');
  assert.deepEqual(classify(msgFrom({ key: { remoteJidAlt: undefined } })), { action: 'lookup', lid: '1234567890@lid' });
});

test('classify: CIPHERTEXT tidak dibuang diam-diam, pesan sistem dan grup dilewati', () => {
  const cipher = { key: { id: 'c1', remoteJid: '1234567890@lid', remoteJidAlt: '6281@s.whatsapp.net' }, messageStubType: 2, messageStubParameters: ['No matching sessions found for message'] };
  assert.equal(classify(cipher).action, 'ciphertext');
  assert.deepEqual(classify({ ...cipher, key: { ...cipher.key, fromMe: true } }), { action: 'ciphertext', own: true });
  assert.equal(classify({ key: { id: 'x', remoteJid: '6281@s.whatsapp.net' } }).reason, 'tanpa_isi');
  assert.equal(classify({ key: { id: 'x', remoteJid: '6281@s.whatsapp.net' }, message: { protocolMessage: {} } }).reason, 'pesan_sistem');
  assert.equal(classify({ key: { id: 'x', remoteJid: '1@g.us' }, message: { conversation: 'a' } }).reason, 'bukan_chat_pribadi');
});

// Soket Baileys palsu: menguji connector asli (alur upsert, retry dekripsi, lookup LID) tanpa jaringan.
async function fakeConnector(extra = {}) {
  const { EventEmitter } = require('node:events');
  const real = await import('@whiskeysockets/baileys');
  const sock = Object.assign({ ev: new EventEmitter() }, { signalRepository: { lidMapping: { getPNForLID: async () => null } }, sentMessages: [], sendMessage: async (jid, content) => { const m = { key: { id: 'out' + sock.sentMessages.length, remoteJid: jid }, message: { conversation: content.text } }; sock.sentMessages.push(m); return m; }, end() {}, logout: async () => {} });
  const logs = [];
  const mk = (level) => (obj, text) => logs.push({ level, ...obj, text });
  const log = { debug: mk('debug'), info: mk('info'), warn: mk('warn'), error: mk('error'), child: () => log };
  const lib = { ...real, default: (cfg) => { sock.cfg = cfg; return sock; }, fetchLatestBaileysVersion: async () => ({ version: [2, 3000, 1] }), fetchLatestWaWebVersion: async () => null };
  const events = { messages: [], dec: [], closes: [], fails: 0, oks: 0, labels: [], links: [] };
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'gw-auth-'));
  const conn = connector({ log, decryptWaitMs: 40, lookupRetryMs: 5, loadLib: async () => lib, ...extra })({
    authDir: dir,
    handlers: { onQr() {}, onOpen() {}, onClose: (c) => events.closes.push(c), onMessage: (m) => events.messages.push(m), onStatus() {}, onDecryptOk: () => events.oks++, onDecryptFail: (f) => events.fails++,
      onLabel: (l) => events.labels.push(l), onLabelAssociation: (a) => events.links.push(a) },
  });
  await new Promise((r) => setTimeout(r, 50));

  return { sock, logs, events, conn, dir };
}

test('connector: pesan @lid diteruskan dengan nomor HP, riwayat (append) dan grup tidak', async () => {
  const f = await fakeConnector();
  f.sock.ev.emit('messages.upsert', { type: 'notify', messages: [msgFrom()] });
  f.sock.ev.emit('messages.upsert', { type: 'append', messages: [msgFrom({ key: { id: 'old' } })] });
  await new Promise((r) => setTimeout(r, 20));
  assert.equal(f.events.messages.length, 1);
  assert.equal(f.events.messages[0].from, '6281234567890');
  assert.equal(f.events.oks, 1);
});

test('connector: gambar diunduh dan dikirim ke CRM; gagal atau terlalu besar tidak menjatuhkan pesannya', async () => {
  const image = (id, extra = {}) => msgFrom({ key: { id }, message: { imageMessage: { mimetype: 'image/png', caption: 'rumahnya', ...extra } } });
  const f = await fakeConnector({ download: async (m) => { if (m.key.id === 'bad') throw new Error('mmg gone'); return Buffer.from('PNGDATA'); }, maxImageBytes: 100 });

  f.sock.ev.emit('messages.upsert', { type: 'notify', messages: [image('ok'), image('bad'), image('big', { fileLength: 5000 })] });
  await new Promise((r) => setTimeout(r, 40));

  const by = Object.fromEntries(f.events.messages.map((m) => [m.id, m]));
  assert.equal(by.ok.type, 'image');
  assert.equal(by.ok.text, 'rumahnya');
  assert.deepEqual(by.ok.media, { mime_type: 'image/png', bytes: 7, data: Buffer.from('PNGDATA').toString('base64') });
  assert.deepEqual(by.bad.media, { mime_type: 'image/png', error: 'download_failed' });
  assert.deepEqual(by.big.media, { mime_type: 'image/png', bytes: 5000, error: 'too_large' });
  assert.ok(f.logs.some((l) => l.level === 'warn' && l.id === 'bad' && /gagal diunduh/.test(l.text)));
});

test('connector: sendMedia mengirim gambar dengan keterangan dan dokumen dengan nama file', async () => {
  const f = await fakeConnector();
  const buffer = Buffer.from('x');
  const imageId = await f.conn.sendMedia('6281234567890@s.whatsapp.net', { type: 'image', buffer, mimetype: 'image/jpeg', filename: 'a.jpg', caption: 'Fasad' });
  const docId = await f.conn.sendMedia('6281234567890@s.whatsapp.net', { type: 'document', buffer, mimetype: 'application/pdf', filename: 'harga.pdf', caption: undefined });
  assert.equal(imageId, 'out0');
  assert.equal(docId, 'out1');
});

test('connector: sendMedia mengirim video MP4 sebagai video yang bisa diputar, bukan dokumen', async () => {
  const f = await fakeConnector();
  const contents = [];
  const send = f.sock.sendMessage;
  f.sock.sendMessage = async (jid, content) => (contents.push(content), send(jid, content));
  const buffer = Buffer.from('mp4');
  await f.conn.sendMedia('6281234567890@s.whatsapp.net', { type: 'video', buffer, mimetype: 'video/mp4', filename: 'tas.mp4', caption: 'Video tas' });
  assert.deepEqual(contents[0], { video: buffer, mimetype: 'video/mp4', caption: 'Video tas' });
  assert.equal(contents[0].document, undefined);
});

test('connector: CIPHERTEXT menunggu retry; bila terbaca, diteruskan; bila tidak, dicatat dan dihitung gagal', async () => {
  const f = await fakeConnector();
  const cipher = (id) => ({ key: { id, remoteJid: '1234567890@lid', remoteJidAlt: '6281234567890@s.whatsapp.net' }, messageStubType: 2, messageStubParameters: ['No matching sessions found for message'] });

  f.sock.ev.emit('messages.upsert', { type: 'notify', messages: [cipher('a')] });
  await new Promise((r) => setTimeout(r, 10));
  assert.equal(f.events.messages.length, 0);
  assert.ok(f.logs.some((l) => l.level === 'info' && l.id === 'a' && /menunggu kiriman ulang/.test(l.text)));

  // WhatsApp mengirim ulang pesan yang sama, kali ini terbaca
  f.sock.ev.emit('messages.upsert', { type: 'notify', messages: [msgFrom({ key: { id: 'a' } })] });
  await new Promise((r) => setTimeout(r, 70));
  assert.equal(f.events.messages.length, 1);
  assert.equal(f.events.fails, 0, 'pesan yang pulih tidak dihitung gagal');

  f.sock.ev.emit('messages.upsert', { type: 'notify', messages: [cipher('b')] });
  await new Promise((r) => setTimeout(r, 90));
  assert.equal(f.events.messages.length, 1);
  assert.equal(f.events.fails, 1);
  assert.ok(f.logs.some((l) => l.level === 'warn' && l.id === 'b' && /tetap tidak bisa dibuka/.test(l.text)));
});

test('connector: LID tanpa nomor di event dicari lewat lid-mapping; bila tetap tidak ada, dicatat (tidak diam)', async () => {
  const f = await fakeConnector();
  const lidOnly = msgFrom({ key: { id: 'l1', remoteJidAlt: undefined } });
  f.sock.signalRepository.lidMapping.getPNForLID = async () => '6289990001111:3@s.whatsapp.net';
  f.sock.ev.emit('messages.upsert', { type: 'notify', messages: [lidOnly] });
  await new Promise((r) => setTimeout(r, 30));
  assert.equal(f.events.messages[0].from, '6289990001111');

  f.sock.signalRepository.lidMapping.getPNForLID = async () => null;
  f.sock.ev.emit('messages.upsert', { type: 'notify', messages: [msgFrom({ key: { id: 'l2', remoteJidAlt: undefined } })] });
  await new Promise((r) => setTimeout(r, 40));
  assert.equal(f.events.messages.length, 1);
  assert.ok(f.logs.some((l) => l.level === 'warn' && l.id === 'l2' && /nomor HP pengirim tidak diketahui/.test(l.text)));
});

test('connector: pesan dari perangkat lain akun yang gagal dibuka dihitung; kode putus badSession berarti perlu scan ulang', async () => {
  const f = await fakeConnector();
  f.sock.ev.emit('messages.upsert', { type: 'notify', messages: [{ key: { id: 'o1', fromMe: true, remoteJid: '1234567890@lid' }, messageStubType: 2 }] });
  await new Promise((r) => setTimeout(r, 10));
  assert.equal(f.events.fails, 1);

  f.sock.ev.emit('connection.update', { connection: 'close', lastDisconnect: { error: Object.assign(new Error('Bad Session'), { output: { statusCode: 500 } }) } });
  assert.deepEqual(f.events.closes, [{ loggedOut: false, needsRelink: true }]);
});

test('connector: balasan dari aplikasi WhatsApp di HP diteruskan (teks dan gambar); kiriman gateway sendiri tidak', async () => {
  const f = await fakeConnector({ download: async () => Buffer.from('IMG') });
  f.sock.user = { id: '6289999999999:12@s.whatsapp.net' };
  const sentId = await f.conn.send('6281234567890@s.whatsapp.net', 'Dari CRM');
  const fromPhone = (id, message) => ({ key: { id, fromMe: true, remoteJid: '1234567890@lid', remoteJidAlt: '6281234567890@s.whatsapp.net' }, message, messageTimestamp: 1790000003 });

  f.sock.ev.emit('messages.upsert', { type: 'notify', messages: [
    fromPhone('hp1', { conversation: 'Halo, ini dari HP' }),
    fromPhone('hp2', { imageMessage: { mimetype: 'image/jpeg', caption: 'Denah' } }),
    fromPhone(sentId, { conversation: 'Dari CRM' }),
    { key: { id: 'self', fromMe: true, remoteJid: '6289999999999@s.whatsapp.net' }, message: { conversation: 'catatan' } },
  ] });
  f.sock.ev.emit('messages.upsert', { type: 'append', messages: [fromPhone('hp-old', { conversation: 'riwayat' })] });
  await new Promise((r) => setTimeout(r, 30));

  assert.deepEqual(f.events.messages.map((m) => m.id), ['hp1', 'hp2']);
  assert.ok(f.events.messages.every((m) => m.from_me === true && m.from === '6281234567890'));
  assert.deepEqual(f.events.messages[1].media, { mime_type: 'image/jpeg', bytes: 3, data: Buffer.from('IMG').toString('base64') });
});

test('connector: pesan keluar disimpan untuk getMessage (kirim ulang atas permintaan WhatsApp)', async () => {
  const f = await fakeConnector();
  const id = await f.conn.send('6281234567890@s.whatsapp.net', 'Halo');
  assert.deepEqual(await f.sock.cfg.getMessage({ id }), { conversation: 'Halo' });
});

test('sesi tidak sehat: gagal buka pesan berturut-turut mengirim needs_relink, mengunci sesi, dan scan ulang membersihkan login', async () => {
  const g = await boot();
  await g.call('POST', '/session/start', HOOK);
  g.sockets[0].handlers.onOpen();
  fs.writeFileSync(path.join(g.dataDir, 'sessions', SID, 'auth', 'creds.json'), '{}');

  g.sockets[0].handlers.onDecryptFail({});
  g.sockets[0].handlers.onDecryptFail({});
  g.sockets[0].handlers.onDecryptOk(); // pesan berhasil: hitungan mulai dari nol
  g.sockets[0].handlers.onDecryptFail({});
  g.sockets[0].handlers.onDecryptFail({});
  assert.equal(g.posted.filter((p) => p.status === 'needs_relink').length, 0);

  g.sockets[0].handlers.onDecryptFail({});
  const event = g.posted.at(-1);
  assert.equal(event.event, 'session');
  assert.equal(event.status, 'needs_relink');
  assert.match(event.reason, /3 pesan/);
  assert.equal((await g.call('GET', '/session')).body.status, 'needs_relink');
  assert.equal((await g.call('POST', '/messages', { to: '+62811111111', text: 'x' })).status, 503);

  // restart gateway: tidak memakai login rusak
  const second = new SessionManager({ config: { apiKey: KEY, dataDir: g.dataDir, maxSessions: 2 }, connector: () => assert.fail('tidak boleh membuka sesi rusak'), post: async () => {} });
  second.restore();
  assert.equal(second.status(SID), 'needs_relink');

  // CRM menekan "Scan QR": login lama dibuang, sesi baru menunggu QR
  assert.equal((await g.call('POST', '/session/start', HOOK)).body.status, 'qr_required');
  assert.equal(fs.existsSync(path.join(g.dataDir, 'sessions', SID, 'auth', 'creds.json')), false);
  assert.equal(fs.existsSync(path.join(g.dataDir, 'sessions', SID, 'needs_relink')), false);
  assert.equal(g.sockets.length, 2);
  g.close();
});

test('putus dengan badSession langsung needs_relink', async () => {
  const g = await boot();
  await g.call('POST', '/session/start', HOOK);
  g.sockets[0].handlers.onClose({ loggedOut: false, needsRelink: true });
  assert.equal(g.posted.at(-1).status, 'needs_relink');
  await new Promise((r) => setTimeout(r, 30));
  assert.equal(g.sockets.length, 1, 'tidak mencoba menyambung ulang dengan login rusak');
  g.close();
});

test('auth state atomik: tulis lewat berkas sementara, sisa .tmp dibuang, creds punya cadangan', async () => {
  const real = await import('@whiskeysockets/baileys');
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'gw-atomic-'));
  fs.writeFileSync(path.join(dir, 'session-x.json.123.tmp'), '{"setengah');

  const a = await useAtomicAuthState(dir, real);
  assert.equal(fs.existsSync(path.join(dir, 'session-x.json.123.tmp')), false);

  await a.saveCreds();
  await a.state.keys.set({ session: { '6281.0': { k: Buffer.from('rahasia') } }, 'lid-mapping': { '6281': '1234@lid' } });
  assert.ok(fs.existsSync(path.join(dir, 'creds.json')));
  assert.equal(fs.readdirSync(dir).some((f) => f.endsWith('.tmp')), false);
  assert.equal(fs.statSync(path.join(dir, 'creds.json')).mode & 0o777, 0o640);

  await a.saveCreds();
  assert.ok(fs.existsSync(path.join(dir, 'creds.json.bak')));

  // dibaca ulang: sama persis, termasuk Buffer; berkas lid-mapping ada
  const b = await useAtomicAuthState(dir, real);
  assert.deepEqual(b.state.creds.noiseKey.private, a.state.creds.noiseKey.private);
  assert.equal((await b.state.keys.get('session', ['6281.0']))['6281.0'].k.toString(), 'rahasia');
  assert.equal((await b.state.keys.get('lid-mapping', ['6281']))['6281'], '1234@lid');

  // creds.json rusak (mis. disk bermasalah): pulih dari cadangan
  fs.writeFileSync(path.join(dir, 'creds.json'), '{rusak');
  const c = await useAtomicAuthState(dir, real);
  assert.deepEqual(c.state.creds.noiseKey.private, a.state.creds.noiseKey.private);

  // penghapusan kunci
  await a.state.keys.set({ session: { '6281.0': null } });
  assert.equal(fs.existsSync(path.join(dir, 'session-6281.0.json')), false);
});

test('login lama (dibuat gateway sebelum Baileys 7) ditandai perlu scan ulang saat restart dan CRM diberi tahu', async () => {
  const dataDir = fs.mkdtempSync(path.join(os.tmpdir(), 'gw-legacy-'));
  const dir = path.join(dataDir, 'sessions', SID);
  fs.mkdirSync(path.join(dir, 'auth'), { recursive: true });
  fs.writeFileSync(path.join(dir, 'meta.json'), JSON.stringify(HOOK));
  fs.writeFileSync(path.join(dir, 'auth', 'creds.json'), JSON.stringify({ registered: true }));

  // sesi yang baru menunggu QR (belum pernah terhubung) tidak dianggap rusak
  const pendingId = 'menunggu-qr-1234';
  fs.mkdirSync(path.join(dataDir, 'sessions', pendingId, 'auth'), { recursive: true });
  fs.writeFileSync(path.join(dataDir, 'sessions', pendingId, 'meta.json'), JSON.stringify(HOOK));
  fs.writeFileSync(path.join(dataDir, 'sessions', pendingId, 'auth', 'creds.json'), JSON.stringify({ registered: false }));

  const posted = [];
  const opened = [];
  const m = new SessionManager({ config: { apiKey: KEY, dataDir, maxSessions: 5 }, connector: ({ authDir }) => (opened.push(authDir), { send: async () => 'x', logout: async () => {}, end() {} }), post: async (p) => posted.push(p.payload) });
  m.restore();

  assert.equal(m.status(SID), 'needs_relink');
  assert.equal(posted.filter((p) => p.status === 'needs_relink').length, 1);
  assert.equal(m.status(pendingId), 'qr_required');
  assert.equal(opened.length, 1);

  // setelah terhubung dengan pustaka baru, restart berikutnya memakai login itu
  const g = await boot();
  await g.call('POST', '/session/start', HOOK);
  fs.writeFileSync(path.join(g.dataDir, 'sessions', SID, 'auth', 'creds.json'), JSON.stringify({ registered: true }));
  g.sockets[0].handlers.onOpen();
  const again = new SessionManager({ config: { apiKey: KEY, dataDir: g.dataDir, maxSessions: 2 }, connector: () => ({ send: async () => 'x', logout: async () => {}, end() {} }), post: async () => assert.fail('tidak boleh menandai rusak') });
  again.restore();
  assert.notEqual(again.status(SID), 'needs_relink');
  g.close();
});

test('berkas sesi bisa dibaca grup (0640) agar backup CRM bisa membacanya, tidak terbuka untuk orang lain', async () => {
  const g = await boot();
  await g.call('POST', '/session/start', HOOK);
  g.sockets[0].handlers.onOpen();

  try {
    const dir = path.join(g.dataDir, 'sessions', SID);
    for (const file of ['meta.json', 'baileys7']) {
      const mode = fs.statSync(path.join(dir, file)).mode & 0o777;
      assert.equal(mode & 0o040, 0o040, `${file} harus bisa dibaca grup`);
      assert.equal(mode & 0o007, 0, `${file} tidak boleh terbuka untuk orang lain`);
    }
  } finally {
    g.close();
  }
});

test('permissions.sh: folder 2750, berkas 0640 (termasuk yang lama 0600), ACL dibersihkan', () => {
  const { execFileSync } = require('node:child_process');
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'gw-perm-'));
  const auth = path.join(root, 'sessions', SID, 'auth');
  fs.mkdirSync(auth, { recursive: true, mode: 0o700 });
  fs.writeFileSync(path.join(auth, 'creds.json'), '{}', { mode: 0o600 });
  fs.writeFileSync(path.join(root, 'sessions', SID, 'meta.json'), '{}', { mode: 0o600 });
  const group = execFileSync('id', ['-gn']).toString().trim();

  execFileSync('bash', ['-c', 'source "$1"; normalize_data_perms "$2" "$3"', '_', path.join(__dirname, '..', 'permissions.sh'), root, group]);

  const mode = (p) => fs.statSync(p).mode & 0o7777;
  assert.equal(mode(root), 0o2750);
  assert.equal(mode(auth), 0o2750);
  assert.equal(mode(path.join(auth, 'creds.json')), 0o640);
  assert.equal(mode(path.join(root, 'sessions', SID, 'meta.json')), 0o640);
});

test('iklan Click-to-WhatsApp: externalAdReply dari pesan pertama dikirim sebagai referral', () => {
  const ad = {
    key: { id: 'ad1', remoteJid: '6281234567890@s.whatsapp.net' },
    pushName: 'Rina',
    messageTimestamp: 1700000000,
    message: {
      extendedTextMessage: {
        text: 'Halo, saya mau tanya raket ini',
        contextInfo: {
          externalAdReply: {
            title: 'Raket Badminton Capra Promo', body: 'Diskon 30% minggu ini', sourceType: 'ad', sourceId: '120210000000001',
            sourceUrl: 'https://fb.me/abc', ctwaClid: 'Afc_123', thumbnailUrl: 'https://scontent.example/t.jpg', thumbnail: Buffer.from('x'),
          },
        },
      },
    },
  };

  assert.deepEqual(toInbound(ad).referral, {
    source_id: '120210000000001', source_type: 'ad', source_url: 'https://fb.me/abc', headline: 'Raket Badminton Capra Promo',
    body: 'Diskon 30% minggu ini', ctwa_clid: 'Afc_123', thumbnail_url: 'https://scontent.example/t.jpg',
  });
  assert.equal(toInbound(ad).text, 'Halo, saya mau tanya raket ini');

  const plain = { ...ad, message: { conversation: 'halo' } };
  assert.equal(toInbound(plain).referral, undefined, 'pesan biasa tanpa referral');
  const own = { ...ad, key: { ...ad.key, fromMe: true } };
  assert.equal(toInbound(own).referral, undefined, 'pesan sendiri tidak membawa iklan');
  const empty = { ...ad, message: { extendedTextMessage: { text: 'x', contextInfo: { externalAdReply: { sourceType: 'ad' } } } } };
  assert.equal(toInbound(empty).referral, undefined, 'tanpa data iklan yang berarti');
});

// ---- Label WhatsApp Business (uji coba) ----------------------------------------------------------------------

test('label: dicari tanpa beda huruf, padanan bahasa Inggris, yang terhapus tidak dihitung', () => {
  const { findLabel, isBusiness } = require('../src/labels');
  const labels = [
    { id: '1', name: 'Pelanggan baru', color: 0 },
    { id: '2', name: 'New order', color: 1 },
    { id: '3', name: 'Lunas', color: 2, deleted: true },
    { id: '4', name: 'Paid', color: 3 },
    { id: '5', name: 'Lead', color: 4 },
    { id: '6', name: '  PROSPEK ', color: 5 },
  ];
  assert.equal(findLabel(labels, 'Prospek').id, '6', 'nama persis menang atas padanannya');
  assert.equal(findLabel(labels, 'order baru').id, '2', 'Order baru = New order');
  assert.equal(findLabel(labels, 'Lunas').id, '4', 'Lunas yang terhapus dilewati, Paid dipakai');
  assert.equal(findLabel(labels, 'Lead').id, '5');
  assert.equal(findLabel(labels, 'Penting'), null);
  assert.equal(findLabel([], 'Prospek'), null);
  assert.deepEqual([isBusiness('smba'), isBusiness('smbi'), isBusiness('android'), isBusiness(undefined)], [true, true, false, null]);
});

test('label: GET /sessions/:id/labels dan POST chat-labels memasang label; tak dikenal, bukan bisnis, dan nomor salah ditolak', async () => {
  const g = await boot();
  await g.call('POST', '/session/start', HOOK);
  const sock = g.sockets[0];
  const added = [];
  let platform = 'smba';
  Object.assign(sock, { addChatLabel: async (jid, labelId) => added.push([jid, labelId]), platform: () => platform });
  const logs = [];
  g.sessions.log = { info: (o, t) => logs.push({ ...o, t }), warn() {}, error() {} };

  assert.equal((await g.call('POST', `/sessions/${SID}/chat-labels`, { phone: '+6281234567890', label: 'Prospek' })).status, 503, 'belum terhubung');
  sock.handlers.onOpen();
  sock.handlers.onLabel({ id: '5', name: 'Lead', color: 4, deleted: false });
  sock.handlers.onLabel({ id: '7', name: 'Order baru', color: 2, deleted: false });
  sock.handlers.onLabel({ id: '9', name: 'Lama', color: 1, deleted: true });

  assert.deepEqual((await g.call('GET', `/sessions/${SID}/labels`, null, { 'X-Session-Id': '' })).body, { labels: [{ id: '5', name: 'Lead', color: 4 }, { id: '7', name: 'Order baru', color: 2 }] });
  assert.equal((await g.call('GET', `/sessions/${SID}/labels`, null, { 'X-Session-Id': 'lainnya12345678' })).status, 400, 'header dan path harus cocok');

  const ok = await g.call('POST', `/sessions/${SID}/chat-labels`, { phone: '+6281234567890', label: 'prospek' });
  assert.deepEqual([ok.status, ok.body], [200, { label: { id: '5', name: 'Lead' }, already: false }]);
  assert.deepEqual(added, [['6281234567890@s.whatsapp.net', '5']]);
  assert.deepEqual((await g.call('POST', `/sessions/${SID}/chat-labels`, { phone: '+6281234567890', label: 'Prospek' })).body.already, true);
  assert.equal(added.length, 1, 'label yang sudah terpasang tidak dipasang lagi');

  assert.deepEqual((await g.call('POST', `/sessions/${SID}/chat-labels`, { phone: '+6281234567890', label: 'Lunas' })).body, { error: 'label_not_found' });
  assert.equal((await g.call('POST', `/sessions/${SID}/chat-labels`, { phone: '0812', label: 'Prospek' })).status, 400);
  platform = 'android';
  const personal = await g.call('POST', `/sessions/${SID}/chat-labels`, { phone: '+6281234567890', label: 'Order baru' });
  assert.deepEqual([personal.status, personal.body], [422, { error: 'not_business' }]);
  assert.equal(added.length, 1, 'tidak pernah membuat label baru atau memasang di akun pribadi');

  assert.deepEqual(logs.filter((l) => l.label).map((l) => [l.chat, l.label]), [['…7890', 'Lead']], 'log hanya 4 digit terakhir dan nama label');
  assert.deepEqual(logs.filter((l) => l.t === 'sesi WhatsApp tersambung').map((l) => l.id), [SID], 'status koneksi tetap tercatat');

  // Label diingat di disk: setelah restart tetap dikenal.
  const again = new SessionManager({ config: { apiKey: KEY, dataDir: g.dataDir, maxSessions: 2, webhookTimeoutMs: 100 }, connector: () => ({}), post: async () => {} });
  again.restore();
  assert.deepEqual(again.labels(SID).map((l) => l.name), ['Lead', 'Order baru']);
  g.close();
});

test('connector: labels.edit dan labels.association diteruskan; addChatLabel memanggil Baileys', async () => {
  const f = await fakeConnector();
  f.sock.ev.emit('labels.edit', { id: '5', name: 'Prospek', color: 4, deleted: false });
  f.sock.ev.emit('labels.association', { type: 'add', association: { type: 'label_jid', chatId: '6281@s.whatsapp.net', labelId: '5' } });
  f.sock.ev.emit('labels.association', { type: 'add', association: { type: 'label_message', chatId: '6281@s.whatsapp.net', messageId: 'm', labelId: '5' } });
  assert.deepEqual(f.events.labels, [{ id: '5', name: 'Prospek', color: 4, deleted: false }]);
  assert.deepEqual(f.events.links, [{ type: 'add', chatId: '6281@s.whatsapp.net', labelId: '5' }], 'label pada pesan diabaikan');

  const calls = [];
  f.sock.addChatLabel = async (jid, id) => calls.push([jid, id]);
  f.sock.authState = { creds: { platform: 'smbi' } };
  await f.conn.addChatLabel('6281@s.whatsapp.net', '5');
  assert.deepEqual(calls, [['6281@s.whatsapp.net', '5']]);
  assert.equal(f.conn.platform(), 'smbi');
});

test('label: POST /sessions/:id/labels/resync meminta semua label lagi, paling sering 1x per 10 menit; yang tak dilaporkan lagi dianggap terhapus', async () => {
  const g = await boot({ labelResyncDelayMs: 60000 });
  await g.call('POST', '/session/start', HOOK);
  const sock = g.sockets[0];
  let calls = 0;
  sock.resyncLabels = async () => {
    calls++;
    sock.handlers.onLabel({ id: '1', name: 'Prospek', color: 1, deleted: false });
    sock.handlers.onLabel({ id: '2', name: 'Order baru', color: 2, deleted: false });
  };
  assert.equal((await g.call('POST', `/sessions/${SID}/labels/resync`)).status, 503, 'belum terhubung');
  sock.handlers.onOpen();
  sock.handlers.onLabel({ id: '9', name: 'Lama', color: 0, deleted: false });

  const first = await g.call('POST', `/sessions/${SID}/labels/resync`);
  assert.deepEqual([first.status, first.body], [200, { labels: [{ id: '1', name: 'Prospek', color: 1 }, { id: '2', name: 'Order baru', color: 2 }], resynced: true }]);
  const second = await g.call('POST', `/sessions/${SID}/labels/resync`);
  assert.equal(second.body.resynced, false);
  assert.ok(second.body.retry_after > 590 && second.body.retry_after <= 600);
  assert.equal(second.body.labels.length, 2);
  assert.equal(calls, 1, 'tidak lebih dari sekali per 10 menit');
  assert.deepEqual(JSON.parse(fs.readFileSync(path.join(g.dataDir, 'sessions', SID, 'labels.json'), 'utf8')).map((l) => l.name), ['Lama', 'Prospek', 'Order baru']);
  assert.deepEqual(g.posted.map((p) => p.event), ['session'], 'tidak ada pesan atau kontak yang ikut dikirim');

  g.sessions.get(SID).resyncAt = 0;
  sock.resyncLabels = async () => { throw new Error('timeout'); };
  assert.deepEqual((await g.call('POST', `/sessions/${SID}/labels/resync`)).body, { error: 'resync_failed' });
  g.close();
});

test('label: resync otomatis sekali saat tersambung bila belum ada label; tidak untuk nomor yang sudah punya label atau akun pribadi', async () => {
  const g = await boot();
  await g.call('POST', '/session/start', HOOK);
  const sock = g.sockets[0];
  let calls = 0;
  sock.platform = () => 'smba';
  sock.resyncLabels = async () => { calls++; sock.handlers.onLabel({ id: '1', name: 'Prospek', color: 1 }); };
  sock.handlers.onOpen();
  await new Promise((r) => setTimeout(r, 40));
  assert.equal(calls, 1);
  assert.deepEqual(g.sessions.labels(SID).map((l) => l.name), ['Prospek']);

  // Tersambung lagi: label sudah ada, tidak diminta lagi.
  sock.handlers.onOpen();
  await new Promise((r) => setTimeout(r, 40));
  assert.equal(calls, 1);

  // Akun pribadi: tidak punya label, tidak diminta.
  const other = 'sesi-pribadi-123';
  await g.call('POST', '/session/start', HOOK, { 'X-Session-Id': other });
  const personal = g.sockets.at(-1);
  let personalCalls = 0;
  personal.platform = () => 'android';
  personal.resyncLabels = async () => { personalCalls++; };
  personal.handlers.onOpen();
  await new Promise((r) => setTimeout(r, 40));
  assert.equal(personalCalls, 0);
  g.close();
});

test('connector: resyncLabels mengosongkan versi app state lalu meminta 5 koleksi dari awal; device_removed = logout', async () => {
  const f = await fakeConnector({ flushWaitMs: 1 });
  const sets = [];
  const resyncs = [];
  f.sock.authState = { creds: {}, keys: { set: async (d) => sets.push(d) } };
  f.sock.resyncAppState = async (names, initial) => resyncs.push([names, initial]);
  await f.conn.resyncLabels();
  const names = ['regular', 'regular_low', 'regular_high', 'critical_block', 'critical_unblock_low'];
  assert.deepEqual(sets, [{ 'app-state-sync-version': Object.fromEntries(names.map((n) => [n, null])) }]);
  assert.deepEqual(resyncs, [[names, true]]);

  const err = Object.assign(new Error('Stream Errored (conflict)'), { output: { statusCode: 440 }, data: { tag: 'conflict', attrs: { type: 'device_removed' } } });
  f.sock.ev.emit('connection.update', { connection: 'close', lastDisconnect: { error: err } });
  assert.equal(f.events.closes.at(-1).loggedOut, true);
});

// --- Voice note, stiker, video, lokasi, kontak, reaksi ---

test('typeOf: stiker, lokasi, kontak, reaksi, video bulat dan pesan berbungkus dikenali (bukan unsupported)', () => {
  const { typeOf } = require('../src/whatsapp');
  assert.equal(typeOf({ stickerMessage: { mimetype: 'image/webp' } }), 'sticker');
  assert.equal(typeOf({ locationMessage: { degreesLatitude: -6.2, degreesLongitude: 106.8 } }), 'location');
  assert.equal(typeOf({ liveLocationMessage: { degreesLatitude: -6.2, degreesLongitude: 106.8 } }), 'location');
  assert.equal(typeOf({ contactMessage: { displayName: 'A' } }), 'contacts');
  assert.equal(typeOf({ contactsArrayMessage: { contacts: [] } }), 'contacts');
  assert.equal(typeOf({ reactionMessage: { key: { id: 'X' }, text: '👍' } }), 'reaction');
  assert.equal(typeOf({ ptvMessage: { mimetype: 'video/mp4' } }), 'video');
  assert.equal(typeOf({ audioMessage: { ptt: true } }), 'audio');
  assert.equal(typeOf({ ephemeralMessage: { message: { audioMessage: { ptt: true } } } }), 'audio');
  assert.equal(typeOf({ viewOnceMessageV2: { message: { imageMessage: {} } } }), 'image');
  assert.equal(typeOf({ pollCreationMessage: {} }), 'unsupported');
});

test('toInbound: lokasi, kontak (nomor dari vCard) dan reaksi dikirim sebagai data, reaksi tidak lagi dianggap pesan sistem', () => {
  const at = (message) => toInbound(msgFrom({ key: { id: 'd1' }, message }));

  assert.deepEqual(at({ locationMessage: { degreesLatitude: -6.2, degreesLongitude: 106.81, name: 'Rumah Budi', address: 'Jl. Melati 3, Bekasi' } }).location,
    { latitude: -6.2, longitude: 106.81, name: 'Rumah Budi', address: 'Jl. Melati 3, Bekasi' });
  assert.equal(at({ liveLocationMessage: { degreesLatitude: -6.2, degreesLongitude: 106.81 } }).location.live, true);
  assert.equal(at({ locationMessage: { degreesLatitude: 500, degreesLongitude: 1 } }).location, undefined);

  const vcard = 'BEGIN:VCARD\nVERSION:3.0\nFN:Siti Aminah\nitem1.TEL;waid=6281234567890:+62 812-3456-7890\nTEL;type=HOME:021 555 1234\nEND:VCARD';
  assert.deepEqual(at({ contactMessage: { displayName: 'Siti', vcard } }).contacts, [{ name: 'Siti', phones: ['6281234567890', '0215551234'] }]);
  assert.deepEqual(at({ contactsArrayMessage: { contacts: [{ vcard }, { displayName: 'Tanpa nomor' }] } }).contacts, [{ name: 'Siti Aminah', phones: ['6281234567890', '0215551234'] }, { name: 'Tanpa nomor', phones: [] }]);

  const reaction = at({ reactionMessage: { key: { id: '3EB0ABC', remoteJid: '6281234567890@s.whatsapp.net', fromMe: true }, text: '👍' } });
  assert.equal(reaction.type, 'reaction');
  assert.deepEqual(reaction.reaction, { message_id: '3EB0ABC', emoji: '👍' });
  assert.equal(at({ reactionMessage: { key: { id: '3EB0ABC' }, text: '' } }).reaction.emoji, '', 'reaksi yang ditarik');
  assert.equal(classify(msgFrom({ message: { reactionMessage: { key: { id: 'x' }, text: '❤' } } })).action, 'forward');
});

test('connector: voice note, stiker dan video diunduh dengan mimetype, durasi, ptt dan animasi; batas ukuran per jenis', async () => {
  const at = (id, message) => msgFrom({ key: { id }, message });
  const f = await fakeConnector({ download: async (m) => Buffer.from('DATA-' + m.key.id) });

  f.sock.ev.emit('messages.upsert', { type: 'notify', messages: [
    at('vn', { audioMessage: { mimetype: 'audio/ogg; codecs=opus', seconds: 23, ptt: true, fileLength: 9 } }),
    at('au', { audioMessage: { mimetype: 'audio/mpeg', seconds: 200 } }),
    at('st', { stickerMessage: { mimetype: 'image/webp', isAnimated: true } }),
    at('vd', { videoMessage: { mimetype: 'video/mp4', seconds: 12, caption: 'tampak depan' } }),
    at('vn-big', { audioMessage: { mimetype: 'audio/ogg; codecs=opus', ptt: true, seconds: 900, fileLength: 17 * 1024 * 1024 } }),
    at('st-big', { stickerMessage: { mimetype: 'image/webp', fileLength: 2 * 1024 * 1024 } }),
    at('vd-big', { videoMessage: { mimetype: 'video/mp4', fileLength: 20 * 1024 * 1024 } }),
  ] });
  await new Promise((r) => setTimeout(r, 40));

  const by = Object.fromEntries(f.events.messages.map((m) => [m.id, m]));
  const b64 = (id) => Buffer.from('DATA-' + id).toString('base64');
  assert.deepEqual(by.vn.media, { mime_type: 'audio/ogg; codecs=opus', bytes: 7, seconds: 23, ptt: true, data: b64('vn') });
  assert.equal(by.vn.type, 'audio');
  assert.deepEqual(by.au.media, { mime_type: 'audio/mpeg', bytes: 7, seconds: 200, ptt: false, data: b64('au') });
  assert.deepEqual(by.st.media, { mime_type: 'image/webp', bytes: 7, animated: true, data: b64('st') });
  assert.equal(by.st.type, 'sticker');
  assert.deepEqual(by.vd.media, { mime_type: 'video/mp4', bytes: 7, seconds: 12, data: b64('vd') });
  assert.equal(by.vd.text, 'tampak depan');
  assert.equal(by['vn-big'].media.error, 'too_large');
  assert.equal(by['vn-big'].media.ptt, true);
  assert.equal(by['st-big'].media.error, 'too_large');
  assert.equal(by['vd-big'].media.error, 'too_large');
});

test('connector: unduhan media yang ternyata melebihi batas atau gagal tetap meneruskan pesannya', async () => {
  const f = await fakeConnector({ download: async (m) => { if (m.key.id === 'bad') throw new Error('gone'); return Buffer.alloc(2000); }, maxBytes: { sticker: 1000 } });
  f.sock.ev.emit('messages.upsert', { type: 'notify', messages: [
    msgFrom({ key: { id: 'big' }, message: { stickerMessage: { mimetype: 'image/webp' } } }),
    msgFrom({ key: { id: 'bad' }, message: { audioMessage: { ptt: true, seconds: 4 } } }),
  ] });
  await new Promise((r) => setTimeout(r, 30));
  const by = Object.fromEntries(f.events.messages.map((m) => [m.id, m]));
  assert.deepEqual(by.big.media, { mime_type: 'image/webp', bytes: 2000, animated: false, error: 'too_large' });
  assert.deepEqual(by.bad.media, { mime_type: 'audio/ogg', seconds: 4, ptt: true, error: 'download_failed' });
});

test('connector: file di atas batas webhook disimpan di gateway (fetch: true); tanpa tempat simpan dianggap terlalu besar', async () => {
  const f = await fakeConnector({ download: async () => Buffer.alloc(3000, 1), inlineMaxBytes: 1000 });
  // fakeConnector has no keepMedia handler: the file cannot wait, so the CRM is told it was too big
  f.sock.ev.emit('messages.upsert', { type: 'notify', messages: [msgFrom({ key: { id: 'v1' }, message: { videoMessage: { mimetype: 'video/mp4', seconds: 30 } } })] });
  await new Promise((r) => setTimeout(r, 30));
  assert.equal(f.events.messages[0].media.error, 'too_large');
});

test('sesi: video besar menunggu di gateway dan bisa diambil CRM lewat GET /media/:id (hanya sesi pemiliknya)', async () => {
  const g = await boot();
  await g.call('POST', '/session/start', HOOK);
  const buffer = Buffer.from('VIDEO-BYTES');
  assert.equal(await g.sockets[0].handlers.keepMedia('3EB0VIDEO1', buffer), true);
  assert.equal(await g.sockets[0].handlers.keepMedia('../escape', buffer), false);

  const port = g.server.address().port;
  const get = (url, sid = SID) => fetch(`http://127.0.0.1:${port}${url}`, { headers: { Authorization: `Bearer ${KEY}`, 'X-Session-Id': sid } });
  const ok = await get('/media/3EB0VIDEO1');
  assert.equal(ok.status, 200);
  assert.equal(Buffer.from(await ok.arrayBuffer()).toString(), 'VIDEO-BYTES');
  assert.equal((await get('/media/3EB0VIDEO1', 'zzzzzzzz12345678')).status, 404);
  assert.equal((await get('/media/TIDAKADA')).status, 404);
  assert.equal((await fetch(`http://127.0.0.1:${port}/media/3EB0VIDEO1`, { headers: { 'X-Session-Id': SID } })).status, 401);

  // Files older than a day are removed
  const old = path.join(g.sessions.mediaDir(SID), '3EB0VIDEO1');
  fs.utimesSync(old, new Date(Date.now() - 2 * 86400000), new Date(Date.now() - 2 * 86400000));
  assert.equal((await get('/media/3EB0VIDEO1')).status, 404);
  await g.sessions.pruneMedia(SID);
  assert.equal(fs.existsSync(old), false);
  g.close();
});

test('connector: dengan keepMedia, file besar dikirim sebagai fetch: true tanpa data', async () => {
  const { EventEmitter } = require('node:events');
  const real = await import('@whiskeysockets/baileys');
  const sock = { ev: new EventEmitter(), signalRepository: { lidMapping: { getPNForLID: async () => null } }, end() {} };
  const lib = { ...real, default: () => sock, fetchLatestBaileysVersion: async () => ({ version: [2, 3000, 1] }), fetchLatestWaWebVersion: async () => null };
  const log = { debug() {}, info() {}, warn() {}, error() {}, child: () => log };
  const got = [];
  const kept = [];
  connector({ log, loadLib: async () => lib, download: async () => Buffer.alloc(3000, 2), inlineMaxBytes: 1000 })({
    authDir: fs.mkdtempSync(path.join(os.tmpdir(), 'gw-auth-')),
    handlers: { onQr() {}, onOpen() {}, onClose() {}, onStatus() {}, onMessage: (m) => got.push(m), keepMedia: async (id, buf) => (kept.push([id, buf.length]), true) },
  });
  await new Promise((r) => setTimeout(r, 50));
  sock.ev.emit('messages.upsert', { type: 'notify', messages: [msgFrom({ key: { id: 'BIGVIDEO1' }, message: { videoMessage: { mimetype: 'video/mp4', seconds: 30 } } })] });
  await new Promise((r) => setTimeout(r, 30));
  assert.deepEqual(kept, [['BIGVIDEO1', 3000]]);
  assert.deepEqual(got[0].media, { mime_type: 'video/mp4', bytes: 3000, seconds: 30, fetch: true });
});

test('log: objek sesi Signal (SessionEntry, kunci) dari console pustaka tidak tercetak; log gateway sendiri tetap', () => {
  const pino = require('pino');
  const { quietLibraryConsole } = require('../src/quiet');
  const SessionRecord = require('libsignal/src/session_record');
  const lines = [];
  const stream = { write: (s) => lines.push(s) };
  const printed = [];
  const methods = ['log', 'info', 'warn', 'error', 'debug', 'trace'];
  const before = Object.fromEntries(methods.map((m) => [m, console[m]]));
  methods.forEach((m) => { console[m] = (...args) => printed.push([m, args]); });

  const key = crypto.randomBytes(32);
  const run = (level) => {
    lines.length = 0;
    printed.length = 0;
    const log = pino({ level }, stream);
    const restore = quietLibraryConsole(log);
    try {
      const record = new SessionRecord();
      const entry = SessionRecord.createEntry();
      entry.registrationId = 1234;
      entry.currentRatchet = { rootKey: key, ephemeralKeyPair: { pubKey: key, privKey: key }, lastRemoteEphemeralKey: key, previousCounter: 0 };
      entry.indexInfo = { baseKey: key, baseKeyType: 1, closed: -1, used: Date.now(), created: Date.now(), remoteIdentityKey: key };
      record.setSession(entry);
      record.closeSession(entry); // console.info("Closing session:", session)
      record.closeSession(entry); // console.warn("Session already closed", session)
      record.openSession(entry); // console.info("Opening session:", session)
      log.warn({ code: 428 }, 'koneksi WhatsApp terputus');
      log.error({ err: 'timeout' }, 'webhook gagal dikirim');
      console.warn('pesan gateway sendiri');
    } finally {
      restore();
    }
  };

  try {
    for (const level of ['info', 'debug']) {
      run(level);
      const out = lines.join('') + JSON.stringify(printed.map(([, args]) => args.map(String)));
      assert.doesNotMatch(out, /SessionEntry|_chains|currentRatchet|rootKey|privKey/);
      assert.ok(!out.includes(key.toString('base64')) && !out.includes(key.toString('hex')), 'kunci tidak pernah tercetak');
      assert.match(out, /koneksi WhatsApp terputus/);
      assert.match(out, /webhook gagal dikirim/);
      assert.deepEqual(printed.map(([m, args]) => [m, args[0]]), [['warn', 'pesan gateway sendiri']], 'console milik gateway tetap tercetak; milik pustaka tidak');
      if (level === 'info') assert.doesNotMatch(out, /Closing session|Opening session/);
      else assert.match(out, /Closing session/);
    }
  } finally {
    Object.assign(console, before);
  }
});

test('log: logger Baileys hanya membawa teks pendek, tanpa kunci, isi pesan, atau nomor lengkap', () => {
  const pino = require('pino');
  const { libraryLogger } = require('../src/quiet');
  const lines = [];
  const log = pino({ level: 'info' }, { write: (s) => lines.push(s) });
  const lib = libraryLogger(log, 'warn').child({ class: 'baileys', jid: '6281234567890@s.whatsapp.net' });
  const key = crypto.randomBytes(32);

  lib.trace({ session: key }, 'trace tidak tercetak');
  lib.info({ msg: 'x' }, 'info tidak tercetak');
  lib.warn({ key, sessionEntry: { rootKey: key }, message: { conversation: 'alamat rumah saya' }, jid: '6281234567890@s.whatsapp.net', attempt: 2 }, 'failed to decrypt 6281234567890');
  lib.error(new Error('Bad MAC ' + key.toString('base64')));

  const out = lines.join('');
  assert.equal(lines.length, 2);
  assert.match(out, /failed to decrypt …7890/);
  assert.match(out, /"attempt":2/);
  assert.match(out, /Bad MAC/);
  assert.doesNotMatch(out, /6281234567890|alamat rumah|rootKey|sessionEntry|trace tidak|info tidak/);
  assert.ok(!out.includes(key.toString('base64')));
});

// Prompt AH (1-12-2026): WhatsApp menolak (405) versi dari daftar Baileys; versi dari web.whatsapp.com diterima.
test('versi WhatsApp Web: web.whatsapp.com dulu, lalu daftar Baileys, lalu bawaan; ada batas waktu; sumber yang ditolak dilewati', async () => {
  const { chooseVersion } = require('../src/whatsapp');
  const WEB = [2, 3000, 1056633114];
  const LIST = [2, 3000, 1043857760];
  const lib = (web, list) => ({ fetchLatestWaWebVersion: web, fetchLatestBaileysVersion: list });
  const ok = (version, isLatest = true) => async () => ({ version, isLatest });
  const asked = [];
  const spy = (name, fn) => async (opts) => (asked.push([name, typeof opts?.signal]), fn());

  assert.deepEqual(await chooseVersion(lib(spy('web', ok(WEB)), spy('list', ok(LIST)))), { version: WEB, source: 'wa_web' });
  assert.deepEqual(asked, [['web', 'object']], 'daftar Baileys tidak diminta bila versi web ada; permintaan membawa signal batas waktu');

  // Halaman web tidak terbaca (Baileys menjawab versi bawaannya dengan isLatest false), gagal, atau tidak ada: daftar Baileys.
  assert.deepEqual(await chooseVersion(lib(ok([2, 3000, 1], false), ok(LIST))), { version: LIST, source: 'baileys' });
  assert.deepEqual(await chooseVersion(lib(async () => { throw new Error('jaringan'); }, ok(LIST))), { version: LIST, source: 'baileys' });
  assert.deepEqual(await chooseVersion(lib(undefined, ok(LIST))), { version: LIST, source: 'baileys' });

  // Sumber yang menggantung diputus oleh batas waktu.
  const started = Date.now();
  const hang = () => new Promise(() => {});
  assert.deepEqual(await chooseVersion(lib(hang, ok(LIST)), { timeoutMs: 30 }), { version: LIST, source: 'baileys' });
  assert.deepEqual(await chooseVersion(lib(hang, hang), { timeoutMs: 30 }), { version: undefined, source: 'bawaan' });
  assert.ok(Date.now() - started < 1000);
  assert.deepEqual(await chooseVersion(lib(ok(WEB), async () => ({ version: LIST, isLatest: false, error: new Error('x') }))), { version: WEB, source: 'wa_web' });
  assert.deepEqual(await chooseVersion(lib(ok(null), async () => ({ version: [1, 2, 3], isLatest: false, error: new Error('x') }))), { version: undefined, source: 'bawaan' });

  // Sumber yang baru saja ditolak WhatsApp dilewati; bila semua ditolak, urutan dicoba lagi dari awal.
  assert.deepEqual(await chooseVersion(lib(ok(WEB), ok(LIST)), { skip: (s) => s === 'wa_web' }), { version: LIST, source: 'baileys' });
  assert.deepEqual(await chooseVersion(lib(ok(WEB), ok(LIST)), { skip: (s) => s !== 'bawaan' }), { version: undefined, source: 'bawaan' });
  assert.deepEqual(await chooseVersion(lib(ok(WEB), ok(LIST)), { skip: () => true }), { version: WEB, source: 'wa_web' });
});

test('connector: ditolak 405 bukan perlu scan ulang; berulang = satu peringatan jelas lalu sumber versi berikutnya; pulih direset', async () => {
  const { EventEmitter } = require('node:events');
  const real = await import('@whiskeysockets/baileys');
  const WEB = [2, 3000, 1056633114];
  const LIST = [2, 3000, 1043857760];
  const socks = [];
  const lib = { ...real, default: (cfg) => { const s = { cfg, ev: new EventEmitter(), end() {} }; socks.push(s); return s; }, fetchLatestWaWebVersion: async () => ({ version: WEB, isLatest: true }), fetchLatestBaileysVersion: async () => ({ version: LIST, isLatest: true }) };
  const logs = [];
  const mk = (level) => (obj, text) => logs.push({ level, ...obj, text });
  const log = { debug: mk('debug'), info: mk('info'), warn: mk('warn'), error: mk('error'), child: () => log };
  let clock = 0;
  const make = connector({ log, loadLib: async () => lib, now: () => clock, rejectedForMs: 1000 });
  const closes = [];
  const open = async () => {
    make({ authDir: fs.mkdtempSync(path.join(os.tmpdir(), 'gw-auth-')), handlers: { onQr() {}, onOpen: () => closes.push('open'), onClose: (c) => closes.push(c), onMessage() {}, onStatus() {} } });
    await new Promise((r) => setTimeout(r, 50));
    return socks.at(-1);
  };
  const reject = (s) => s.ev.emit('connection.update', { connection: 'close', lastDisconnect: { error: Object.assign(new Error('Connection Failure'), { output: { statusCode: 405 } }) } });

  const first = await open();
  assert.deepEqual(first.cfg.version, WEB, 'versi dari web.whatsapp.com dipakai lebih dulu');
  reject(first);
  assert.deepEqual(closes.at(-1), { loggedOut: false, needsRelink: false, rejected: true });
  assert.equal(logs.filter((l) => l.level === 'warn').length, 0, 'satu penolakan belum diperingatkan');

  const second = await open();
  assert.deepEqual(second.cfg.version, LIST, 'sumber yang ditolak dilewati');
  reject(second);
  const warns = logs.filter((l) => l.level === 'warn');
  assert.equal(warns.length, 1);
  assert.match(warns[0].text, /menolak gateway \(405\) berulang.*tidak perlu scan ulang/);
  assert.equal(warns[0].source, 'baileys');
  assert.equal(warns[0].version, '2.3000.1043857760');

  const third = await open();
  assert.equal(third.cfg.version, undefined, 'lalu versi bawaan Baileys');
  reject(third);
  assert.equal(logs.filter((l) => l.level === 'warn').length, 1, 'tetap satu peringatan per kejadian');

  // Masa lewati habis: web.whatsapp.com dicoba lagi; tersambung = pulih (dicatat sekali) dan hitungan direset.
  clock = 5000;
  const fourth = await open();
  assert.deepEqual(fourth.cfg.version, WEB);
  fourth.ev.emit('connection.update', { connection: 'open' });
  assert.equal(closes.at(-1), 'open');
  assert.match(logs.at(-1).text, /menerima lagi/);
  assert.doesNotMatch(JSON.stringify(logs), /6281|creds|noiseKey/);
});

test('sesi ditolak WhatsApp (405): login tetap, status rejected bukan qr_required, CRM diberi tahu sekali saat berulang, tersambung lagi normal', async () => {
  const g = await boot();
  await g.call('POST', '/session/start', HOOK);
  g.sockets[0].handlers.onOpen();
  const auth = path.join(g.dataDir, 'sessions', SID, 'auth');

  g.sockets[0].handlers.onClose({ loggedOut: false, rejected: true });
  assert.equal((await g.call('GET', '/session')).body.status, 'rejected');
  assert.equal(g.posted.filter((p) => p.event === 'session' && p.status !== 'connected').length, 0, 'satu penolakan belum dilaporkan');
  await new Promise((r) => setTimeout(r, 30));
  assert.equal(g.sockets.length, 2, 'dicoba lagi dengan login yang tersimpan');
  assert.equal((await g.call('GET', '/session')).body.status, 'rejected', 'selama mencoba lagi tidak berubah jadi qr_required');

  g.sockets[1].handlers.onClose({ loggedOut: false, rejected: true });
  assert.deepEqual(g.posted.at(-1), { event: 'session', status: 'rejected', reason: 'gateway ditolak WhatsApp, pengelola sedang menangani' });
  assert.deepEqual((await g.call('GET', '/session/qr')).body, { status: 'rejected', qr: null, expires_in: 0, reason: 'gateway ditolak WhatsApp, pengelola sedang menangani' });
  const send = await g.call('POST', '/messages', { to: '+6281234567890', type: 'text', text: 'Halo' });
  assert.equal(send.status, 503);
  assert.match(send.body.error, /ditolak WhatsApp/);
  assert.equal(fs.existsSync(auth), true, 'login tidak dihapus');
  assert.equal(fs.existsSync(path.join(g.dataDir, 'sessions', SID, 'needs_relink')), false, 'tidak ditandai perlu scan ulang');

  await new Promise((r) => setTimeout(r, 40));
  g.sockets.at(-1).handlers.onClose({ loggedOut: false, rejected: true });
  assert.equal(g.posted.filter((p) => p.status === 'rejected').length, 1, 'sekali per kejadian');
  assert.equal(g.posted.some((p) => p.status === 'needs_relink'), false);

  await new Promise((r) => setTimeout(r, 60));
  g.sockets.at(-1).handlers.onOpen();
  assert.equal((await g.call('GET', '/session')).body.status, 'connected');
  assert.deepEqual(g.posted.at(-1), { event: 'session', status: 'connected' });
  g.close();
});
