'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { start, KEY, PASSWORD } = require('./helpers');

const CSP_PARTS = ["default-src 'self'", "script-src 'self'", "style-src 'self'", "img-src 'self' data:", "connect-src 'self'", "frame-ancestors 'none'", "base-uri 'none'", "form-action 'self'"];

test('login success sets a hardened cookie; failures are generic', async () => {
  const t = await start();
  try {
    const bad = await t.client.login('admin', 'wrong password!!');
    assert.equal(bad.status, 401);
    assert.match(bad.text, /Wrong username or password/);
    const badUser = await t.client.login('nobody', PASSWORD);
    assert.equal(badUser.status, 401);
    assert.match(badUser.text, /Wrong username or password/);
    const c2 = t.newClient();
    const ok = await c2.login();
    assert.equal(ok.status, 303);
    const set = ok.headers.getSetCookie().find((x) => x.startsWith('la_session='));
    assert.match(set, /HttpOnly/); assert.match(set, /SameSite=Strict/); assert.match(set, /Secure/); assert.match(set, /Max-Age=28800/);
    assert.equal((await c2.get('/')).status, 200);
  } finally { await t.close(); }
});

test('unauthenticated requests are sent to the login page', async () => {
  const t = await start();
  try {
    for (const p of ['/', '/licenses', '/licenses/new', '/users', '/users.json?search=ab']) {
      const r = await t.client.get(p);
      assert.equal(r.status, 303, p); assert.equal(r.location, '/login');
    }
    const post = await t.client.post('/licenses/new', { label: 'x' });
    assert.equal(post.status, 303);
    assert.equal(t.fake.requests().length, 0);
  } finally { await t.close(); }
});

test('brute force: per-IP lockout with growing delay, even for the right password', async () => {
  let now = Date.now();
  const t = await start({ clock: () => now });
  try {
    for (let i = 0; i < 3; i++) assert.equal((await t.client.login('admin', 'nope nope nope')).status, 401);
    const locked = await t.client.login();
    assert.equal(locked.status, 429);
    assert.ok(Number(locked.headers.get('retry-after')) >= 1);
    assert.match(locked.text, /Try again in/);
    now += 6000;
    assert.equal((await t.client.login('admin', 'nope nope nope')).status, 401); // 4th failure
    now += 6000;
    assert.equal((await t.client.login()).status, 429, 'second lock is longer than 6 s');
    now += 11000;
    assert.equal((await t.client.login()).status, 303);
  } finally { await t.close(); }
});

test('brute force: failures from many addresses slow sign-in down but never lock the owner out (F-12)', async () => {
  const t = await start({ env: { TRUST_PROXY: '1' } });
  try {
    for (let i = 0; i < 18; i++) {
      const page = await t.client.get('/login', { headers: { 'X-Forwarded-For': `203.0.113.${i + 1}` } });
      const r = await t.client.post('/login', { _csrf: t.client.token(page.text), username: 'admin', password: 'wrong wrong wrong' }, { headers: { 'X-Forwarded-For': `203.0.113.${i + 1}` } });
      assert.equal(r.status, 401);
    }
    const page = await t.client.get('/login', { headers: { 'X-Forwarded-For': '198.51.100.9' } });
    const started = Date.now();
    const r = await t.client.post('/login', { _csrf: t.client.token(page.text), username: 'admin', password: PASSWORD }, { headers: { 'X-Forwarded-For': '198.51.100.9' } });
    assert.equal(r.status, 303, 'the owner still gets in');
    assert.ok(Date.now() - started >= 250, 'but is slowed while a flood is under way');
  } finally { await t.close(); }
});

test('sessions expire, reject tampering, rotate on login and end on logout', async () => {
  let now = Date.now();
  const t = await start({ clock: () => now });
  try {
    await t.client.login();
    const first = t.client.jar.get('la_session');
    assert.equal((await t.client.get('/')).status, 200);
    // tampering: flip a character of the signature, and forge a payload with the old signature
    const [body, sig] = first.split('.');
    const flipped = body + '.' + (sig[0] === 'A' ? 'B' : 'A') + sig.slice(1);
    const forged = Buffer.from(JSON.stringify({ u: 'admin', s: 'x', i: 1, e: 9999999999, p: 'x.0' })).toString('base64url') + '.' + sig;
    for (const bad of [flipped, forged, 'garbage', '', body]) {
      const c = t.newClient(); c.jar.set('la_session', bad);
      assert.equal((await c.get('/')).status, 303);
    }
    // rotation: a second login gives a different session id
    const c2 = t.newClient(); await c2.login();
    assert.notEqual(c2.jar.get('la_session'), first);
    // logout ends only that session
    const out = await t.client.submit('/', '/logout');
    assert.equal(out.status, 303);
    const stolen = t.newClient(); stolen.jar.set('la_session', first);
    assert.equal((await stolen.get('/')).status, 303, 'a logged-out cookie must not work again');
    assert.equal((await c2.get('/')).status, 200);
    // log out everywhere ends every session
    const everywhere = await c2.submit('/', '/logout-all');
    assert.equal(everywhere.status, 303);
    const c3 = t.newClient(); await c3.login();
    assert.equal((await c3.get('/')).status, 200);
    const old = t.newClient(); old.jar.set('la_session', c2.jar.get('la_session') || '');
    // expiry
    now += 8 * 3600 * 1000 + 5000;
    assert.equal((await c3.get('/')).status, 303);
  } finally { await t.close(); }
});

