'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { start, KEY } = require('./helpers');
const { MESSAGES } = require('../src/errors');
const { esc } = require('../src/html');

const ISSUE = { label: 'Ahmed laptop', mode: 'device', seats: '2', hardware: 'off', fingerprint: '', subject: '', features: 'pro, export', duration: 'days', days: '90' };
const idemHeader = (r) => r.headers['idempotency-key'];
const writes = (t) => t.fake.requests().filter((r) => ['issue', 'invite', 'extend', 'revoke', 'release', 'cancel', 'trial-reset'].includes(r.op));

async function issue(t, over = {}) {
  return t.client.submit('/licenses/new', '/licenses/new', { ...ISSUE, ...over });
}
const codeOf = (html) => /<code id="code"[^>]*>(lic_[a-f0-9]{48})<\/code>/.exec(html)?.[1];

test('issue: one request, one fresh Idempotency-Key, the exact body, code shown once', async () => {
  const t = await start();
  try {
    await t.client.login();
    const r = await issue(t);
    assert.equal(r.status, 200);
    const w = writes(t);
    assert.equal(w.length, 1);
    assert.equal(w[0].url, '/api/v1/projects/my-project/envs/prod/apps/my-app/licenses/admin/issue');
    assert.equal(w[0].headers['x-project-key'], KEY);
    assert.match(idemHeader(w[0]), /^[a-f0-9]{32}$/);
    assert.deepEqual(w[0].body, { label: 'Ahmed laptop', mode: 'device', features: ['pro', 'export'], seats: 2, days: 90, hardware: 'off' });
    const code = codeOf(r.text);
    assert.ok(code, 'the code is on the result page');
    assert.match(r.text, /data-copy="#code"/); assert.match(r.text, /Valid until/); assert.match(r.text, /24 hours/);
    // never again: not on the detail page, list, overview or events
    const id = [...t.fake.state.licenses.keys()][0];
    for (const p of ['/', '/licenses', `/licenses/${id}`, `/licenses/${id}/events`, '/trials']) assert.ok(!(await t.client.get(p)).text.includes(code), p);
    // not in the audit log, nor any other log line
    assert.ok(t.logs.length >= 2);
    for (const line of t.logs) assert.ok(!line.includes(code) && !line.includes('lic_'), line);
    const audit = t.logs.map((l) => JSON.parse(l)).find((l) => l.action === 'license.issue');
    assert.equal(audit.ok, true); assert.equal(audit.license, id); assert.equal(audit.user, 'admin');
  } finally { await t.close(); }
});

test('issue: permanent, account-bound, pinned and combined variants send the right bodies', async () => {
  const t = await start();
  try {
    await t.client.login();
    const user = t.fake.seed.user({ id: 'user1' });
    await issue(t, { duration: 'permanent', days: '' });
    assert.equal(writes(t).at(-1).body.days, 0);
    const bound = await issue(t, { mode: 'account', seats: '0', subject: user.id, label: 'For Ann' });
    assert.deepEqual(writes(t).at(-1).body, { label: 'For Ann', mode: 'account', features: ['pro', 'export'], seats: 0, days: 90, hardware: 'off', subject: 'user1' });
    assert.ok(!codeOf(bound.text)); assert.match(bound.text, /needs no code/);
    await issue(t, { mode: 'combined', hardware: 'pinned', seats: '1', fingerprint: 'AB'.repeat(32) });
    assert.deepEqual(writes(t).at(-1).body.fingerprint, 'ab'.repeat(32));
    assert.equal(writes(t).at(-1).body.hardware, 'pinned');
    await issue(t, { mode: 'device', subject: 'user1' });
    assert.ok(!('subject' in writes(t).at(-1).body), 'device licenses never carry a user');
  } finally { await t.close(); }
});

