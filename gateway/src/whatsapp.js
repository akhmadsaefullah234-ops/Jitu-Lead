'use strict';

const { useAtomicAuthState } = require('./authState');
const { libraryLogger } = require('./quiet');

// Baileys 7 is an ES module; load it once, lazily, from this CommonJS file.
let libPromise;
const loadBaileys = () => (libPromise ??= import('@whiskeysockets/baileys'));

const STATUS = { 0: 'failed', 2: 'sent', 3: 'delivered', 4: 'read', 5: 'read' };
const STUB_CIPHERTEXT = 2; // proto.WebMessageInfo.StubType.CIPHERTEXT: the message arrived but could not be decrypted
const PN = '@s.whatsapp.net';
const LID = '@lid';

// Envelopes WhatsApp wraps a message in (disappearing chats, view once, a document with a caption).
const WRAPPERS = ['ephemeralMessage', 'viewOnceMessage', 'viewOnceMessageV2', 'viewOnceMessageV2Extension', 'documentWithCaptionMessage'];

/** The message inside any envelopes. */
function contentOf(message = {}) {
  let m = message ?? {};
  for (let depth = 0; depth < 4; depth++) {
    const wrapper = WRAPPERS.find((k) => m[k]?.message);
    if (!wrapper) break;
    m = m[wrapper].message;
  }

  return m;
}

function textOf(message = {}) {
  const m = contentOf(message);

  return m.conversation || m.extendedTextMessage?.text || m.imageMessage?.caption || m.videoMessage?.caption || m.documentMessage?.caption || null;
}

function typeOf(message = {}) {
  const m = contentOf(message);

  if (m.conversation || m.extendedTextMessage) return 'text';
  if (m.imageMessage) return 'image';
  if (m.videoMessage || m.ptvMessage) return 'video';
  if (m.audioMessage) return 'audio';
  if (m.stickerMessage) return 'sticker';
  if (m.documentMessage) return 'document';
  if (m.locationMessage || m.liveLocationMessage) return 'location';
  if (m.contactMessage || m.contactsArrayMessage) return 'contacts';
  if (m.reactionMessage) return 'reaction';

  return 'unsupported';
}

const num = (v) => {
  const n = typeof v === 'object' && v !== null ? (v.toNumber ? v.toNumber() : v.low) : Number(v);

  return Number.isFinite(n) ? n : null;
};
const str = (v, max) => (typeof v === 'string' && v.trim() !== '' ? v.trim().slice(0, max) : null);
const compact = (o) => Object.fromEntries(Object.entries(o).filter(([, v]) => v !== null && v !== undefined));

/** Phone numbers in a vCard: the WhatsApp id when there is one, else the number as written (digits and +). */
function phonesOf(vcard) {
  const out = [];
  for (const line of String(vcard || '').split(/\r?\n/)) {
    if (!/^(item\d+\.)?TEL[;:]/i.test(line)) continue;
    const waid = line.match(/waid=(\d{5,20})/i);
    const value = waid ? waid[1] : line.slice(line.lastIndexOf(':') + 1).replace(/[^\d+]/g, '');
    if (value.replace(/\D/g, '').length >= 5) out.push(value.slice(0, 20));
  }

  return [...new Set(out)].slice(0, 5);
}

function contactOf(c = {}) {
  const fn = String(c.vcard || '').match(/^FN:(.*)$/im)?.[1];

  return { name: str(c.displayName, 120) ?? str(fn, 120), phones: phonesOf(c.vcard) };
}

/**
 * What a location, contact card or reaction says, as plain fields for the CRM. Null for every other type.
 * A reaction names the message it reacts to (`message_id`); an empty emoji means the reaction was taken back.
 */
