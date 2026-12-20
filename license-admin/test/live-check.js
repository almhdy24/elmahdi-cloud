#!/usr/bin/env node
'use strict';
// NOT part of `node --test`. Exercises the real license admin API with the key from the environment.
//   CLOUD_API_BASE=... CLOUD_PROJECT=... CLOUD_ENV=... CLOUD_APP=... CLOUD_SERVER_KEY=ecs_... node test/live-check.js
// Read-only by default. Add LIVE_WRITE=1 to also issue one throwaway license ("live-check"), extend, cancel and revoke it.
// Never prints the key or any code. Use a test environment, not production data you care about.
// `node --test` also picks this file up: do nothing there.
if (process.env.NODE_TEST_CONTEXT) process.exit(0);
const path = require('node:path');
const crypto = require('node:crypto');
const { loadEnvFile } = require('../src/env');
loadEnvFile(process.env.ENV_FILE || path.join(__dirname, '..', '.env'));
const { createUpstream } = require('../src/upstream');
const { describe } = require('../src/errors');

const need = ['CLOUD_PROJECT', 'CLOUD_APP', 'CLOUD_SERVER_KEY'].filter((k) => !process.env[k]);
if (need.length) { console.error('Missing: ' + need.join(', ')); process.exit(2); }
if (!/^ecs_[a-f0-9]{64}$/.test(process.env.CLOUD_SERVER_KEY)) { console.error('CLOUD_SERVER_KEY must be a server key (ecs_ + 64 hex).'); process.exit(2); }

const api = createUpstream({ base: (process.env.CLOUD_API_BASE || 'https://api.almhdy24.com').replace(/\/+$/, ''), project: process.env.CLOUD_PROJECT, env: process.env.CLOUD_ENV || 'prod', app: process.env.CLOUD_APP, key: process.env.CLOUD_SERVER_KEY });
const idem = () => crypto.randomBytes(16).toString('hex');
let failed = 0;
async function step(name, fn) {
  try { const note = await fn(); console.log('ok   ' + name + (note ? '  ' + note : '')); }
  catch (e) { failed++; const d = describe(e); console.log(`FAIL ${name}  ${d.code} (HTTP ${d.status || '-'})  ${d.message || e.message}`); }
}
const must = (c, m) => { if (!c) throw new Error(m); };

(async () => {
  let first;
  await step('list', async () => { const r = (await api.call('list', { limit: 5 })).data; must(Array.isArray(r.licenses), 'licenses[]'); first = r.licenses[0]; return `${r.licenses.length} shown, more=${r.more}`; });
  await step('list filter status=active', async () => { const r = (await api.call('list', { status: 'active', limit: 1 })).data; must(Array.isArray(r.licenses), 'licenses[]'); });
  if (first) await step('get', async () => { const r = (await api.call('get', { id: first.id })).data; must(r.license && Array.isArray(r.events), 'license+events'); });
  if (first) await step('events', async () => { const r = (await api.call('events', { id: first.id, limit: 5 })).data; must(Array.isArray(r.events), 'events[]'); });
  await step('trials', async () => { const r = (await api.call('trials', { limit: 5 })).data; must(Array.isArray(r.trials), 'trials[]'); return `${r.trials.length} shown`; });
  await step('users-search (needs Authentication on)', async () => { const r = (await api.call('users-search', { search: 'ab', limit: 3 })).data; must(Array.isArray(r.users), 'users[]'); });
  await step('change without Idempotency-Key is refused', async () => {
    try { await api.call('cancel', { id: 'x' }); } catch (e) { must(e.code === 'idempotency_required', 'expected idempotency_required, got ' + e.code); return; }
    throw new Error('expected a refusal');
  });
  if (process.env.LIVE_WRITE === '1') {
    let id;
    const key = idem();
    await step('issue (throwaway)', async () => {
      const body = { label: 'live-check', mode: 'device', features: ['pro'], seats: 1, days: 1, hardware: 'off' };
      const r = await api.call('issue', body, { idem: key }); id = r.data.license.id; must(/^lic_[a-f0-9]{48}$/.test(r.data.code), 'one-time code'); return 'code received (not shown)';
    });
    await step('issue replay returns the same license', async () => {
      const r = await api.call('issue', { label: 'live-check', mode: 'device', features: ['pro'], seats: 1, days: 1, hardware: 'off' }, { idem: key });
      must(r.replay && r.data.license.id === id, 'replay');
    });
    if (id) {
      await step('extend', async () => { await api.call('extend', { id, days: 1 }, { idem: idem() }); });
      await step('cancel', async () => { await api.call('cancel', { id }, { idem: idem() }); });
      await step('revoke', async () => { const r = await api.call('revoke', { id }, { idem: idem() }); must(r.data.license.status === 'revoked', 'status revoked'); });
    }
  }
  console.log(failed ? `${failed} check(s) failed` : 'all checks passed');
  process.exit(failed ? 1 : 0);
})();
