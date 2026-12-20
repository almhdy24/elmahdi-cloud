'use strict';
// A fake of the license admin API that follows docs/API.md: same path, POST only, X-Project-Key, JSON envelope,
// Idempotency-Key on every change, replay header, pagination and status codes.
const http = require('node:http');
const crypto = require('node:crypto');

const READS = ['list', 'get', 'events', 'users-search', 'trials'];
const WRITES = ['issue', 'invite', 'extend', 'revoke', 'release', 'cancel', 'trial-reset'];
const hex = (n) => crypto.randomBytes(n).toString('hex');
const now = () => Math.floor(Date.now() / 1000);

class Fault extends Error { constructor(code, status = 422, extra = {}) { super(code); this.code = code; this.status = status; this.extra = extra; } }
const check = (ok, code = 'invalid_input', status = 422) => { if (!ok) throw new Fault(code, status); };

function createFake({ project = 'my-project', env = 'prod', app = 'my-app', key }) {
  const state = { licenses: new Map(), events: [], trials: [], users: [], idem: new Map(), eventSeq: 0 };
  const control = { requests: [], delayMs: 0, force: null, rateLimit: false, raw: null };

  function event(license, action, seat = null) { state.events.push({ id: ++state.eventSeq, license, action, seat, created: now() }); }
  function statusOf(l) {
    if (l.revoked) return 'revoked';
    if (l.expires && l.expires <= now()) return 'expired';
    return (l.mode === 'account' ? l.subject : l.devices.length) ? 'active' : 'pending';
  }
  const view = (l) => ({ id: l.id, label: l.label, mode: l.mode, subject: l.subject, features: l.features, seats: l.seats, hardware: l.hardware,
    created: l.created, expires: l.expires, revoked: l.revoked, code_until: l.code_until, devices: l.devices.map((d) => ({ ...d })), status: statusOf(l) });
  const find = (id) => { const l = state.licenses.get(typeof id === 'string' ? id : ''); check(l, 'unknown_license', 404); return l; };
  const lim = (b, max, d) => { const n = b.limit ?? d; check(Number.isInteger(n) && n >= 1 && n <= max, 'invalid_limit'); return n; };
  const off = (b) => { const n = b.offset ?? 0; check(Number.isInteger(n) && n >= 0 && n <= 100000, 'invalid_limit'); return n; };

  function invite(l) {
    const code = 'lic_' + hex(24); l.code_until = now() + 86400; l.code = code; event(l.id, 'invited');
    return { code, code_until: l.code_until };
  }

  const ops = {
    list(b) {
      const limit = lim(b, 100, 25), offset = off(b);
      let rows = [...state.licenses.values()].sort((a, c) => c.created - a.created || a.id.localeCompare(c.id));
      if (b.status) { check(['active', 'pending', 'expired', 'revoked'].includes(b.status), 'invalid_input'); rows = rows.filter((l) => statusOf(l) === b.status); }
      if (b.mode) { check(['account', 'device', 'combined'].includes(b.mode), 'invalid_input'); rows = rows.filter((l) => l.mode === b.mode); }
      if (b.search) { const s = String(b.search).toLowerCase(); rows = rows.filter((l) => l.label.toLowerCase().includes(s) || l.id === b.search || l.subject === b.search); }
      const page = rows.slice(offset, offset + limit + 1);
      return { licenses: page.slice(0, limit).map(view), more: page.length > limit, limit, offset, next_offset: page.length > limit ? offset + limit : null };
    },
    get(b) { const l = find(b.id); return { license: view(l), events: state.events.filter((e) => e.license === l.id).reverse().slice(0, 25).map(({ id, action, seat, created }) => ({ id, action, seat, created })) }; },
    events(b) {
      const l = find(b.id); const limit = lim(b, 100, 50); const before = b.before ?? 0; check(Number.isInteger(before) && before >= 0, 'invalid_limit');
      const all = state.events.filter((e) => e.license === l.id && (!before || e.id < before)).reverse();
      const events = all.slice(0, limit).map(({ id, action, seat, created }) => ({ id, action, seat, created }));
      return { events, more: all.length > limit, next_before: all.length > limit ? events[events.length - 1].id : null };
    },
    'users-search'(b) {
      const term = typeof b.search === 'string' ? b.search : ''; check(term.length >= 2);
      const limit = lim(b, 25, 10); const t = term.toLowerCase();
      return { users: state.users.filter((u) => u.email.toLowerCase().includes(t) || u.name.toLowerCase().includes(t) || u.id === term).slice(0, limit) };
    },
    trials(b) {
      const limit = lim(b, 100, 25), offset = off(b);
      let rows = state.trials; if (b.status) { check(['active', 'expired', 'reset'].includes(b.status)); rows = rows.filter((t) => t.status === b.status); }
      const page = rows.slice(offset, offset + limit + 1);
      return { trials: page.slice(0, limit), more: page.length > limit, limit, offset, next_offset: page.length > limit ? offset + limit : null };
    },
    issue(b) {
      check(['account', 'device', 'combined'].includes(b.mode)); const hardware = b.hardware ?? 'off'; check(['off', 'required', 'pinned'].includes(hardware));
      check(typeof b.label === 'string' && b.label.trim() && b.label.length <= 80);
      const subject = b.subject ?? ''; check(typeof subject === 'string' && subject.length <= 32);
      if (b.mode === 'device') check(subject === ''); else if (subject) check(state.users.find((u) => u.id === subject && u.active), 'invalid_user');
      const seats = b.seats ?? 0;
      check(Number.isInteger(seats) && (b.mode === 'account' ? seats === 0 && hardware === 'off' : seats >= 1 && seats <= 25), 'invalid_seats');
      check(hardware !== 'pinned' || seats === 1, 'pin_single_device'); if (hardware === 'pinned') check(/^[a-f0-9]{64}$/.test(b.fingerprint || ''), 'fingerprint_required');
      check(Array.isArray(b.features) && b.features.length >= 1 && b.features.length <= 16 && b.features.every((f) => /^[a-z][a-z0-9_]{0,39}$/.test(f)), 'invalid_features');
      check(Number.isInteger(b.days) && b.days >= 0 && b.days <= 3650, 'invalid_duration');
      const l = { id: hex(16), label: b.label.trim(), mode: b.mode, subject: subject || null, features: [...new Set(b.features)], seats, hardware, created: now(), expires: b.days === 0 ? null : now() + b.days * 86400, revoked: null, code_until: null, devices: [] };
      state.licenses.set(l.id, l); event(l.id, 'issued');
      if (b.mode === 'account' && subject) return { license: view(l) };
      const c = invite(l); return { license: view(l), code: c.code, code_until: c.code_until };
    },
    invite(b) {
      const l = find(b.id); check(!l.revoked && (!l.expires || l.expires > now()), 'inactive_license', 409);
      if (l.mode === 'account') check(!l.subject, 'claimed', 409); else check(l.devices.length < l.seats, 'seat_limit', 409);
      const c = invite(l); return { license: view(l), code: c.code, code_until: c.code_until };
    },
    extend(b) {
      const l = find(b.id); check(!l.revoked, 'inactive_license', 409); check(l.expires !== null, 'permanent', 409);
      check(Number.isInteger(b.days) && b.days >= 1 && b.days <= 3650, 'invalid_duration');
      l.expires = Math.max(now(), l.expires) + b.days * 86400; event(l.id, 'extend'); return { license: view(l) };
    },
    revoke(b) { const l = find(b.id); check(!l.revoked, 'inactive_license', 409); l.revoked = now(); l.code_until = null; l.devices = []; event(l.id, 'revoke'); return { license: view(l) }; },
    cancel(b) { const l = find(b.id); check(!l.revoked, 'inactive_license', 409); l.code_until = null; event(l.id, 'cancel'); return { license: view(l) }; },
    release(b) {
      const l = find(b.id); check(!l.revoked, 'inactive_license', 409);
      const i = l.devices.findIndex((d) => d.id === b.seat); check(i >= 0, 'stale', 409); l.devices.splice(i, 1); l.code_until = null; event(l.id, 'release', b.seat); return { license: view(l) };
    },
    'trial-reset'(b) {
      const t = typeof b.trial === 'string' && b.trial, s = typeof b.subject === 'string' && b.subject; check(!!t !== !!s);
      const hit = state.trials.filter((x) => x.status !== 'reset' && (t ? x.id === t : x.subject === s)); check(hit.length, 'unknown_trial', 404);
      hit.forEach((x) => { x.status = 'reset'; }); return { reset: hit.length };
    },
  };

  async function handle(req, res) {
    const chunks = []; let size = 0, over = false;
    for await (const c of req) { size += c.length; if (size > 4096) over = true; else chunks.push(c); }
    const reply = (status, body, headers = {}) => {
      const text = JSON.stringify(body);
      res.writeHead(status, { 'Content-Type': 'application/json', ...headers }); res.end(text);
    };
    const err = (e) => reply(e.status, { ok: false, code: e.code, message_key: e.code, ...(e.extra && Object.keys(e.extra).length ? { details: e.extra } : {}) }, e.status === 429 ? { 'Retry-After': '7' } : {});
    const entry = { method: req.method, url: req.url, headers: req.headers, body: null, op: null };
    control.requests.push(entry);
    try {
      if (control.delayMs) await new Promise((r) => setTimeout(r, control.delayMs));
      if (control.raw) { res.writeHead(control.raw.status, control.raw.headers || {}); return res.end(control.raw.body || ''); }
      const m = /^\/api\/v1\/projects\/([^/]+)\/envs\/([^/]+)\/apps\/([^/]+)\/licenses\/admin\/([a-z-]+)$/.exec(req.url.split('?')[0]);
      check(m, 'not_found', 404); check(req.method === 'POST', 'not_found', 404);
      check(m[1] === project && m[2] === env, 'not_found', 404); check(m[3] === app, 'unknown_app', 404);
      const op = entry.op = m[4];
      check(req.headers['x-project-key'] === key, 'denied', 403);
      check(!req.headers.origin, 'server_only', 403);
      check(READS.includes(op) || WRITES.includes(op), 'unknown_action', 404);
      check(/^application\/json/.test(req.headers['content-type'] || ''), 'json_required', 415);
      check(!over, 'too_large', 413);
      let body = {}; const text = Buffer.concat(chunks).toString('utf8');
      try { body = text ? JSON.parse(text) : {}; } catch { throw new Fault('invalid_json', 400); }
      check(body && typeof body === 'object' && !Array.isArray(body), 'invalid_json', 400);
      entry.body = body;
      if (control.rateLimit) throw new Fault('too_many', 429);
      if (control.force && (control.force.op === op || control.force.op === '*')) {
        if (control.force.hang) return;
        throw new Fault(control.force.code, control.force.status);
      }
      if (READS.includes(op)) return reply(200, { ok: true, ...ops[op](body) });
      const ik = req.headers['idempotency-key']; check(ik, 'idempotency_required', 400); check(/^[A-Za-z0-9_-]{8,64}$/.test(ik), 'invalid_idempotency_key');
      const hash = crypto.createHash('sha256').update(op + JSON.stringify(body, Object.keys(body).sort())).digest('hex');
      const prior = state.idem.get(ik);
      if (prior) { check(prior.hash === hash, 'idempotency_mismatch', 409); return reply(prior.status, prior.body, { 'Idempotent-Replay': 'true' }); }
      const result = { ok: true, ...ops[op](body) }; const status = op === 'issue' ? 201 : 200;
      state.idem.set(ik, { hash, status, body: result });
      return reply(status, result);
    } catch (e) {
      if (e instanceof Fault) return err(e);
      return reply(503, { ok: false, code: 'unavailable', message_key: 'unavailable' });
    }
  }

  const server = http.createServer((req, res) => { handle(req, res).catch(() => res.destroy()); });
  return {
    state, control, server, key,
    listen: () => new Promise((r) => server.listen(0, '127.0.0.1', () => r(server.address().port))),
    close: () => new Promise((r) => { server.closeAllConnections(); server.close(r); }),
    seed: {
      license(o = {}) {
        const l = { id: hex(16), label: 'Seeded', mode: 'device', subject: null, features: ['pro'], seats: 2, hardware: 'off', created: now() - 100, expires: now() + 30 * 86400, revoked: null, code_until: null, devices: [], ...o };
        state.licenses.set(l.id, l); event(l.id, 'issued'); return l;
      },
      user(o = {}) { const u = { id: hex(8), email: 'user@example.org', name: 'Sample User', active: true, verified: true, ...o }; state.users.push(u); return u; },
      trial(o = {}) { const t = { id: hex(8), app, device: hex(4), hardware: true, subject: null, features: ['pro'], started: now() - 3600, expires: now() + 86400, status: 'active', ...o }; state.trials.push(t); return t; },
    },
    requests: () => control.requests.filter((r) => r.op),
  };
}

module.exports = { createFake };
