'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { start } = require('./helpers');

const HOSTILE = '<script>alert(1)</script>"\'><img src=x onerror=alert(2)>';
const ARABIC = 'رخصة العميل الأول';
const clean = (text, where) => {
  for (const bad of ['undefined', 'NaN', '[object', 'Invalid Date', 'null<', '>null']) assert.ok(!text.includes(bad), `${where}: ${bad}`);
};

test('every page renders with realistic data in the configured time zone', async () => {
  const t = await start();
  try {
    await t.client.login();
    const lic = t.fake.seed.license({ label: 'Ahmed laptop', devices: [{ id: 'seat1', name: 'Pixel 8', created: 1760000000 }] });
    t.fake.seed.license({ label: 'Pending one' });
    t.fake.seed.license({ label: 'Forever', expires: null });
    const user = t.fake.seed.user();
    const pages = ['/', '/licenses', '/licenses?status=active&mode=device&search=Ahmed', '/licenses/new', `/licenses/new?user=${user.id}`, `/licenses/${lic.id}`, `/licenses/${lic.id}/events`, `/licenses/${lic.id}/revoke`, '/users', '/users?search=user'];
    for (const p of pages) {
      const r = await t.client.get(p);
      assert.equal(r.status, 200, p);
      clean(r.text, p);
      assert.match(r.text, /<html lang="en" dir="ltr">/);
    }
    const detail = await t.client.get(`/licenses/${lic.id}`);
    assert.match(detail.text, /GMT\+2 Khartoum/);
    assert.match(detail.text, /<time datetime="\d{4}-\d\d-\d\dT[\d:.]+Z" title="[^"]*Z · [^"]*"/);
    assert.match(detail.text, /Pixel 8/);
    assert.match(detail.text, /Release device/);
    const home = await t.client.get('/');
    assert.match(home.text, /Expiring in 14 days/);
    assert.match(home.text, /Recent events/);
  } finally { await t.close(); }
});