test('issue: invalid input is rejected before any API call and keeps the values', async () => {
  const t = await start();
  try {
    await t.client.login();
    const cases = [{ label: '' }, { label: 'x'.repeat(81) }, { mode: 'nope' }, { seats: '0' }, { seats: '26' }, { seats: 'abc' }, { hardware: 'pinned', seats: '2', fingerprint: 'a'.repeat(64) },
      { hardware: 'pinned', seats: '1', fingerprint: 'xyz' }, { features: '' }, { features: 'Pro Bad!' }, { features: Array.from({ length: 17 }, (_, i) => 'f' + i).join(',') }, { days: '0' }, { days: '3651' }, { days: '-1' }, { subject: 'bad id!', mode: 'account', seats: '0' }];
    for (const c of cases) {
      const r = await issue(t, c);
      assert.equal(r.status, 422, JSON.stringify(c));
      assert.match(r.text, /class="err"/);
    }
    assert.equal(t.fake.requests().length, 0);
    const keep = await issue(t, { label: 'Keep <me>', seats: '99' });
    assert.match(keep.text, /value="Keep &lt;me&gt;"/);
  } finally { await t.close(); }
});

test('issue: a double submit with the same form is replayed, not duplicated', async () => {
  const t = await start();
  try {
    await t.client.login();
    const page = await t.client.get('/licenses/new');
    const form = { ...ISSUE, _csrf: t.client.token(page.text), idem: t.client.idem(page.text) };
    const a = await t.client.post('/licenses/new', form);
    const b = await t.client.post('/licenses/new', form);
    assert.equal(t.fake.state.licenses.size, 1);
    assert.equal(codeOf(a.text), codeOf(b.text));
    assert.match(b.text, /repeat of an earlier one/);
    assert.equal(writes(t).length, 2);
    assert.equal(idemHeader(writes(t)[0]), idemHeader(writes(t)[1]));
    // a freshly rendered form carries a new key
    const again = await t.client.get('/licenses/new');
    assert.notEqual(t.client.idem(again.text), form.idem);
    // missing or malformed key: no call at all
    const before = t.fake.requests().length;
    assert.equal((await t.client.post('/licenses/new', { ...form, idem: '' })).status, 400);
    assert.equal((await t.client.post('/licenses/new', { ...form, idem: 'short' })).status, 400);
    assert.equal(t.fake.requests().length, before);
  } finally { await t.close(); }
});

test('invite, extend, release, cancel: each sends one change with its own key', async () => {
  const t = await start();
  try {
    await t.client.login();
    const lic = t.fake.seed.license({ label: 'Main', seats: 2, devices: [{ id: 'seatAAA', name: 'Phone', created: 1760000000 }], code_until: Math.floor(Date.now() / 1000) + 3600 });
    const path = `/licenses/${lic.id}`;
    const page = await t.client.get(path);
    const keys = [...page.text.matchAll(/name="idem" value="([a-f0-9]{32})"/g)].map((m) => m[1]);
    assert.equal(new Set(keys).size, keys.length, 'every form on the page has its own key');

    const inv = await t.client.submit(path, `${path}/invite`, {}, { form: 0 });
    assert.equal(inv.status, 200); assert.ok(codeOf(inv.text)); assert.match(inv.text, /previous code stopped working/);
    assert.deepEqual(writes(t).at(-1).body, { id: lic.id });

    const ext = await t.client.submit(path, `${path}/extend`, { days: '30' }, { form: 2 });
    assert.equal(ext.status, 303); assert.equal(ext.location, `${path}?ok=extended`);
    assert.deepEqual(writes(t).at(-1).body, { id: lic.id, days: 30 });
    assert.match((await t.client.get(ext.location)).text, /License extended/);

    const rel = await t.client.submit(path, `${path}/release`, { seat: 'seatAAA' }, { form: 1 });
    assert.equal(rel.location, `${path}?ok=released`);
    assert.deepEqual(writes(t).at(-1).body, { id: lic.id, seat: 'seatAAA' });

    const inv2 = await t.client.submit(path, `${path}/invite`, {});
    const cancelPage = await t.client.get(path);
    assert.match(cancelPage.text, /Cancel pending code/);
    const can = await t.client.submit(path, `${path}/cancel`, {}, { form: 1 });
    assert.equal(can.location, `${path}?ok=canceled`);
    assert.deepEqual(writes(t).at(-1).body, { id: lic.id });
    void inv2;

    const all = writes(t);
    assert.deepEqual(all.map((r) => r.op), ['invite', 'extend', 'release', 'invite', 'cancel']);
    assert.equal(new Set(all.map(idemHeader)).size, all.length);
    for (const r of all) assert.match(idemHeader(r), /^[a-f0-9]{32}$/);
    assert.equal((await t.client.submit(path, `${path}/extend`, { days: '0' }, { form: 0 })).status, 422);
    assert.equal((await t.client.submit(path, `${path}/extend`, { days: 'x' }, { form: 0 })).status, 422);
    assert.equal(writes(t).length, 5);
  } finally { await t.close(); }
});