test('logout everywhere invalidates other browsers', async () => {
  const t = await start();
  try {
    const a = t.newClient(), b = t.newClient();
    await a.login(); await b.login();
    assert.equal((await b.get('/')).status, 200);
    await a.submit('/', '/logout-all');
    assert.equal((await b.get('/')).status, 303);
  } finally { await t.close(); }
});

test('CSRF: every POST needs the session token, a foreign origin is refused', async () => {
  const t = await start();
  try {
    const other = t.newClient(); await other.login();
    await t.client.login();
    const page = await t.client.get('/licenses/new');
    const idem = t.client.idem(page.text);
    const form = { label: 'x', mode: 'device', seats: '1', hardware: 'off', features: 'pro', duration: 'days', days: '30', idem };
    assert.equal((await t.client.post('/licenses/new', form)).status, 403);
    assert.equal((await t.client.post('/licenses/new', { ...form, _csrf: 'f'.repeat(64) })).status, 403);
    const foreign = await other.get('/licenses/new');
    assert.equal((await t.client.post('/licenses/new', { ...form, _csrf: other.token(foreign.text) })).status, 403, 'a token of another session');
    const good = t.client.token(page.text);
    assert.equal((await t.client.post('/licenses/new', { ...form, _csrf: good }, { headers: { Origin: 'http://evil.example' } })).status, 403);
    assert.equal((await t.client.post('/licenses/new', { ...form, _csrf: good }, { headers: { 'Sec-Fetch-Site': 'cross-site' } })).status, 403);
    assert.equal(t.fake.requests().length, 0, 'nothing reached the API');
    const ok = await t.client.post('/licenses/new', { ...form, _csrf: good }, { headers: { Origin: t.base } });
    assert.equal(ok.status, 200);
    // login form is protected too
    assert.equal((await t.newClient().post('/login', { username: 'admin', password: PASSWORD })).status, 403);
  } finally { await t.close(); }
});

test('Origin: null (sent by browsers under Referrer-Policy: no-referrer) is accepted only with Sec-Fetch-Site: same-origin', async () => {
  const t = await start();
  try {
    await t.client.login();
    const page = await t.client.get('/licenses/new');
    const idem = t.client.idem(page.text);
    const good = t.client.token(page.text);
    const form = { label: 'x', mode: 'device', seats: '1', hardware: 'off', features: 'pro', duration: 'days', days: '30', idem, _csrf: good };
    assert.equal((await t.client.post('/licenses/new', form, { headers: { Origin: 'null' } })).status, 403, 'null without Sec-Fetch-Site');
    assert.equal((await t.client.post('/licenses/new', form, { headers: { Origin: 'null', 'Sec-Fetch-Site': 'cross-site' } })).status, 403, 'null from another site');
    assert.equal((await t.client.post('/licenses/new', form, { headers: { Origin: 'null', 'Sec-Fetch-Site': 'same-origin' } })).status, 200, 'null from this site');
  } finally { await t.close(); }
});

test('request checks: content type, body size, methods, unknown paths', async () => {
  const t = await start();
  try {
    await t.client.login();
    const page = await t.client.get('/licenses/new');
    const json = await t.client.request('POST', '/licenses/new', { body: '{}', headers: { 'Content-Type': 'application/json' } });
    assert.equal(json.status, 415);
    const big = await t.client.post('/licenses/new', { _csrf: t.client.token(page.text), label: 'x'.repeat(20000) });
    assert.equal(big.status, 413);
    for (const m of ['PUT', 'DELETE', 'PATCH', 'OPTIONS']) assert.equal((await t.client.request(m, '/')).status, 405, m);
    assert.equal((await t.client.post('/licenses', {})).status, 405);
    assert.equal((await t.client.get('/nope')).status, 404);
    assert.equal((await t.client.get('/licenses/' + 'a'.repeat(40))).status, 404);
    assert.equal((await t.client.get('/' + 'a'.repeat(3000))).status, 404);
    assert.equal((await t.client.request('HEAD', '/healthz')).status, 200);
  } finally { await t.close(); }
});