function detailsOf(message = {}) {
  const m = contentOf(message);
  const loc = m.locationMessage || m.liveLocationMessage;

  if (loc) {
    const lat = num(loc.degreesLatitude);
    const lng = num(loc.degreesLongitude);
    if (lat === null || lng === null || Math.abs(lat) > 90 || Math.abs(lng) > 180) return null;

    return { location: compact({ latitude: lat, longitude: lng, name: str(loc.name, 200), address: str(loc.address, 300), live: m.liveLocationMessage ? true : null, caption: str(loc.caption, 300) }) };
  }
  if (m.contactMessage) return { contacts: [contactOf(m.contactMessage)] };
  if (m.contactsArrayMessage) return { contacts: (m.contactsArrayMessage.contacts || []).slice(0, 10).map(contactOf) };
  if (m.reactionMessage) {
    const r = m.reactionMessage;
    if (!str(r.key?.id, 128)) return null;

    return { reaction: { message_id: r.key.id.slice(0, 128), emoji: typeof r.text === 'string' ? r.text.slice(0, 16) : '' } };
  }

  return null;
}

const AD_TEXT_MAX = { source_id: 100, source_type: 40, source_url: 500, headline: 255, body: 1000, ctwa_clid: 255, thumbnail_url: 1000 };

/**
 * The Click-to-WhatsApp ad a chat started from: WhatsApp puts it on the first message as
 * message.<kind>.contextInfo.externalAdReply. Sent to the CRM as `referral`, in the same
 * shape as the Cloud API's (source_id is the ad id). Null when the message did not come from an ad.
 * The thumbnail itself (bytes) is left out; its address is kept when WhatsApp gives one.
 */
function adReferralOf(message = {}) {
  for (const part of Object.values(contentOf(message))) {
    const ad = part && typeof part === 'object' ? part.contextInfo?.externalAdReply : null;
    if (!ad || typeof ad !== 'object') continue;

    const raw = {
      source_id: ad.sourceId,
      source_type: ad.sourceType || 'ad',
      source_url: ad.sourceUrl,
      headline: ad.title,
      body: ad.body,
      ctwa_clid: ad.ctwaClid,
      thumbnail_url: ad.thumbnailUrl || ad.originalImageUrl,
    };
    const referral = {};
    for (const [k, v] of Object.entries(raw)) {
      if (typeof v === 'string' && v.trim() !== '') referral[k] = v.trim().slice(0, AD_TEXT_MAX[k]);
    }
    if (referral.source_id || referral.headline || referral.source_url || referral.ctwa_clid) return referral;
  }

  return null;
}

// Messages that carry no chat content for the CRM (key exchange, deletions, ...).
function isSystemOnly(message = {}) {
  const keys = Object.keys(message).filter((k) => k !== 'messageContextInfo');

  return keys.length > 0 && keys.every((k) => ['protocolMessage', 'senderKeyDistributionMessage', 'peerDataOperationRequestResponseMessage'].includes(k));
}

function seconds(t) {
  const n = typeof t === 'object' && t !== null ? (t.toNumber ? t.toNumber() : t.low) : Number(t);

  return Number.isFinite(n) && n > 0 ? n : Math.floor(Date.now() / 1000);
}

const digits = (jid) => String(jid).split('@')[0].split(':')[0];

/** Last four digits only, so logs show which chat without storing a whole phone number. */
const masked = (jid) => '…' + digits(jid || '').slice(-4);

/**
 * The other party's phone-number jid when the event itself carries it: Baileys 7 puts
 * it in remoteJidAlt, Baileys 6 in senderPn, and old-style chats are the jid itself.
 */
function phoneJid(key = {}) {
  // On our own message senderPn is our own number, never the customer's.
  const candidates = key.fromMe ? [key.remoteJidAlt, key.remoteJid] : [key.remoteJidAlt, key.senderPn, key.remoteJid];

  return candidates.find((j) => typeof j === 'string' && j.endsWith(PN)) ?? null;
}

/**
 * Decides what to do with a WhatsApp event:
 *   { action: 'forward', inbound }   send to the CRM
 *   { action: 'ciphertext', own? }   arrived but undecryptable (a retry may still deliver it; `own`: sent by our own other device)
 *   { action: 'lookup', lid, own? }  a @lid chat whose phone number is not in the event
 *   { action: 'skip', reason, quiet } not for the CRM; `quiet` marks the expected cases (groups, status, notes to self)
 *
 * A message our own account sent (fromMe) is forwarded too, with from_me: true: that is an agent replying
 * from the WhatsApp app on the phone. `from` is then the customer's number, as for an inbound message.
 * `ownNumber` (digits) skips the account's chat with itself.
 */