test('revoke needs the label or the ID typed exactly', async () => {
  const t = await start();
  try {
    await t.client.login();
    const lic = t.fake.seed.license({ label: 'Danger ' + 'رخصة' });
    const path = `/licenses/${lic.id}`;
    const page = await t.client.get(`${path}/revoke`);
    assert.match(page.text, /cannot be undone/);
    for (const wrong of ['', 'danger', lic.id.slice(0, 8), ' ']) {
      const r = await t.client.post(`${path}/revoke`, { _csrf: t.client.token(page.text), idem: t.client.idem(page.text), confirm: wrong });
      assert.equal(r.status, 422); assert.match(r.text, /confirmation text did not match/);
    }
    assert.equal(writes(t).length, 0);
    const ok = await t.client.post(`${path}/revoke`, { _csrf: t.client.token(page.text), idem: t.client.idem(page.text), confirm: lic.label });
    assert.equal(ok.location, `${path}?ok=revoked`);
    assert.equal(t.fake.state.licenses.get(lic.id).revoked > 0, true);
    const w = writes(t); assert.equal(w.length, 1); assert.equal(w[0].op, 'revoke'); assert.deepEqual(w[0].body, { id: lic.id });
    const second = t.fake.seed.license({ label: 'Other' });
    const p2 = await t.client.get(`/licenses/${second.id}/revoke`);
    const byId = await t.client.post(`/licenses/${second.id}/revoke`, { _csrf: t.client.token(p2.text), idem: t.client.idem(p2.text), confirm: second.id });
    assert.equal(byId.status, 303);
    assert.match((await t.client.get(path)).text, /Revoked/);
    assert.ok(!/Revoke<\/a>/.test((await t.client.get(path)).text));
  } finally { await t.close(); }
});

test('trials: reset by trial and by account; users page offers both actions', async () => {
  const t = await start();
  try {
    await t.client.login();
    const tr = t.fake.seed.trial(); const u = t.fake.seed.user({ id: 'acct1' }); t.fake.seed.trial({ subject: 'acct1' });
    const r1 = await t.client.submit('/trials', '/trials/reset', { trial: tr.id }, { form: 0 });
    assert.equal(r1.location, '/trials?ok=trial_reset&n=1');
    assert.deepEqual(writes(t).at(-1).body, { trial: tr.id });
    assert.match((await t.client.get(r1.location)).text, /Trial reset\. \(1\)|Trial reset\./);
    const page = await t.client.get('/trials');
    const lastForm = [...page.text.matchAll(/name="idem" value="([a-f0-9]{32})"/g)].length - 1;
    const r2 = await t.client.submit('/trials', '/trials/reset', { subject: 'acct1' }, { form: lastForm });
    assert.equal(r2.status, 303); assert.deepEqual(writes(t).at(-1).body, { subject: 'acct1' });
    const users = await t.client.get('/users?search=user');
    assert.match(users.text, /Reset trial/); assert.match(users.text, new RegExp(`/licenses/new\\?user=${u.id}`));
    const bad = await t.client.post('/trials/reset', { _csrf: t.client.token(page.text), idem: t.client.idem(page.text), trial: 'a', subject: 'b' });
    assert.equal(bad.status, 400);
    const none = await t.client.submit('/trials', '/trials/reset', { trial: 'nosuchtrial' }, { form: 0 });
    assert.equal(none.status, 404); assert.match(none.text, /Trial not found/);
  } finally { await t.close(); }
});