test('hostile and Arabic data is escaped, direction-aware and clipped', async () => {
  const t = await start();
  try {
    await t.client.login();
    const a = t.fake.seed.license({ label: HOSTILE, features: ['pro'] });
    const b = t.fake.seed.license({ label: ARABIC });
    const c = t.fake.seed.license({ label: 'L'.repeat(5000), features: ['x'.repeat(3000)] });
    t.fake.seed.user({ name: HOSTILE, email: `${ARABIC}@example.org` });
    for (const p of ['/', '/licenses', `/licenses/${a.id}`, `/licenses/${b.id}`, `/licenses/${c.id}`, `/licenses/${a.id}/revoke`, '/users?search=' + encodeURIComponent('رخصة'), '/users?search=sample', `/licenses?search=${encodeURIComponent(HOSTILE)}`]) {
      const r = await t.client.get(p);
      assert.ok(r.status === 200 || r.status === 422, `${p} ${r.status}`);
      assert.ok(!r.text.includes('<script>alert'), p);
      assert.ok(!r.text.includes('<img src=x'), p);
      assert.ok(!/onerror=alert/.test(r.text.replace(/&#39;|&quot;/g, '')) || r.text.includes('&gt;&lt;img'), p);
      assert.ok(r.text.length < 200000, `${p} size ${r.text.length}`);
    }
    const list = await t.client.get('/licenses');
    assert.match(list.text, /&lt;script&gt;alert\(1\)&lt;\/script&gt;/);
    assert.match(list.text, new RegExp(`<bdi dir="auto" class="ut">${ARABIC}</bdi>`));
    assert.ok(!list.text.includes('L'.repeat(400)), 'long labels are clipped');
    const search = await t.client.get('/licenses?search=' + encodeURIComponent(HOSTILE));
    assert.ok(!search.text.includes(HOSTILE));
  } finally { await t.close(); }
});

test('empty lists show an empty state with one action', async () => {
  const t = await start();
  try {
    await t.client.login();
    const home = await t.client.get('/');
    assert.equal(home.status, 200); assert.match(home.text, /Nothing expires/); assert.match(home.text, /No events yet/);
    assert.match((await t.client.get('/licenses')).text, /No licenses yet\. Issue one/);
    assert.match((await t.client.get('/licenses?status=active')).text, /No licenses match these filters/);
    assert.match((await t.client.get('/users')).text, /Find app users/);
    assert.match((await t.client.get('/users?search=zzzz')).text, /No users match/);
  } finally { await t.close(); }
});

test('missing, null and odd fields never break a page', async () => {
  const t = await start();
  try {
    await t.client.login();
    const odd = [{ id: 'x1' }, { id: 'x2', label: null, mode: 'weird', status: 'strange', features: 'nope', devices: null, seats: 'many', expires: 'soon', created: -5 }, { id: 'x3', label: 12345, features: [1, null, {}], expires: 99999999999999999, created: 'now' }, {}];
    const raw = (body) => { t.fake.control.raw = { status: 200, headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) }; };
    raw({ ok: true, licenses: odd, more: true, events: [{}, null, { action: 'zzz', created: 'x' }], users: [{}, { id: 7 }], license: odd[1] });
    for (const p of ['/', '/licenses', '/licenses/x1', '/licenses/x1/events', '/licenses/x1/revoke', '/users?search=ab']) {
      const r = await t.client.get(p);
      assert.ok(r.status < 500, `${p} ${r.status}`);
      clean(r.text, p);
    }
    raw({ ok: true });
    for (const p of ['/', '/licenses', '/users?search=ab', '/licenses/x1']) assert.ok((await t.client.get(p)).status < 500, p);
    raw([1, 2]);
    assert.equal((await t.client.get('/licenses')).status, 502);
  } finally { await t.close(); }
});

test('pagination shows the range and links with offsets; filters reach the API', async () => {
  const t = await start();
  try {
    await t.client.login();
    for (let i = 0; i < 30; i++) t.fake.seed.license({ label: `Item ${i}`, created: 1700000000 + i });
    const one = await t.client.get('/licenses');
    assert.match(one.text, /Showing 1 to 25, more available/);
    assert.match(one.text, /href="\/licenses\?offset=25" rel="next"/);
    assert.ok(!/rel="prev"/.test(one.text));
    const two = await t.client.get('/licenses?offset=25');
    assert.match(two.text, /Showing 26 to 30/);
    assert.match(two.text, /rel="prev"/);
    assert.equal((await t.client.get('/licenses?offset=-4')).status, 200);
    const last = t.fake.requests().at(-1);
    assert.equal(last.body.offset, 0);
    await t.client.get('/licenses?status=pending&mode=combined&search=Item%201&offset=0');
    assert.deepEqual(t.fake.requests().at(-1).body, { status: 'pending', mode: 'combined', search: 'Item 1', limit: 25, offset: 0 });
    await t.client.get('/licenses?status=bogus&mode=bogus');
    assert.deepEqual(t.fake.requests().at(-1).body, { limit: 25, offset: 0 });
  } finally { await t.close(); }
});

test('users lookup returns JSON for the issue form and is escaped by the client script', async () => {
  const t = await start();
  try {
    await t.client.login();
    t.fake.seed.user({ id: 'u1', name: 'Ann', email: 'ann@example.org' });
    const r = await t.client.get('/users.json?search=ann');
    assert.equal(r.status, 200); assert.match(r.headers.get('content-type'), /application\/json/);
    assert.deepEqual(JSON.parse(r.text).users.map((u) => u.id), ['u1']);
    assert.deepEqual(JSON.parse((await t.client.get('/users.json?search=a')).text), { users: [] });
    const js = await t.client.get('/static/app.js');
    assert.ok(!/innerHTML|insertAdjacentHTML|document\.write|eval\(/.test(js.text));
  } finally { await t.close(); }
});

test('filtered CSV requires login, exports all pages and quotes spreadsheet cells', async () => {
  const t = await start();
  try {
    const query = '?search=match&status=pending&mode=device';
    assert.notEqual((await t.client.get('/licenses.csv')).status, 200);
    await t.client.login();
    for (let i = 0; i < 100; i++) t.fake.seed.license({ label: 'match' });
    const last = t.fake.seed.license({ label: '=match,"X"', created: 1, subject: 'private' });
    t.fake.seed.license({ label: 'other' });
    t.fake.seed.license({ label: 'match account', mode: 'account' });
    t.fake.seed.license({ label: 'match revoked', revoked: 1 });
    const list = await t.client.get('/licenses' + query);
    assert.match(list.text, /part of a label/);
    assert.match(list.text, /data-copy-text="match \/ [a-f0-9]+"/);
    assert.ok(list.text.includes('/licenses.csv' + query.replaceAll('&', '&amp;')));
    const csv = await t.client.get('/licenses.csv' + query + '&offset=25');
    assert.match(csv.headers.get('content-type'), /^text\/csv/);
    assert.equal(csv.text.trim().split('\r\n').length, 102);
    assert.ok(csv.text.includes(last.id));
    assert.ok(csv.text.includes(`"'=match,""X"""`));
    assert.doesNotMatch(csv.text, /other|private|account|revoked|lic_|ecs_/);
  } finally { await t.close(); }
});

test('timeline follows Khartoum midnight and only copies valid pinned fingerprints', async () => {
  const t = await start();
  try {
    await t.client.login();
    const fp = 'a'.repeat(64);
    const events = [1, 0, -1].map(delta => ({ action: 'issued', created: Date.parse('2026-01-01T22:00:00Z') / 1000 + delta }));
    for (const [hardware, fingerprint, visible] of [['pinned', fp, true], ['required', fp, false], ['pinned', undefined, false], ['pinned', 'bad', false]]) {
      t.fake.control.raw = { status: 200, headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ ok: true, license: { id: 'x', hardware, fingerprint }, events }) };
      const { text } = await t.client.get('/licenses/x');
      assert.equal(text.includes('Copy fingerprint'), visible);
      assert.equal(text.includes('data-copy-text="' + fp + '"'), visible);
      assert.equal(text.match(/<h3>/g).length, 2);
      assert.match(text, /2 January 2026.*00:00:01.*00:00:00.*1 January 2026.*23:59:59/);
    }
  } finally { await t.close(); }
});

test('overview orders upcoming expiries and newest issues, with no trial UI or endpoints', async () => {
  const t = await start();
  try {
    await t.client.login();
    const now = Math.floor(Date.now() / 1000);
    const seed = (label, age, expires, extra) => t.fake.seed.license({ label, created: now - age, expires, ...extra });
    seed('Permanent', 6, null);
    seed('Later', 3, now + 15 * 86400);
    seed('Ended', 4, now - 1);
    seed('Canceled', 5, now + 3600, { revoked: now });
    seed('Fortnight', 2, now + 14 * 86400);
    seed('Tomorrow', 1, now + 86400, { devices: [{ id: 'abc' }] });
    const home = (await t.client.get('/')).text;
    const soon = home.split('Expiring in 14 days</h2>')[1].split('</section>')[0];
    assert.match(soon, /Tomorrow.*Fortnight/);
    assert.doesNotMatch(soon, /Permanent|Later|Ended|Canceled/);
    const recent = home.split('Recently issued</h2>')[1].split('</section>')[0];
    assert.match(recent, /Tomorrow.*Fortnight.*Later.*Ended.*Canceled/);
    assert.doesNotMatch(recent, /Permanent/);
    t.fake.seed.user({ id: 'ann', name: 'Ann' });
    const users = await t.client.get('/users?search=ann');
    assert.match(users.text, /licenses\/new\?user=ann/);
    assert.doesNotMatch(home + users.text, /trial/i);
    assert.equal((await t.client.get('/trials')).status, 404);
    assert.equal((await t.client.post('/trials/reset', {})).status, 404);
    assert.ok(t.fake.requests().every(r => !r.op.includes('trial')));
  } finally { await t.close(); }
});

test('phone styles stack cells and both themes keep text legible on their surfaces', async () => {
  const t = await start();
  try {
    await t.client.login();
    const l = t.fake.seed.license({ label: 'L'.repeat(80), features: ['x'.repeat(40)] });
    for (const path of ['/licenses', '/licenses/' + l.id]) {
      const page = await t.client.get(path);
      assert.match(page.text, /width=device-width/);
      assert.ok(page.text.includes(l.label));
      assert.match(page.text, /href="\/static\/app.css"/);
    }
    const css = (await t.client.get('/static/app.css')).text;
    const mobile = css.split('@media (max-width: 640px)')[1];
    assert.match(mobile, /\.t td \{ display: block/);
    assert.match(mobile, /\.chip \{ white-space: normal/);
    const themes = css.match(/:root\s*\{[^}]+\}/g);
    assert.equal(themes.length, 2);
    for (const theme of themes) {
      function luminance(token) {
        const hex = theme.split('--' + token + ': #')[1].slice(0, 6);
        const [r, g, b] = hex.match(/../g).map(pair => {
          const c = parseInt(pair, 16) / 255;
          return c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
        });
        return 0.2126 * r + 0.7152 * g + 0.0722 * b;
      }
      for (const text of ['text', 'muted', 'faint', 'accent']) {
        for (const background of ['bg', 'surface', 'surface-2']) {
          const a = luminance(text), b = luminance(background);
          assert.ok((Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05) >= 4.5, text + ' on ' + background);
        }
      }
    }
  } finally { await t.close(); }
});