function classify(msg, ownNumber = null) {
  const key = msg.key ?? {};
  const jid = key.remoteJid || '';
  const own = Boolean(key.fromMe);

  if (own && !msg.message && msg.messageStubType === STUB_CIPHERTEXT) {
    // Our own account's other devices failing to decrypt is a sign of a broken session, so it is reported.
    return { action: 'ciphertext', own: true };
  }
  if (!jid.endsWith(PN) && !jid.endsWith(LID)) return { action: 'skip', reason: 'bukan_chat_pribadi', quiet: true };
  if (!msg.message) {
    if (own) return { action: 'skip', reason: 'tanpa_isi', quiet: true };

    return msg.messageStubType === STUB_CIPHERTEXT ? { action: 'ciphertext' } : { action: 'skip', reason: 'tanpa_isi', quiet: false };
  }
  if (isSystemOnly(msg.message)) return { action: 'skip', reason: 'pesan_sistem', quiet: true };

  const phone = phoneJid(key);
  if (!phone) return own ? { action: 'lookup', lid: jid, own: true } : { action: 'lookup', lid: jid };
  if (own && ownNumber && digits(phone) === String(ownNumber)) return { action: 'skip', reason: 'catatan_sendiri', quiet: true };

  return { action: 'forward', inbound: build(msg, digits(phone)) };
}

function build(msg, from) {
  const own = Boolean(msg.key?.fromMe);
  const inbound = {
    id: msg.key.id,
    from,
    type: typeOf(msg.message),
    text: textOf(msg.message),
    // On our own message pushName is the business account's own name, not the customer's.
    name: own ? null : msg.pushName || null,
    timestamp: seconds(msg.messageTimestamp),
    ...detailsOf(msg.message),
  };

  if (own) return { ...inbound, from_me: true };

  const referral = adReferralOf(msg.message);

  return referral ? { ...inbound, referral } : inbound;
}

