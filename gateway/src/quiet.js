'use strict';

/**
 * Keeps the libraries' own output out of the journal (Prompt AC). The Signal library under Baileys (libsignal) writes
 * whole session objects to console ("Closing session: SessionEntry { _chains: …, currentRatchet: { rootKey: <Buffer …> } }"),
 * and Baileys' logger may carry objects too. Neither is useful to an operator and both can hold keys, message
 * content or full phone numbers. The gateway's own pino lines (connection status, errors, webhook failures) are
 * untouched; session files are never read or written here.
 */

const MAX_TEXT = 120;
const PATH_LIBRARY = /[\\/]node_modules[\\/]/;
// Fields that may hold keys, sessions, message content or contact data: never logged, whatever their value.
const SECRET_KEY = /key|secret|priv|pub|sig|session|chain|ratchet|token|buffer|cipher|plain|text|body|caption|content|conversation|message|media|thumbnail|creds|auth|name|push/i;

/**
 * Masks what may identify someone or hold a key in a short text: runs of 5 or more digits keep only their last 4
 * ("…7890"), long base64 or hex runs become "[…]".
 */
function scrub(value) {
  return String(value)
    .replace(/[A-Za-z0-9+/_-]{24,}={0,2}/g, '[…]')
    .replace(/\d{5,}/g, (d) => '…' + d.slice(-4))
    .replace(/\s+/g, ' ')
    .slice(0, MAX_TEXT);
}

/** A log object reduced to short plain fields; objects, buffers and secret-looking fields are dropped. */
function scrubObject(obj) {
  if (obj === null || typeof obj !== 'object') return {};
  const out = {};

  if (obj.err || obj.error) {
    const err = obj.err || obj.error;
    out.err = scrub(typeof err === 'object' ? err.message ?? err.name ?? 'error' : err);
    const code = err?.output?.statusCode ?? obj.statusCode ?? obj.code;
    if (typeof code === 'number' || typeof code === 'string') out.code = scrub(code);
  }

  for (const [k, v] of Object.entries(obj)) {
    if (k in out || k === 'err' || k === 'error' || SECRET_KEY.test(k)) continue;
    if (typeof v === 'number' || typeof v === 'boolean') out[k] = v;
    else if (typeof v === 'string') out[k] = scrub(v);
  }

  return out;
}

/**
 * The logger handed to Baileys (and its Signal key store): same levels as pino, but each line keeps only its
 * message text and short plain fields, scrubbed. Baileys calls child() and reads level.
 */
function libraryLogger(log, level = 'warn') {
  const target = log.child({ module: 'baileys' }, { level });
  const wrap = (base) => {
    const out = { get level() { return base.level; }, set level(v) { base.level = v; } };
    for (const lvl of ['trace', 'debug', 'info', 'warn', 'error', 'fatal']) {
      out[lvl] = (first, ...rest) => {
        if (typeof base[lvl] !== 'function' || (typeof base.isLevelEnabled === 'function' && !base.isLevelEnabled(lvl))) return;
        if (first instanceof Error) first = { err: first };
        if (first !== null && typeof first === 'object') {
          const msg = rest.find((r) => typeof r === 'string');
          base[lvl](scrubObject(first), msg === undefined ? undefined : scrub(msg));
        } else {
          base[lvl](scrub(first ?? ''));
        }
      };
    }
    out.child = (bindings = {}, opts) => wrap(base.child(scrubObject(bindings), opts));
    return out;
  };

  return wrap(target);
}

/** Whether the console call came from a library (a file under node_modules), not from the gateway's own code. */
function fromLibrary() {
  // 0 "Error", 1 fromLibrary, 2 the console stand-in, 3 its caller.
  const caller = String(new Error().stack).split('\n')[3] ?? '';
  return PATH_LIBRARY.test(caller);
}

/**
 * Replaces console.log/info/warn/error/debug/trace so that what libraries print goes to pino at debug level, as one
 * short scrubbed text without its objects (a SessionEntry is never printed). The gateway's own console calls, if
 * any, pass through. Returns a function that puts the console back (for tests).
 */
function quietLibraryConsole(log, target = console) {
  const quiet = log.child({ module: 'library' });
  const originals = {};

  for (const method of ['log', 'info', 'warn', 'error', 'debug', 'trace']) {
    originals[method] = target[method];
    target[method] = function quietConsole(...args) {
      if (!fromLibrary()) return originals[method].apply(target, args);
      if (!quiet.isLevelEnabled('debug')) return undefined;
      const text = args.filter((a) => typeof a === 'string' || typeof a === 'number').join(' ');
      quiet.debug({ via: `console.${method}` }, scrub(text.split(/\r?\n/)[0] || '(tanpa teks)'));
      return undefined;
    };
  }

  return () => Object.assign(target, originals);
}

module.exports = { quietLibraryConsole, libraryLogger, scrub, scrubObject };