const CODES = [['unknown_license', 404], ['unknown_trial', 404], ['trial_disabled', 403], ['invalid_trial', 422], ['idempotency_required', 400], ['idempotency_mismatch', 409], ['invalid_limit', 422], ['invalid_input', 422],
  ['inactive_license', 409], ['permanent', 409], ['seat_limit', 409], ['stale', 409], ['claimed', 409], ['invalid_invite', 403], ['hardware_mismatch', 403], ['denied', 403], ['disabled', 403], ['unknown_app', 404],
  ['invalid_user', 422], ['invalid_duration', 422], ['invalid_seats', 422], ['pin_single_device', 422], ['fingerprint_required', 422], ['invalid_features', 422], ['auth_required', 403], ['unknown_action', 404],
  ['too_many', 429], ['daily_limit', 429], ['project_trashed', 410], ['unavailable', 503], ['schema_outdated', 409], ['server_only', 403], ['too_large', 413], ['json_required', 415], ['invalid_json', 400], ['in_progress', 409], ['busy', 503], ['not_found', 404]];

test('every documented API error maps to a plain English message with the code and status', async () => {
  const t = await start();
  try {
    await t.client.login();
    for (const [code, status] of CODES) {
      assert.ok(Object.hasOwn(MESSAGES, code), `no message for ${code}`);
      t.fake.control.force = { op: 'list', code, status };
      const r = await t.client.get('/licenses');
      assert.ok(r.status >= 400, code);
      assert.ok(r.text.includes(esc(MESSAGES[code])), `${code}: message`);
      assert.ok(r.text.includes(`<code class="chip mono code">${code}</code>`), `${code}: chip`);
      assert.ok(r.text.includes(`HTTP ${status}`), `${code}: status`);
      assert.ok(!r.text.includes(KEY));
    }
    t.fake.control.force = { op: 'list', code: 'brand_new_code', status: 409 };
    const odd = await t.client.get('/licenses');
    assert.match(odd.text, /does not know/); assert.match(odd.text, /brand_new_code/);
    t.fake.control.force = { op: 'list', code: 'too_many', status: 429 };
    const slow = await t.client.get('/licenses');
    assert.equal(slow.status, 429); assert.equal(slow.headers.get('retry-after'), '7'); assert.match(slow.text, /Retry in 7 s/);
    t.fake.control.force = { op: 'get', code: 'unknown_license', status: 404 };
    assert.equal((await t.client.get('/licenses/abc')).status, 404);
  } finally { await t.close(); }
});

test('mutation errors re-render the page with the error and keep the form key', async () => {
  const t = await start();
  try {
    await t.client.login();
    const lic = t.fake.seed.license({ expires: null });
    const path = `/licenses/${lic.id}`;
    const page = await t.client.get(path);
    assert.ok(!/name="days"/.test(page.text), 'permanent licenses cannot be extended');
    const r = await t.client.post(`${path}/extend`, { _csrf: t.client.token(page.text), idem: 'a'.repeat(32), days: '5' });
    assert.equal(r.status, 409); assert.match(r.text, /cannot be extended/); assert.match(r.text, /<code class="chip mono code">permanent<\/code>/);
    const issueFail = t.fake.control.force = { op: 'issue', code: 'invalid_user', status: 422 };
    void issueFail;
    const f = await issue(t, { mode: 'account', seats: '0', subject: 'ghost' });
    assert.equal(f.status, 422); assert.match(f.text, /does not exist or is suspended/); assert.match(f.text, /value="Ahmed laptop"/);
    const audit = t.logs.map((l) => JSON.parse(l)).filter((l) => l.ok === false);
    assert.ok(audit.some((a) => a.action === 'license.issue' && a.code === 'invalid_user'));
  } finally { await t.close(); }
});