/** Turns a WhatsApp event into the shape the CRM expects. Returns null for chats the CRM should not see. */
function toInbound(msg) {
  const c = classify(msg);

  return c.action === 'forward' ? c.inbound : null;
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

// Media the CRM is sent, per type: where it sits in the message and the largest file kept (bigger: media.error 'too_large').
const MEDIA = {
  image: { keys: ['imageMessage'], mime: 'image/jpeg', max: 5 * 1024 * 1024 },
  audio: { keys: ['audioMessage'], mime: 'audio/ogg', max: 16 * 1024 * 1024 },
  sticker: { keys: ['stickerMessage'], mime: 'image/webp', max: 1024 * 1024 },
  video: { keys: ['videoMessage', 'ptvMessage'], mime: 'video/mp4', max: 16 * 1024 * 1024 },
};
// Files up to this size travel inside the webhook (base64); bigger ones wait at the gateway for the CRM to fetch
// (GET /media/:id), so a webhook stays well under the CRM server's request size limit.
const INLINE_MAX_BYTES = 5 * 1024 * 1024;
const MAX_IMAGE_BYTES = MEDIA.image.max;

/** What the CRM is told about a media file besides its bytes: type, size, length, voice note, animated. */
function mediaInfoOf(message, type) {
  const spec = MEDIA[type];
  const m = contentOf(message);
  const key = spec.keys.find((k) => m[k]);
  const info = m[key] ?? {};

  return {
    info,
    meta: compact({
      mime_type: str(info.mimetype, 100) ?? spec.mime,
      bytes: num(info.fileLength) || null,
      seconds: type === 'audio' || type === 'video' ? num(info.seconds) : null,
      ptt: type === 'audio' ? Boolean(info.ptt) : null,
      animated: type === 'sticker' ? Boolean(info.isAnimated) : null,
      gif: type === 'video' && info.gifPlayback ? true : null,
      round: key === 'ptvMessage' ? true : null,
    }),
  };
}

/*
 * The WhatsApp Web version the gateway announces when it connects, from these sources in order (Prompt AH, 1-12-2026:
 * WhatsApp rejected with 405 the version Baileys' own list gave, while the one web.whatsapp.com serves was accepted):
 *   wa_web   the version web.whatsapp.com serves now (used only when Baileys could read it: isLatest)
 *   baileys  the version Baileys' published list names
 *   bawaan   none given: the version built into the installed Baileys
 * Each lookup is cut off after VERSION_TIMEOUT_MS so a slow site never holds up connecting.
 */
const VERSION_SOURCES = ['wa_web', 'baileys', 'bawaan'];
const VERSION_TIMEOUT_MS = 8000;
// WhatsApp closes the connection with 405 when it refuses the gateway itself (an outdated or unknown version).
// The saved login is untouched by this, so it is never a reason to scan again.
const REJECTED = 405;
const REJECTED_FOR_MS = 60 * 60 * 1000; // a source whose version WhatsApp refused is skipped this long
const REJECTED_REPEAT = 2; // refusals in a row (across all numbers) before the one clear warning

function withTimeout(promise, ms) {
  let timer;
  const limit = new Promise((resolve, reject) => {
    timer = setTimeout(() => reject(new Error('batas waktu')), ms);
  });

  return Promise.race([promise, limit]).finally(() => clearTimeout(timer));
}

const isVersion = (v) => Array.isArray(v) && v.length === 3 && v.every((n) => Number.isInteger(n) && n >= 0);

/** One source's version, or null when it has none (missing, failed, timed out, or not current). */
async function versionFrom(baileys, source, timeoutMs = VERSION_TIMEOUT_MS) {
  const fetcher = { wa_web: baileys.fetchLatestWaWebVersion, baileys: baileys.fetchLatestBaileysVersion }[source];
  if (typeof fetcher !== 'function') return null;

  const signal = typeof AbortSignal.timeout === 'function' ? AbortSignal.timeout(timeoutMs) : undefined;
  const found = await withTimeout(Promise.resolve().then(() => fetcher(signal ? { signal } : {})), timeoutMs).catch(() => null);
  if (!found || found.error || !isVersion(found.version)) return null;
  // Baileys answers a page it could not read with its built-in version and isLatest false: that is not web.whatsapp.com's.
  if (source === 'wa_web' && !found.isLatest) return null;

  return found.version;
}

/**
 * The version to connect with: the first source, in VERSION_SOURCES order, that has one and is not skipped (`skip`:
 * a source WhatsApp refused lately). When every source is skipped, they are all tried again in order.
 */
async function chooseVersion(baileys, { timeoutMs = VERSION_TIMEOUT_MS, skip = () => false } = {}) {
  const usable = VERSION_SOURCES.filter((s) => !skip(s));

  for (const source of usable.length > 0 ? usable : VERSION_SOURCES) {
    if (source === 'bawaan') return { version: undefined, source };
    const version = await versionFrom(baileys, source, timeoutMs);
    if (version) return { version, source };
  }

  return { version: undefined, source: 'bawaan' };
}

// App state collections asked for again on a label resync (labels live in "regular"; all are asked so none is half done).
const APP_STATE = ['regular', 'regular_low', 'regular_high', 'critical_block', 'critical_unblock_low'];

function connector({ log, decryptWaitMs = 45000, lookupRetryMs = 3000, loadLib = loadBaileys, download = null, maxImageBytes = MAX_IMAGE_BYTES, maxBytes = {}, inlineMaxBytes = INLINE_MAX_BYTES, flushWaitMs = 500, versionTimeoutMs = VERSION_TIMEOUT_MS, rejectedForMs = REJECTED_FOR_MS, now = Date.now }) {
  // Shared by every number: WhatsApp refuses a version for all of them at once.
  const rejectedAt = new Map(); // version source -> when WhatsApp last refused a connection that used it
  let rejectStreak = 0;
  let warned = false;
  const skip = (source) => now() - (rejectedAt.get(source) ?? -Infinity) < rejectedForMs;

  return ({ authDir, handlers }) => {
    let sock;
    let fetchMedia = null;
    let closed = false;
    const pending = new Map(); // message id -> timer, for undecryptable messages awaiting WhatsApp's retry
    const sentCache = new Map(); // recent outgoing messages, which WhatsApp may ask us to resend

    const clearPending = () => {
      for (const p of pending.values()) clearTimeout(p);
      pending.clear();
    };

    async function phoneForLid(lid) {
      for (let attempt = 0; attempt < 2; attempt++) {
        try {
          const pn = await sock.signalRepository?.lidMapping?.getPNForLID(lid);
          if (pn) return digits(pn);
        } catch (err) {
          log.debug({ err: err.message }, 'lookup nomor dari LID gagal');
        }
        if (attempt === 0) await sleep(lookupRetryMs);
      }

      return null;
    }

    const limitFor = (type) => maxBytes[type] ?? (type === 'image' ? maxImageBytes : MEDIA[type].max);

    /**
     * Downloads and decrypts a picture, voice note, sticker or video so the CRM can show it. A small file goes
     * inside the webhook; a bigger one is kept here (handlers.keepMedia) and the CRM fetches it. A failure only
     * costs the file, never the message.
     */
    async function withMedia(msg, inbound) {
      if (!MEDIA[inbound.type] || !fetchMedia) return inbound;

      const { meta } = mediaInfoOf(msg.message, inbound.type);
      const limit = limitFor(inbound.type);
      const what = { image: 'gambar', audio: 'audio', sticker: 'stiker', video: 'video' }[inbound.type];

      if ((meta.bytes ?? 0) > limit) {
        log.info({ id: msg.key?.id, bytes: meta.bytes, type: inbound.type }, `${what} terlalu besar, tidak dikirim ke CRM`);

        return { ...inbound, media: { ...meta, error: 'too_large' } };
      }

      try {
        const buffer = await fetchMedia(msg);
        const media = { ...meta, bytes: buffer.length };

        if (buffer.length > limit) return { ...inbound, media: { ...media, error: 'too_large' } };
        if (buffer.length <= inlineMaxBytes) return { ...inbound, media: { ...media, data: buffer.toString('base64') } };
        if (handlers.keepMedia && msg.key?.id && (await handlers.keepMedia(msg.key.id, buffer))) return { ...inbound, media: { ...media, fetch: true } };

        return { ...inbound, media: { ...media, error: 'too_large' } };
      } catch (err) {
        log.warn({ id: msg.key?.id, err: err.message, type: inbound.type }, `${what} gagal diunduh dari WhatsApp`);

        return { ...inbound, media: { ...meta, error: 'download_failed' } };
      }
    }

    function skipped(msg, reason, quiet) {
      log[quiet ? 'debug' : 'info']({ id: msg.key?.id, chat: masked(msg.key?.remoteJid), reason }, 'pesan tidak diteruskan ke CRM');
    }

    async function onUpsert({ messages, type }) {
      for (const msg of messages) {
        const id = msg.key?.id;
        const retried = pending.has(id);

        // History sync arrives as 'append'; only live messages (or a retried one we are waiting for) count.
        // Messages this gateway sent itself also come back as 'append', and the CRM already has them.
        if (type !== 'notify' && !retried) continue;
        if (msg.key?.fromMe && sentCache.has(id)) continue;

        const c = classify(msg, sock?.user?.id ? digits(sock.user.id) : null);

        if (c.action === 'ciphertext') {
          if (c.own) {
            log.info({ id, chat: masked(msg.key?.remoteJid), error: msg.messageStubParameters?.[0] }, 'pesan dari perangkat lain akun ini tidak bisa dibuka');
            handlers.onDecryptFail?.({ id, own: true });
            continue;
          }
          if (!id || retried) continue;
          log.info({ id, chat: masked(msg.key?.remoteJid), error: msg.messageStubParameters?.[0] }, 'pesan belum bisa dibuka, menunggu kiriman ulang dari WhatsApp');
          const timer = setTimeout(() => {
            pending.delete(id);
            log.warn({ id, chat: masked(msg.key?.remoteJid) }, 'pesan tetap tidak bisa dibuka setelah menunggu, tidak diteruskan ke CRM');
            handlers.onDecryptFail?.({ id });
          }, decryptWaitMs);
          timer.unref?.();
          pending.set(id, timer);
          continue;
        }

        if (retried) {
          clearTimeout(pending.get(id));
          pending.delete(id);
          if (c.action === 'forward' || c.action === 'lookup') log.info({ id }, 'pesan akhirnya terbaca setelah dikirim ulang');
        }

        if (c.action === 'skip') {
          skipped(msg, c.reason, c.quiet);
        } else if (c.action === 'lookup') {
          const phone = await phoneForLid(c.lid);
          if (phone && c.own && sock?.user?.id && phone === digits(sock.user.id)) {
            skipped(msg, 'catatan_sendiri', true);
          } else if (phone) {
            handlers.onDecryptOk?.();
            handlers.onMessage(await withMedia(msg, build(msg, phone)));
          } else {
            log.warn({ id, chat: masked(c.lid) }, 'pesan tidak diteruskan ke CRM: nomor HP pengirim tidak diketahui (LID tanpa pemetaan)');
          }
        } else {
          handlers.onDecryptOk?.();
          handlers.onMessage(await withMedia(msg, c.inbound));
        }
      }
    }

    (async () => {
      const baileys = await loadLib();
      const makeWASocket = baileys.default;
      const { DisconnectReason, Browsers, makeCacheableSignalKeyStore } = baileys;

      const { state, saveCreds } = await useAtomicAuthState(authDir, baileys);
      const chosen = await chooseVersion(baileys, { timeoutMs: versionTimeoutMs, skip });
      const { version } = chosen;
      const versionText = version ? version.join('.') : 'bawaan Baileys';
      log.debug({ source: chosen.source, version: versionText }, 'versi WhatsApp Web dipilih');
      // Baileys' own lines keep only their text and short plain fields (no keys, message content or full numbers).
      const baileysLog = libraryLogger(log, 'warn');
      fetchMedia = download ?? ((m) => baileys.downloadMediaMessage(m, 'buffer', {}, { logger: baileysLog, reuploadRequest: sock.updateMediaMessage }));

      sock = makeWASocket({
        version,
        auth: { creds: state.creds, keys: makeCacheableSignalKeyStore(state.keys, baileysLog) },
        browser: Browsers.ubuntu('JITU LEAD'),
        logger: baileysLog,
        markOnlineOnConnect: false,
        syncFullHistory: false,
        getMessage: async (key) => sentCache.get(key.id),
      });

      const broken = new Set([DisconnectReason.badSession, DisconnectReason.multideviceMismatch, DisconnectReason.forbidden]);

      sock.ev.on('creds.update', () => saveCreds().catch((err) => log.error({ err: err.message }, 'gagal menyimpan login WhatsApp')));
      sock.ev.on('connection.update', ({ connection, lastDisconnect, qr }) => {
        if (qr) handlers.onQr(qr);
        if (connection === 'open') {
          rejectedAt.delete(chosen.source);
          if (warned) log.warn({ source: chosen.source, version: versionText }, 'WhatsApp menerima lagi versi gateway, koneksi pulih');
          rejectStreak = 0;
          warned = false;
          handlers.onOpen();
        }
        if (connection === 'close' && !closed) {
          closed = true;
          clearPending();
          const code = lastDisconnect?.error?.output?.statusCode;
          if (code === REJECTED) {
            rejectedAt.set(chosen.source, now());
            const next = VERSION_SOURCES.find((s) => !skip(s)) ?? VERSION_SOURCES[0];
            if (++rejectStreak >= REJECTED_REPEAT && !warned) {
              warned = true;
              log.warn(
                { code, source: chosen.source, version: versionText, next },
                'WhatsApp menolak gateway (405) berulang: versi WhatsApp Web ditolak, mencoba sumber versi lain. Login nomor tetap utuh, tidak perlu scan ulang',
              );
            } else {
              log.info({ code, source: chosen.source, version: versionText, next }, 'koneksi ditolak WhatsApp (405), dicoba lagi dengan sumber versi lain');
            }
            handlers.onClose({ loggedOut: false, needsRelink: false, rejected: true });
            return;
          }
          // The linked device was removed on the phone (Linked devices > log out): a stream error with
          // <conflict type="device_removed"/>, usually with code 401 (loggedOut), sometimes without a code (then 440).
          const data = lastDisconnect?.error?.data;
          const removed = data?.tag === 'conflict' && data?.attrs?.type === 'device_removed';
          const loggedOut = code === DisconnectReason.loggedOut || removed;
          if (code && !loggedOut) log.warn({ code, error: lastDisconnect?.error?.message }, 'koneksi WhatsApp terputus');
          if (loggedOut) log.warn({ code, removed }, 'perangkat tertaut dilepas dari HP atau login dicabut');
          handlers.onClose({ loggedOut, needsRelink: broken.has(code) });
        }
      });
      sock.ev.on('messages.upsert', (event) => {
        onUpsert(event).catch((err) => log.error({ err: err.message }, 'pesan masuk gagal diproses'));
      });
      // WhatsApp Business labels: every change on any device of the account, including the first sync after linking.
      sock.ev.on('labels.edit', (label) => {
        if (label?.id) handlers.onLabel?.(label);
      });
      sock.ev.on('labels.association', ({ type, association } = {}) => {
        if (association?.type === 'label_jid' && association.chatId && association.labelId) handlers.onLabelAssociation?.({ type, chatId: association.chatId, labelId: String(association.labelId) });
      });
      sock.ev.on('messages.update', (updates) => {
        for (const u of updates) {
          const status = STATUS[u.update?.status];
          if (u.key?.fromMe && status) handlers.onStatus({ id: u.key.id, status });
        }
      });
    })().catch((err) => {
      log.error({ err: err.message }, 'koneksi WhatsApp gagal dibuat');
      if (!closed) {
        closed = true;
        handlers.onClose({ loggedOut: false });
      }
    });

    return {
      async send(jid, text) {
        const sent = await sock.sendMessage(jid, { text });
        if (sent?.message) {
          sentCache.set(sent.key.id, sent.message);
          if (sentCache.size > 500) sentCache.delete(sentCache.keys().next().value);
        }

        return sent.key.id;
      },
      async sendMedia(jid, { type, buffer, mimetype, filename, caption }) {
        // A video goes as a video, so the buyer plays it in the chat instead of downloading a file.
        const content = type === 'image' ? { image: buffer, mimetype, caption }
          : type === 'video' ? { video: buffer, mimetype, caption }
          : { document: buffer, mimetype, fileName: filename, caption };
        const sent = await sock.sendMessage(jid, content);
        if (sent?.message) {
          sentCache.set(sent.key.id, sent.message);
          if (sentCache.size > 500) sentCache.delete(sentCache.keys().next().value);
        }

        return sent.key.id;
      },
      /** Shows "mengetik..." in the client's chat ('composing'), or stops it ('paused'). */
      async presence(jid, state) {
        if (!sock) throw new Error('belum terhubung');
        await sock.sendPresenceUpdate(state, jid);
      },
      /** Puts a WhatsApp Business label on a chat (never takes one off). */
      async addChatLabel(jid, labelId) {
        if (!sock) throw new Error('belum terhubung');
        await sock.addChatLabel(jid, labelId);
      },
      /**
       * Asks WhatsApp for the account's app state again from scratch, so every label it has is reported as a
       * labels.edit (a linked device only hears of labels when they change). The stored versions are dropped first:
       * Baileys only replays a collection's mutations when it starts from no version. Chats, contacts and messages
       * see nothing new from this (the gateway only listens to labels here).
       */
      async resyncLabels() {
        if (!sock) throw new Error('belum terhubung');
        await sock.authState.keys.set({ 'app-state-sync-version': Object.fromEntries(APP_STATE.map((name) => [name, null])) });
        await sock.resyncAppState(APP_STATE, true);
        // Baileys hands out the buffered events a moment after the call returns.
        await new Promise((r) => setTimeout(r, flushWaitMs));
      },
      /** The primary phone's platform ("smba"/"smbi" for WhatsApp Business), when the login says. */
      platform() {
        return sock?.authState?.creds?.platform ?? null;
      },
      async logout() {
        closed = true;
        clearPending();
        await sock?.logout();
      },
      end() {
        closed = true;
        clearPending();
        sock?.end(undefined);
      },
    };
  };
}

module.exports = { connector, chooseVersion, versionFrom, VERSION_SOURCES, toInbound, classify, adReferralOf, typeOf, detailsOf, phonesOf, MEDIA, INLINE_MAX_BYTES };
