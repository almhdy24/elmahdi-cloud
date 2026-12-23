'use strict';
const crypto = require('node:crypto');

const hmac = (secret, data) => crypto.createHmac('sha256', secret).update(data).digest();
const sha = (s) => crypto.createHash('sha256').update(String(s)).digest();

/** Constant-time string comparison that does not leak the length. */
function safeEqual(a, b) {
  return crypto.timingSafeEqual(sha(a), sha(b));
}

function sign(secret, payload) {
  const body = Buffer.from(JSON.stringify(payload)).toString('base64url');
  return body + '.' + hmac(secret, body).toString('base64url');
}

function unsign(secret, token) {
  if (typeof token !== 'string' || token.length > 2048) return null;
  const dot = token.indexOf('.');
  if (dot < 1) return null;
  const body = token.slice(0, dot);
  const given = Buffer.from(token.slice(dot + 1), 'base64url');
  const want = hmac(secret, body);
  if (given.length !== want.length || !crypto.timingSafeEqual(given, want)) return null;
  try {
    const value = JSON.parse(Buffer.from(body, 'base64url').toString('utf8'));
    return value && typeof value === 'object' ? value : null;
  } catch { return null; }
}

function parseCookies(header) {
  const out = {};
  if (typeof header !== 'string') return out;
  for (const part of header.split(';')) {
    const i = part.indexOf('=');
    if (i < 1) continue;
    const name = part.slice(0, i).trim();
    if (!Object.hasOwn(out, name)) out[name] = part.slice(i + 1).trim();
  }
  return out;
}

function cookie(name, value, { maxAge, secure }) {
  return `${name}=${value}; Path=/; HttpOnly; SameSite=Strict; Max-Age=${Math.max(0, Math.floor(maxAge))}${secure ? '; Secure' : ''}`;
}

/** Signed session cookies, CSRF tokens bound to the session, and a server-side epoch for "log out everywhere". */
class Sessions {
  constructor({ secret, ttlSeconds, bootId, now = () => Date.now(), stateFile = '' }) {
    this.secret = secret; this.ttl = ttlSeconds; this.boot = bootId; this.now = now; this.stateFile = stateFile;
    this.counter = 0;              // bumped by logoutAll
    this.revoked = new Map();      // sid -> exp, for single logouts
    this.load();
  }
  /** The counter and the revoked ids live in a small private file so "stay signed in" survives a restart and sign-outs stay signed out. */
  load() {
    if (!this.stateFile) return;
    try {
      const s = JSON.parse(require('node:fs').readFileSync(this.stateFile, 'utf8'));
      if (Number.isInteger(s.counter) && s.counter >= 0) this.counter = s.counter;
      for (const [sid, exp] of Object.entries(s.revoked || {})) if (typeof exp === 'number') this.revoked.set(sid, exp);
    } catch { /* first start or unreadable: start clean */ }
  }
  save() {
    if (!this.stateFile) return;
    try {
      const fs = require('node:fs');
      fs.writeFileSync(this.stateFile, JSON.stringify({ counter: this.counter, revoked: Object.fromEntries(this.revoked) }), { mode: 0o600 });
    } catch { /* best effort: the in-memory state still applies */ }
  }
  get epoch() { return `${this.boot}.${this.counter}`; }
  create(user, ttlSeconds = this.ttl) {
    const iat = Math.floor(this.now() / 1000);
    const sid = crypto.randomBytes(18).toString('base64url');
    const token = sign(this.secret, { u: user, s: sid, i: iat, e: iat + ttlSeconds, p: this.epoch });
    return { token, sid, maxAge: ttlSeconds };
  }
  verify(token) {
    const v = unsign(this.secret, token);
    if (!v || typeof v.s !== 'string' || typeof v.e !== 'number' || typeof v.p !== 'string') return null;
    const nowS = Math.floor(this.now() / 1000);
    if (v.e <= nowS || v.p !== this.epoch) return null;
    this.sweep(nowS);
    if (this.revoked.has(v.s)) return null;
    return { user: String(v.u), sid: v.s, exp: v.e };
  }
  revoke(sid, exp) { this.revoked.set(sid, exp); this.save(); }
  logoutAll() { this.counter++; this.revoked.clear(); this.save(); }
  sweep(nowS) { let n = 0; for (const [sid, exp] of this.revoked) if (exp <= nowS) { this.revoked.delete(sid); n++; } if (n) this.save(); }
  csrf(sid) { return hmac(this.secret, 'csrf|' + sid).toString('hex'); }
  /** Login form token: bound to a short-lived random cookie set when the form is shown. */
  loginToken(pre) { return hmac(this.secret, 'login|' + pre).toString('hex'); }
  checkCsrf(sid, token) { return typeof token === 'string' && token.length === 64 && safeEqual(token, this.csrf(sid)); }
  checkLoginToken(pre, token) { return typeof pre === 'string' && pre.length >= 16 && typeof token === 'string' && token.length === 64 && safeEqual(token, this.loginToken(pre)); }
}

/** Failed-login limiter: per IP and global, in memory, delay doubles with every further failure. */
class LoginLimiter {
  constructor({ now = () => Date.now(), ipBaseMs = 5000, globalBaseMs = 10000, ipFree = 3, globalFree = 15, maxMs = 15 * 60 * 1000, idleMs = 30 * 60 * 1000 } = {}) {
    Object.assign(this, { now, ipBaseMs, globalBaseMs, ipFree, globalFree, maxMs, idleMs });
    this.ips = new Map();
    this.global = { fails: 0, until: 0, last: 0 };
  }
  static delay(fails, free, base, max) { return fails < free ? 0 : Math.min(max, base * 2 ** Math.min(30, fails - free)); }
  check(ip) {
    const t = this.now();
    this.expire(t);
    const e = this.ips.get(ip);
    // Only this address can be locked. The shared counter never blocks (audit F-12): it only slows every sign-in, see pressure().
    const until = e ? e.until : 0;
    return until > t ? { allowed: false, retryAfter: Math.ceil((until - t) / 1000) } : { allowed: true, retryAfter: 0 };
  }
  fail(ip) {
    const t = this.now();
    const e = this.ips.get(ip) || { fails: 0, until: 0, last: 0 };
    e.fails++; e.last = t; e.until = t + LoginLimiter.delay(e.fails, this.ipFree, this.ipBaseMs, this.maxMs);
    this.ips.delete(ip); this.ips.set(ip, e);
    if (this.ips.size > 5000) this.ips.delete(this.ips.keys().next().value);
    const g = this.global;
    g.fails++; g.last = t;
  }
  /** Milliseconds every sign-in attempt waits while failures from many addresses pile up: 100 ms per failure above the free ones, at most 2 s. */
  pressure() { return Math.min(2000, Math.max(0, this.global.fails - this.globalFree) * 100); }
  success(ip) { this.ips.delete(ip); this.global = { fails: 0, until: 0, last: 0 }; }
  expire(t) {
    for (const [ip, e] of this.ips) if (t - e.last > this.idleMs && e.until <= t) this.ips.delete(ip);
    if (this.global.fails && t - this.global.last > this.idleMs && this.global.until <= t) this.global = { fails: 0, until: 0, last: 0 };
  }
}

module.exports = { sign, unsign, safeEqual, parseCookies, cookie, Sessions, LoginLimiter };
