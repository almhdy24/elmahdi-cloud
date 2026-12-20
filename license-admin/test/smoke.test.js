'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { start } = require('./helpers');

test('login, overview and licenses list render', async () => {
  const t = await start();
  try {
    t.fake.seed.license({ label: 'First' });
    const r = await t.client.login();
    assert.equal(r.status, 303, r.text);
    const home = await t.client.get('/');
    assert.equal(home.status, 200, home.text.slice(0, 500));
    const list = await t.client.get('/licenses');
    assert.equal(list.status, 200);
    assert.match(list.text, /First/);
  } finally { await t.close(); }
});
