'use strict';
const http = require('node:http');
const fs = require('node:fs');
const path = require('node:path');
const net = require('node:net');
const crypto = require('node:crypto');
const { AppError, describe } = require('./errors');
const { Sessions, LoginLimiter, parseCookies, cookie, safeEqual } = require('./security');
const { verifyPassword } = require('./password');
const { makeViews, qs } = require('./views');
const { parseIssue, parseDays } = require('./forms');
const { str, arr, obj, int } = require('./format');
const { raw } = require('./html');

const SESSION_COOKIE = 'la_session';
const PRE_COOKIE = 'la_pre';
const ID = /^[A-Za-z0-9_-]{1,32}$/;
const IDEM = /^[a-f0-9]{32}$/;
const STATUSES = ['active', 'pending', 'expired', 'revoked'];
const MODES = ['device', 'account', 'combined'];
const TYPES = { '.css': 'text/css; charset=utf-8', '.js': 'text/javascript; charset=utf-8', '.svg': 'image/svg+xml' };
const PAGE = 25;

const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; font-src 'self'; object-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'";
const newIdem = () => crypto.randomBytes(16).toString('hex');

function defaultLog(line) { process.stdout.write(line + '\n'); }

function loadStatic(dir) {
  const files = new Map();
  for (const name of fs.existsSync(dir) ? fs.readdirSync(dir) : []) {
    const type = TYPES[path.extname(name)];
    const full = path.join(dir, name);
    if (!type || !fs.statSync(full).isFile()) continue;
    const body = fs.readFileSync(full);
    files.set(name, { body, type, etag: '"' + crypto.createHash('sha1').update(body).digest('hex').slice(0, 20) + '"' });
  }
  return files;
}