test('static files: only the public folder, no traversal', async () => {
  const t = await start();
  try {
    const css = await t.client.get('/static/app.css');
    assert.equal(css.status, 200); assert.match(css.headers.get('content-type'), /text\/css/);
    assert.equal((await t.client.get('/static/app.js')).status, 200);
    const etag = css.headers.get('etag');
    assert.equal((await t.client.get('/static/app.css', { headers: { 'If-None-Match': etag } })).status, 304);
    const attempts = ['/static/../server.js', '/static/..%2fserver.js', '/static/%2e%2e%2fpackage.json', '/static/..%5cserver.js', '/static/.env', '/static/', '/static/server.js',
      '/static/%00.css', '/static//etc/passwd', '/static/app.css/../../server.js', '/..%2f..%2fetc/passwd', '/static/%2e%2e/%2e%2e/etc/passwd', '/static/app.css%00.js', '/static/.', '/static/..'];
    for (const a of attempts) {
      const r = await t.client.get(a);
      assert.ok([404, 400, 303].includes(r.status), `${a} -> ${r.status}`);
      assert.ok(!r.text.includes('createApp') && !r.text.includes('root:'), a);
    }
  } finally { await t.close(); }
});

test('security headers are on every response, HTML is never cached, no inline code', async () => {
  const t = await start();
  try {
    const responses = [await t.client.get('/login'), await t.client.get('/nope'), await t.client.get('/static/app.css'), await t.client.get('/healthz'), await t.client.request('PUT', '/'), await t.client.post('/login', {})];
    await t.client.login(); t.fake.seed.license({ label: 'X' }); t.fake.seed.user({ name: 'Ann' });
    for (const p of ['/', '/licenses', '/licenses/new', '/users?search=an']) responses.push(await t.client.get(p));
    responses.push(await t.client.get('/licenses/' + [...t.fake.state.licenses.keys()][0]));
    for (const r of responses) {
      const csp = r.headers.get('content-security-policy');
      for (const part of CSP_PARTS) assert.ok(csp.includes(part), part);
      assert.equal(r.headers.get('x-content-type-options'), 'nosniff');
      assert.equal(r.headers.get('referrer-policy'), 'no-referrer');
      assert.equal(r.headers.get('x-frame-options'), 'DENY');
      assert.match(r.headers.get('strict-transport-security'), /max-age=\d+/);
      if (/text\/html/.test(r.headers.get('content-type') || '')) assert.equal(r.headers.get('cache-control'), 'no-store');
      if (/text\/html/.test(r.headers.get('content-type') || '')) {
        assert.ok(!/<script(?![^>]*\bsrc=)/i.test(r.text), 'inline script');
        assert.ok(!/<style/i.test(r.text) && !/\sstyle=/i.test(r.text), 'inline style');
        assert.ok(!/\son[a-z]+\s*=/i.test(r.text), 'inline handler');
        assert.ok(!/javascript:/i.test(r.text));
      }
    }
    const plain = await start({ env: { COOKIE_SECURE: '0' } });
    assert.equal((await plain.client.get('/login')).headers.get('strict-transport-security'), null);
    await plain.close();
  } finally { await t.close(); }
});

test('healthz needs no secrets; deep check needs a session and calls the API', async () => {
  const t = await start();
  try {
    const h = await t.client.get('/healthz');
    assert.equal(h.status, 200); assert.deepEqual(JSON.parse(h.text), { ok: true });
    assert.equal(t.fake.requests().length, 0);
    assert.equal((await t.client.get('/healthz?deep=1')).status, 401);
    await t.client.login();
    const d = await t.client.get('/healthz?deep=1');
    assert.equal(d.status, 200); assert.equal(JSON.parse(d.text).upstream, true);
    t.fake.control.force = { op: 'list', code: 'denied', status: 403 };
    const bad = await t.client.get('/healthz?deep=1');
    assert.equal(bad.status, 503); assert.equal(JSON.parse(bad.text).code, 'denied');
    assert.ok(!bad.text.includes(KEY));
  } finally { await t.close(); }
});

test('stay signed in: 30 day cookie, survives a restart, sign-out everywhere still works after a restart', () => {
  const fs = require('node:fs'), os = require('node:os'), path = require('node:path');
  const { Sessions } = require('../src/security');
  const file = path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'la-')), 'state.json');
  let clock = Date.parse('2026-12-20T10:00:00Z');
  const make = () => new Sessions({ secret: Buffer.alloc(32, 7), ttlSeconds: 8 * 3600, bootId: 'p', now: () => clock, stateFile: file });
  const a = make();
  const short = a.create('admin'), long = a.create('admin', 30 * 86400);
  assert.equal(short.maxAge, 8 * 3600);
  assert.equal(long.maxAge, 30 * 86400);
  const b = make();                                   // a restart: new object, same state file
  clock += 10 * 86400000;                                // ten days later
  assert.equal(b.verify(short.token), null, 'the short session has expired');
  assert.ok(b.verify(long.token), 'the 30 day session survived the restart');
  const sid = b.verify(long.token).sid;
  b.revoke(sid, Math.floor(clock / 1000) + 86400);
  assert.equal(make().verify(long.token), null, 'a signed-out session stays signed out after a restart');
  const c = make(), other = c.create('admin', 30 * 86400);
  c.logoutAll();
  assert.equal(make().verify(other.token), null, 'logout everywhere survives a restart');
  clock += 31 * 86400000;
  assert.equal(make().verify(c.create('admin', 30 * 86400).token) !== null, true, 'new sessions after logout everywhere work');
});