test('upstream trouble: timeout, 5xx, garbage, redirects and a wrong key', async () => {
  const t = await start({ env: { __timeout: 300 } });
  try {
    await t.client.login();
    t.fake.control.delayMs = 1200;
    const slow = await t.client.get('/licenses');
    assert.equal(slow.status, 504); assert.match(slow.text, /did not answer within 15 seconds/); assert.match(slow.text, /upstream_timeout/);
    t.fake.control.delayMs = 0;
    t.fake.control.raw = { status: 500, body: '<html>SQLSTATE secret trace /home/x/app.php</html>' };
    const five = await t.client.get('/licenses');
    assert.equal(five.status, 502); assert.match(five.text, /invalid_response/); assert.ok(!five.text.includes('SQLSTATE') && !five.text.includes('/home/x'));
    t.fake.control.raw = { status: 200, body: 'not json' };
    assert.equal((await t.client.get('/licenses')).status, 502);
    t.fake.control.raw = { status: 302, headers: { Location: 'https://evil.example/steal' }, body: '' };
    const before = t.fake.control.requests.length;
    const red = await t.client.get('/licenses');
    assert.equal(red.status, 502); assert.match(red.text, /upstream_redirect/);
    assert.equal(t.fake.control.requests.length, before + 1, 'redirect not followed');
    t.fake.control.raw = { status: 200, body: JSON.stringify({ ok: true, pad: 'x'.repeat(3 * 1024 * 1024) }) };
    assert.match((await t.client.get('/licenses')).text, /upstream_too_large/);
    t.fake.control.raw = null;
    t.fake.control.force = { op: '*', code: 'unavailable', status: 503 };
    assert.equal((await t.client.get('/')).status, 502);
    // a mutation that times out says the outcome is unknown
    t.fake.control.force = null; t.fake.control.delayMs = 1200;
    const lic = t.fake.seed.license();
    const r = await t.client.post(`/licenses/${lic.id}/extend`, { _csrf: t.client.token((await t.client.get('/licenses/new')).text), idem: 'b'.repeat(32), days: '1' });
    assert.equal(r.status, 504);
    // wrong key and wrong app, mapped
    t.fake.control.delayMs = 0;
    const bad = await start({ env: { CLOUD_SERVER_KEY: 'ecs_' + '9'.repeat(64) } });
    bad.fake.control.requests.length = 0;
    await bad.client.login();
    const denied = await bad.client.get('/licenses');
    assert.equal(denied.status, 502); assert.match(denied.text, /licenses\.manage/);
    assert.ok(!denied.text.includes('9'.repeat(64)));
    await bad.close();
  } finally { await t.close(); }
});

test('the server key never appears in any response, header or log line', async () => {
  const t = await start();
  try {
    await t.client.login();
    const lic = t.fake.seed.license({ label: 'Key test' }); t.fake.seed.user(); t.fake.seed.trial();
    for (const p of ['/', '/licenses', '/licenses/new', `/licenses/${lic.id}`, `/licenses/${lic.id}/revoke`, '/trials', '/users?search=sample', '/static/app.js', '/static/app.css', '/healthz', '/login', '/nope']) await t.client.get(p);
    await issue(t);
    for (const code of ['denied', 'unavailable', 'invalid_input']) { t.fake.control.force = { op: 'list', code, status: 500 }; await t.client.get('/licenses'); }
    await t.client.login('admin', 'bad bad bad bad');
    assert.ok(t.seen.length > 15);
    for (const r of t.seen) { assert.ok(!r.text.includes(KEY) && !r.headers.includes(KEY), r.path); assert.ok(!/ecs_[a-f0-9]{8}/.test(r.text + r.headers), r.path); }
    for (const line of t.logs) assert.ok(!line.includes(KEY) && !/ecs_[a-f0-9]{8}/.test(line));
    assert.ok(t.app.scrub(`oops ${KEY} oops`).includes('[redacted]'));
  } finally { await t.close(); }
});

test('Issue another carries only validated defaults and previews the next license', async () => {
  const t = await start();
  try {
    await t.client.login();
    const result = await issue(t, { mode: 'combined' });
    const link = /href="([^"]+)">Issue another/.exec(result.text)[1].replaceAll('&amp;', '&');
    assert.equal(link, '/licenses/new?mode=combined&seats=2&days=90');
    const form = await t.client.get(link);
    assert.match(form.text, /combined license, 2 seats, 90 days/);
    assert.doesNotMatch(form.text, /Ahmed laptop|lic_/);
    for (const [query, preview] of [
      ['mode=bad&seats=26&days=3651', 'device license, 1 seat, 30 days'],
      ['days=365', 'device license, 1 seat, 365 days'],
      ['mode=device&user=abc&days=0', 'account license, permanent'],
    ]) assert.ok((await t.client.get('/licenses/new?' + query)).text.includes(preview));
  } finally { await t.close(); }
});