function createApp({ config, upstream, log = defaultLog, now = () => Date.now(), publicDir = path.join(__dirname, '..', 'public') }) {
  const views = makeViews(config);
  const sessions = new Sessions({ secret: config.sessionSecret, ttlSeconds: config.sessionSeconds, bootId: config.bootId, now, stateFile: config.stateFile });
  const limiter = new LoginLimiter({ now });
  const statics = loadStatic(publicDir);
  const started = now();

  const scrub = (text) => (config.serverKey ? text.split(config.serverKey).join('[redacted]') : text);
  const emit = (obj2) => { try { log(scrub(JSON.stringify({ t: new Date(now()).toISOString(), ...obj2 }))); } catch { /* never break a request because of logging */ } };
  const audit = (ctx, action, fields = {}) => emit({ type: 'audit', action, user: ctx.session ? ctx.session.user : null, ip: ctx.ip, ...fields });

  // ---- low level helpers ----------------------------------------------------------------------------------------
  function clientIp(req) {
    let ip = req.socket.remoteAddress || '';
    if (config.trustProxy) {
      const parts = String(req.headers['x-forwarded-for'] || '').split(',').map((x) => x.trim()).filter(Boolean);
      const last = parts[parts.length - 1];
      if (last && net.isIP(last)) ip = last;
    }
    return ip.replace(/^::ffff:/, '') || 'unknown';
  }

  function applyHeaders(res) {
    res.setHeader('Content-Security-Policy', CSP);
    res.setHeader('X-Content-Type-Options', 'nosniff');
    res.setHeader('Referrer-Policy', 'no-referrer');
    res.setHeader('X-Frame-Options', 'DENY');
    res.setHeader('Cross-Origin-Opener-Policy', 'same-origin');
    res.setHeader('Cross-Origin-Resource-Policy', 'same-origin');
    res.setHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');
    res.setHeader('X-Robots-Tag', 'noindex, nofollow');
    res.setHeader('Cache-Control', 'no-store');
    if (config.cookieSecure) res.setHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
  }

  function send(ctx, status, body, type = 'text/html; charset=utf-8', headers = {}) {
    const res = ctx.res;
    const buf = Buffer.from(String(body), 'utf8');
    for (const [k, v] of Object.entries(headers)) res.setHeader(k, v);
    res.statusCode = status;
    res.setHeader('Content-Type', type);
    res.setHeader('Content-Length', buf.length);
    res.end(ctx.method === 'HEAD' ? undefined : buf);
  }
  const html = (ctx, status, view, headers) => send(ctx, status, view.toString(), 'text/html; charset=utf-8', headers);
  const json = (ctx, status, value) => send(ctx, status, JSON.stringify(value), 'application/json; charset=utf-8');
  function redirect(ctx, location, cookies = []) {
    ctx.res.setHeader('Location', location);
    if (cookies.length) ctx.res.setHeader('Set-Cookie', cookies);
    send(ctx, 303, '', 'text/plain; charset=utf-8');
  }
  const sessionCookie = (value, maxAge) => cookie(SESSION_COOKIE, value, { maxAge, secure: config.cookieSecure });

  function fail(ctx, e, extra = {}) {
    const d = describe(e);
    const headers = d.retryAfter ? { 'Retry-After': String(d.retryAfter) } : {};
    return html(ctx, d.http, views.errorPage(ctx, d, extra), headers);
  }

  async function readForm(ctx) {
    const type = String(ctx.req.headers['content-type'] || '');
    if (!/^application\/x-www-form-urlencoded\s*(;|$)/i.test(type)) throw new AppError('unsupported_media', { http: 415 });
    const limit = config.bodyLimit;
    const declared = Number(ctx.req.headers['content-length']);
    if (Number.isFinite(declared) && declared > limit) { ctx.res.setHeader('Connection', 'close'); throw new AppError('payload_too_large', { http: 413 }); }
    const chunks = [];
    let size = 0;
    for await (const chunk of ctx.req) {
      size += chunk.length;
      if (size > limit) { ctx.res.setHeader('Connection', 'close'); throw new AppError('payload_too_large', { http: 413 }); }
      chunks.push(chunk);
    }
    const form = Object.create(null);
    let n = 0;
    for (const [k, v] of new URLSearchParams(Buffer.concat(chunks).toString('utf8'))) {
      if (++n > 60) break;
      if (!(k in form) && k.length <= 40) form[k] = v;
    }
    return form;
  }

  function sameOrigin(ctx) {
    const h = ctx.req.headers;
    if (h['sec-fetch-site'] && !['same-origin', 'none'].includes(h['sec-fetch-site'])) return false;
    if (h.origin === undefined) return true;
    // With Referrer-Policy: no-referrer browsers send "Origin: null" on same-site form posts. Accept it only when the
    // browser also vouches for it with Sec-Fetch-Site: same-origin (the CSRF token still applies on top).
    if (h.origin === 'null') return h['sec-fetch-site'] === 'same-origin';
    let host;
    try { host = new URL(h.origin).host; } catch { return false; }
    const want = (config.trustProxy && h['x-forwarded-host']) || h.host;
    return typeof want === 'string' && host.toLowerCase() === want.split(',')[0].trim().toLowerCase();
  }

  const idemOf = (form) => {
    if (typeof form.idem !== 'string' || !IDEM.test(form.idem)) throw new AppError('invalid_form', { http: 400 });
    return form.idem;
  };

  // ---- upstream wrappers ----------------------------------------------------------------------------------------
  const read = (op, body) => upstream.call(op, body).then((r) => r.data);

  /** A change: always sends the form's Idempotency-Key and writes one audit line, with ids only. */
  async function change(ctx, op, body, idem, fields = {}, pick = () => ({})) {
    try {
      const r = await upstream.call(op, body, { idem });
      audit(ctx, 'license.' + op, { ok: true, ...fields, ...pick(r.data), replay: r.replay });
      return r;
    } catch (e) {
      const d = describe(e);
      audit(ctx, 'license.' + op, { ok: false, ...fields, code: d.code, status: d.status });
      throw e;
    }
  }

  // ---- handlers -------------------------------------------------------------------------------------------------
  const H = {};
  const idLike = (v) => { const s = str(v); return ID.test(s) ? s : ''; };
  const idem = () => newIdem();

  H.health = async (ctx) => {
    if (ctx.url.searchParams.get('deep') === '1') {
      if (!ctx.session) return json(ctx, 401, { ok: false });
      try { await read('list', { limit: 1 }); return json(ctx, 200, { ok: true, upstream: true }); }
      catch (e) { const d = describe(e); return json(ctx, 503, { ok: false, upstream: false, code: d.code, status: d.status }); }
    }
    return json(ctx, 200, { ok: true });
  };

  const preCookie = (value, maxAge = 900) => cookie(PRE_COOKIE, value, { maxAge, secure: config.cookieSecure });

  H.loginForm = async (ctx) => {
    if (ctx.session) return redirect(ctx, '/');
    const pre = crypto.randomBytes(18).toString('base64url');
    const notice = ctx.url.searchParams.get('ok') === 'signed_out' ? 'Signed out.' : '';
    html(ctx, 200, views.login({ token: sessions.loginToken(pre), notice }), { 'Set-Cookie': preCookie(pre) });
  };

  H.login = async (ctx) => {
    const form = ctx.form;
    const again = (status, error, headers = {}) => {
      const next = crypto.randomBytes(18).toString('base64url');
      html(ctx, status, views.login({ token: sessions.loginToken(next), error }), { 'Set-Cookie': preCookie(next), ...headers });
    };
    if (!sessions.checkLoginToken(ctx.cookies[PRE_COOKIE], form._csrf)) return again(403, describe(new AppError('csrf', { http: 403 })));
    const gate = limiter.check(ctx.ip);
    if (!gate.allowed) {
      audit(ctx, 'login.blocked', { ok: false });
      return again(429, { code: 'too_many_attempts', message: `Too many failed sign-in attempts. Try again in ${gate.retryAfter} s.` }, { 'Retry-After': String(gate.retryAfter) });
    }
    const user = str(form.username).slice(0, 64), password = str(form.password).slice(0, 256);
    // Both checks always run, so timing does not reveal which one was wrong.
    const userOk = safeEqual(user, config.adminUser);
    const passOk = await verifyPassword(password, config.passwordHash);
    if (!(userOk && passOk)) {
      limiter.fail(ctx.ip);
      audit(ctx, 'login.failed', { ok: false });
      return again(401, { code: 'invalid_credentials', message: 'Wrong username or password.' });
    }
    limiter.success(ctx.ip);
    const remember = form.remember === '1';
    const s = sessions.create(config.adminUser, remember ? config.rememberSeconds : undefined);
    ctx.session = { user: config.adminUser, sid: s.sid };
    audit(ctx, 'login.ok', { ok: true });
    redirect(ctx, '/', [sessionCookie(s.token, s.maxAge), preCookie('', 0)]);
  };

  H.logout = async (ctx) => {
    sessions.revoke(ctx.session.sid, ctx.session.exp);
    audit(ctx, 'logout', { ok: true });
    redirect(ctx, '/login?ok=signed_out', [sessionCookie('', 0)]);
  };
  H.logoutAll = async (ctx) => {
    sessions.logoutAll();
    audit(ctx, 'logout.all', { ok: true });
    redirect(ctx, '/login?ok=signed_out', [sessionCookie('', 0)]);
  };

  H.dashboard = async (ctx) => {
    const [listed, trialsPage] = await Promise.all([read('list', { limit: 100 }), read('trials', { status: 'active', limit: 100 })]);
    const licenses = arr(listed.licenses);
    const events = [];
    await Promise.all(licenses.slice(0, 5).map(async (l) => {
      try {
        const r = await read('events', { id: str(l.id), limit: 5 });
        for (const e of arr(r.events)) events.push({ ...obj(e), license: l.id, label: l.label });
      } catch { /* a missing timeline must not hide the overview */ }
    }));
    events.sort((a, b) => int(b.created) - int(a.created));
    html(ctx, 200, views.dashboard(ctx, { licenses, more: !!listed.more, trials: { n: arr(trialsPage.trials).length, more: !!trialsPage.more }, events: events.slice(0, 10), flash: ctx.url.searchParams.get('ok') }));
  };

  const offsetOf = (url) => { const n = Number(url.searchParams.get('offset') || 0); return Number.isInteger(n) && n >= 0 && n <= 100000 ? n : 0; };

  function csvCell(value) {
    const text = str(value).replace(/(?:lic_|ecs_)[a-zA-Z0-9_-]{16,}/g, '[redacted]');
    const safe = /^[\s\u0000-\u001f]*[=+@-]/.test(text) ? "'" + text : text;
    return '"' + safe.replaceAll('"', '""') + '"';
  }

  async function exportLicenses(ctx, filters) {
    const lines = ['ID,Label,Status,Mode,Seats,Created (UTC),Expires (UTC)'];
    const date = (seconds) => Number.isInteger(seconds) && seconds > 0 && seconds <= 8640000000000
      ? new Date(seconds * 1000).toISOString() : '';
    let offset = 0;
    for (;;) {
      const page = await read('list', { ...filters, limit: 100, offset });
      const rows = arr(page.licenses).map(obj);
      for (const r of rows) {
        lines.push([r.id, r.label, r.status, r.mode, r.seats, date(r.created), date(r.expires)].map(csvCell).join(','));
      }
      if (!page.more) break;
      offset += rows.length;
      if (!rows.length || offset > 100000) throw new AppError('invalid_response');
    }
    send(ctx, 200, lines.join('\r\n') + '\r\n', 'text/csv; charset=utf-8',
      { 'Content-Disposition': 'attachment; filename="licenses.csv"' });
  }

  H.licenses = async (ctx) => {
    const q = ctx.url.searchParams;
    const filters = { search: str(q.get('search')).trim().slice(0, 80), status: STATUSES.includes(q.get('status')) ? q.get('status') : '', mode: MODES.includes(q.get('mode')) ? q.get('mode') : '' };
    const applied = Object.fromEntries(Object.entries(filters).filter(([, v]) => v));
    if (ctx.url.pathname === '/licenses.csv') return exportLicenses(ctx, applied);
    const offset = offsetOf(ctx.url);
    const r = await read('list', { ...applied, limit: PAGE, offset });
    html(ctx, 200, views.licenses(ctx, { rows: arr(r.licenses).map(obj), filters, offset, limit: PAGE, more: !!r.more, flash: q.get('ok') }));
  };

  async function renderDetail(ctx, id, { error, failed, flash } = {}) {
    const r = await read('get', { id });
    const events = arr(r.events).map(obj);
    const idemFor = (name) => (failed && failed.name === name ? failed.idem : newIdem());
    const status = error ? describe(error).http : 200;
    html(ctx, status, views.licenseDetail(ctx, { license: r.license, events, moreEvents: events.length >= 25 ? int(events[events.length - 1].id) : 0, idem: idemFor, error, flash }));
  }
  H.detail = async (ctx, m) => renderDetail(ctx, m[1], { flash: ctx.url.searchParams.get('ok') });

  H.events = async (ctx, m) => {
    const before = Number(ctx.url.searchParams.get('before') || 0);
    const b = Number.isInteger(before) && before > 0 ? before : 0;
    const [g, ev] = await Promise.all([read('get', { id: m[1] }), read('events', { id: m[1], limit: 50, ...(b ? { before: b } : {}) })]);
    html(ctx, 200, views.eventsPage(ctx, { license: g.license, events: ev.events, next: ev.more ? ev.next_before : 0, before: b }));
  };

  const blank = { label: '', mode: 'device', seats: '1', hardware: 'off', fingerprint: '', subject: '', features: 'pro', duration: 'days', days: '30' };
  H.newForm = async (ctx) => {
    const q = ctx.url.searchParams;
    const user = idLike(q.get('user'));
    const v = { ...blank };
    if (MODES.includes(q.get('mode'))) v.mode = q.get('mode');
    if (user) Object.assign(v, { mode: 'account', subject: user });
    if (/^[1-9]\d?$/.test(q.get('seats')) && Number(q.get('seats')) <= 25) v.seats = q.get('seats');
    if (q.get('days') === '0') v.duration = 'permanent';
    else if (/^[1-9]\d{0,3}$/.test(q.get('days')) && Number(q.get('days')) <= 3650) v.days = q.get('days');
    html(ctx, 200, views.issueForm(ctx, { v, idem: idem() }));
  };

  H.issue = async (ctx) => {
    const key = idemOf(ctx.form);
    const parsed = parseIssue(ctx.form);
    if (!parsed.ok) return html(ctx, 422, views.issueForm(ctx, { v: parsed.values, errors: parsed.errors, idem: key }));
    const b = parsed.body;
    try {
      const r = await change(ctx, 'issue', b, key, { mode: b.mode, seats: b.seats, days: b.days, hardware: b.hardware }, (d) => ({ license: idLike(obj(d.license).id) }));
      html(ctx, 200, views.issued(ctx, { defaults: { mode: b.mode, seats: b.seats, days: b.days }, license: r.data.license, code: typeof r.data.code === 'string' ? r.data.code : '', until: r.data.code_until, replay: r.replay }));
    } catch (e) {
      if (!(e instanceof AppError)) throw e;
      html(ctx, describe(e).http, views.issueForm(ctx, { v: parsed.values, error: e, idem: key }));
    }
  };

  async function renderRevoke(ctx, id, key, error) {
    const r = await read('get', { id });
    html(ctx, error ? describe(error).http : 200, views.revokeConfirm(ctx, { license: r.license, idem: key, error }));
  }
  H.revokeForm = async (ctx, m) => renderRevoke(ctx, m[1], idem());

  H.action = async (ctx, m) => {
    const id = m[1], op = m[2], form = ctx.form;
    const key = idemOf(form);
    const fields = { license: id };
    let failedName = op;
    try {
      if (op === 'invite') {
        const r = await change(ctx, 'invite', { id }, key, fields);
        return html(ctx, 200, views.invited(ctx, { license: obj(r.data.license), code: str(r.data.code), until: r.data.code_until, replay: r.replay }));
      }
      if (op === 'extend') {
        const days = parseDays(form.days);
        if (!days) throw new AppError('invalid_duration', { http: 422 });
        await change(ctx, 'extend', { id, days }, key, { ...fields, days });
        return redirect(ctx, `/licenses/${id}?ok=extended`);
      }
      if (op === 'release') {
        const seat = idLike(form.seat);
        if (!seat) throw new AppError('invalid_form', { http: 400 });
        failedName = 'release-' + seat;
        await change(ctx, 'release', { id, seat }, key, { ...fields, seat });
        return redirect(ctx, `/licenses/${id}?ok=released`);
      }
      if (op === 'cancel') {
        await change(ctx, 'cancel', { id }, key, fields);
        return redirect(ctx, `/licenses/${id}?ok=canceled`);
      }
      // revoke: the owner must type the label or the ID
      const typed = str(form.confirm).trim();
      const current = obj((await read('get', { id })).license);
      if (!typed || !(safeEqual(typed, str(current.label).trim()) || safeEqual(typed, str(current.id)))) {
        audit(ctx, 'license.revoke', { ok: false, ...fields, code: 'wrong_confirmation' });
        return renderRevoke(ctx, id, key, new AppError('wrong_confirmation', { http: 422 }));
      }
      await change(ctx, 'revoke', { id }, key, fields);
      return redirect(ctx, `/licenses/${id}?ok=revoked`);
    } catch (e) {
      if (!(e instanceof AppError)) throw e;
      if (op === 'revoke') return renderRevoke(ctx, id, key, e);
      return renderDetail(ctx, id, { error: e, failed: { name: failedName, idem: key } });
    }
  };

  async function renderTrials(ctx, { error, failed, flash = {} } = {}) {
    const status = ['active', 'expired', 'reset'].includes(ctx.url.searchParams.get('status')) ? ctx.url.searchParams.get('status') : '';
    const offset = offsetOf(ctx.url);
    const r = await read('trials', { ...(status ? { status } : {}), limit: PAGE, offset });
    const idemFor = (name) => (failed && failed.name === name ? failed.idem : newIdem());
    html(ctx, error ? describe(error).http : 200, views.trials(ctx, { rows: arr(r.trials).map(obj), status, offset, limit: PAGE, more: !!r.more, idem: idemFor, error, flash }));
  }
  H.trials = async (ctx) => renderTrials(ctx, { flash: { key: ctx.url.searchParams.get('ok'), n: ctx.url.searchParams.get('n') } });

  H.trialReset = async (ctx) => {
    const form = ctx.form, key = idemOf(form);
    const trial = idLike(form.trial), subject = idLike(form.subject);
    try {
      if (!!trial === !!subject) throw new AppError('invalid_form', { http: 400 });
      const r = await change(ctx, 'trial-reset', trial ? { trial } : { subject }, key, trial ? { trial } : { subject });
      const n = Number.isInteger(r.data.reset) ? Math.min(r.data.reset, 999) : 0;
      redirect(ctx, `/trials?ok=trial_reset&n=${n}`);
    } catch (e) {
      if (!(e instanceof AppError)) throw e;
      await renderTrials(ctx, { error: e, failed: { name: trial ? 'trial-' + trial : subject ? 'trial-account' : '', idem: key } });
    }
  };

  H.users = async (ctx) => {
    const search = str(ctx.url.searchParams.get('search')).trim().slice(0, 80);
    let rows = null, error;
    if (search.length >= 2) {
      try { rows = arr((await read('users-search', { search, limit: 25 })).users).map(obj); } catch (e) { if (!(e instanceof AppError)) throw e; error = e; }
    }
    html(ctx, error ? describe(error).http : 200, views.users(ctx, { search, rows, error, idem: () => newIdem() }));
  };

  H.usersJson = async (ctx) => {
    const search = str(ctx.url.searchParams.get('search')).trim().slice(0, 80);
    if (search.length < 2) return json(ctx, 200, { users: [] });
    try {
      const users = arr((await read('users-search', { search, limit: 10 })).users).map(obj).map((u) => ({ id: str(u.id).slice(0, 40), name: str(u.name).slice(0, 80), email: str(u.email).slice(0, 120), active: !!u.active }));
      json(ctx, 200, { users });
    } catch (e) {
      if (!(e instanceof AppError)) throw e;
      const d = describe(e);
      json(ctx, d.http, { users: [], error: { code: d.code, message: d.message } });
    }
  };

  H.static = async (ctx, m) => {
    const file = statics.get(m[1]);
    if (!file) return notFound(ctx);
    const res = ctx.res;
    res.setHeader('Cache-Control', 'no-cache');
    res.setHeader('ETag', file.etag);
    if (ctx.req.headers['if-none-match'] === file.etag) { res.statusCode = 304; return res.end(); }
    send(ctx, 200, file.body, file.type);
  };

  function notFound(ctx) {
    return html(ctx, 404, views.errorPage(ctx, describe(new AppError('not_found_page', { http: 404 })), { title: 'Page not found' }));
  }

  // ---- routing --------------------------------------------------------------------------------------------------
  const ROUTES = [
    ['GET', /^\/healthz$/, H.health, 'open'],
    ['GET', /^\/static\/([A-Za-z0-9._-]{1,60})$/, H.static, 'open'],
    ['GET', /^\/login$/, H.loginForm, 'open'],
    ['POST', /^\/login$/, H.login, 'login'],
    ['POST', /^\/logout$/, H.logout, 'auth'],
    ['POST', /^\/logout-all$/, H.logoutAll, 'auth'],
    ['GET', /^\/$/, H.dashboard, 'auth'],
    ['GET', /^\/licenses\.csv$/, H.licenses, 'auth'],
    ['GET', /^\/licenses$/, H.licenses, 'auth'],
    ['GET', /^\/licenses\/new$/, H.newForm, 'auth'],
    ['POST', /^\/licenses\/new$/, H.issue, 'auth'],
    ['GET', /^\/licenses\/([A-Za-z0-9_-]{1,32})$/, H.detail, 'auth'],
    ['GET', /^\/licenses\/([A-Za-z0-9_-]{1,32})\/events$/, H.events, 'auth'],
    ['GET', /^\/licenses\/([A-Za-z0-9_-]{1,32})\/revoke$/, H.revokeForm, 'auth'],
    ['POST', /^\/licenses\/([A-Za-z0-9_-]{1,32})\/(invite|extend|release|cancel|revoke)$/, H.action, 'auth'],
    ['GET', /^\/trials$/, H.trials, 'auth'],
    ['POST', /^\/trials\/reset$/, H.trialReset, 'auth'],
    ['GET', /^\/users$/, H.users, 'auth'],
    ['GET', /^\/users\.json$/, H.usersJson, 'auth'],
  ];

  async function handle(req, res) {
    applyHeaders(res);
    const ctx = { req, res, method: req.method, ip: clientIp(req), now: now(), cookies: parseCookies(req.headers.cookie), session: null, form: null, url: null };
    try {
      if (!['GET', 'HEAD', 'POST'].includes(ctx.method)) { res.setHeader('Allow', 'GET, HEAD, POST'); throw new AppError('method_not_allowed', { http: 405 }); }
      const target = String(req.url || '');
      if (target.length > 2048 || !target.startsWith('/')) throw new AppError('not_found_page', { http: 404 });
      ctx.url = new URL(target, 'http://localhost');
      const v = sessions.verify(ctx.cookies[SESSION_COOKIE]);
      if (v) ctx.session = { ...v, csrf: sessions.csrf(v.sid) };
      const method = ctx.method === 'HEAD' ? 'GET' : ctx.method;
      let matched = null, pathMatch = false;
      for (const route of ROUTES) {
        const m = route[1].exec(ctx.url.pathname);
        if (!m) continue;
        pathMatch = true;
        if (route[0] === method) { matched = { route, m }; break; }
      }
      if (!matched) {
        if (pathMatch) { res.setHeader('Allow', 'GET, HEAD, POST'); throw new AppError('method_not_allowed', { http: 405 }); }
        return notFound(ctx);
      }
      const [, , handler, mode] = matched.route;
      if (mode === 'auth' && !ctx.session) {
        if (method === 'POST') res.setHeader('Connection', 'close');
        return redirect(ctx, '/login');
      }
      if (method === 'POST') {
        if (!sameOrigin(ctx)) { res.setHeader('Connection', 'close'); throw new AppError('forbidden_origin', { http: 403 }); }
        ctx.form = await readForm(ctx);
        if (mode === 'auth' && !sessions.checkCsrf(ctx.session.sid, ctx.form._csrf)) throw new AppError('csrf', { http: 403 });
      }
      await handler(ctx, matched.m);
    } catch (e) {
      if (res.headersSent) { res.destroy(); return; }
      if (!(e instanceof AppError)) emit({ type: 'error', name: e && e.name, message: e && String(e.message).slice(0, 200) });
      fail(ctx, e instanceof AppError ? e : new Error('x'), {});
    }
  }

  const server = http.createServer((req, res) => { handle(req, res).catch(() => { try { res.destroy(); } catch { /* ignore */ } }); });
  server.headersTimeout = 20000; server.requestTimeout = 30000; server.keepAliveTimeout = 5000; server.maxRequestsPerSocket = 200;
  return { server, handle, sessions, limiter, emit, scrub, started };
}

module.exports = { createApp };
