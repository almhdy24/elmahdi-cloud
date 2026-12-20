'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { loadConfig, ConfigError } = require('../src/config');
const { parseEnv } = require('../src/env');
const { passwordHash, KEY, SECRET } = require('./helpers');

async function good(extra = {}) {
  return { CLOUD_PROJECT: 'my-project', CLOUD_APP: 'my-app', CLOUD_SERVER_KEY: KEY, ADMIN_PASSWORD_HASH: await passwordHash(), SESSION_SECRET: SECRET, ...extra };
}
const problems = (env) => { try { loadConfig(env); return []; } catch (e) { assert.ok(e instanceof ConfigError); return e.problems; } };

test('a complete environment loads with safe defaults', async () => {
  const c = loadConfig(await good());
  assert.equal(c.apiBase, 'https://api.almhdy24.com');
  assert.equal(c.env, 'prod');
  assert.equal(c.adminUser, 'admin');
  assert.equal(c.sessionSeconds, 8 * 3600);
  assert.equal(c.trustProxy, false);
  assert.equal(c.cookieSecure, false);
  assert.equal(c.tzName, 'Africa/Khartoum');
  assert.equal(loadConfig(await good({ NODE_ENV: 'production' })).cookieSecure, true);
  assert.equal(loadConfig(await good({ NODE_ENV: 'production', COOKIE_SECURE: '0' })).cookieSecure, false);
});

test('missing settings are all reported at once', () => {
  const p = problems({});
  for (const name of ['CLOUD_PROJECT', 'CLOUD_APP', 'CLOUD_SERVER_KEY', 'ADMIN_PASSWORD_HASH', 'SESSION_SECRET']) assert.ok(p.some((x) => x.startsWith(name)), name);
});

test('a public key is refused with an explanation and the value is never echoed', async () => {
  const pub = 'ecp_' + 'b2'.repeat(32);
  const p = problems(await good({ CLOUD_SERVER_KEY: pub }));
  assert.equal(p.length, 1);
  assert.match(p[0], /public key \(ecp_\)/);
  assert.match(p[0], /Server \(secret\)/);
  assert.ok(!p.join('\n').includes(pub));
});

test('malformed keys, hashes and secrets are refused', async () => {
  const junk = 'ecs_SECRETSHOULDNOTECHO';
  let p = problems(await good({ CLOUD_SERVER_KEY: junk }));
  assert.match(p[0], /not a valid server key/); assert.ok(!p.join('').includes('SHOULDNOTECHO'));
  assert.ok(problems(await good({ ADMIN_PASSWORD_HASH: 'plaintext' }))[0].startsWith('ADMIN_PASSWORD_HASH is malformed'));
  assert.ok(problems(await good({ ADMIN_PASSWORD_HASH: 'scrypt$1000$8$1$AAAAAAAAAAAA$AAAAAAAAAAAAAAAAAAAAAA==' }))[0].startsWith('ADMIN_PASSWORD_HASH is malformed'));
  assert.ok(problems(await good({ SESSION_SECRET: 'abcd' }))[0].startsWith('SESSION_SECRET must be'));
  assert.ok(problems(await good({ SESSION_SECRET: 'zz'.repeat(40) }))[0].startsWith('SESSION_SECRET must be'));
  assert.ok(problems(await good({ CLOUD_PROJECT: 'Bad Project' }))[0].startsWith('CLOUD_PROJECT'));
  assert.ok(problems(await good({ TZ_NAME: 'Nowhere/City' }))[0].startsWith('TZ_NAME'));
  assert.ok(problems(await good({ SESSION_HOURS: '0' }))[0].startsWith('SESSION_HOURS'));
});

test('the API base must be https except for localhost', async () => {
  assert.match(problems(await good({ CLOUD_API_BASE: 'http://api.example.org' }))[0], /https/);
  assert.match(problems(await good({ CLOUD_API_BASE: 'ftp://x' }))[0], /https/);
  assert.match(problems(await good({ CLOUD_API_BASE: 'https://user:pw@api.example.org' }))[0], /credentials/);
  assert.match(problems(await good({ CLOUD_API_BASE: 'not a url' }))[0], /valid URL/);
  assert.equal(loadConfig(await good({ CLOUD_API_BASE: 'http://127.0.0.1:8789/' })).apiBase, 'http://127.0.0.1:8789');
  assert.equal(loadConfig(await good({ CLOUD_API_BASE: 'http://localhost:1' })).apiBase, 'http://localhost:1');
});

test('.env parser handles quotes, comments and values containing $ and =', () => {
  const e = parseEnv('# c\nA=1\nB="two words"\nC=\'x\'\nexport D=scrypt$1$2$a+b/c==$d # trailing\n\nbad line\nE=');
  assert.deepEqual(e, { A: '1', B: 'two words', C: 'x', D: 'scrypt$1$2$a+b/c==$d', E: '' });
});

test('server.js exits with a clear message and never prints the key', () => {
  const secretValue = 'ecp_' + 'c3'.repeat(32);
  const r = spawnSync(process.execPath, [path.join(__dirname, '..', 'server.js')], {
    env: { PATH: process.env.PATH, ENV_FILE: '/nonexistent/.env', CLOUD_SERVER_KEY: secretValue, CLOUD_PROJECT: 'my-project', CLOUD_APP: 'my-app' }, encoding: 'utf8', timeout: 10000,
  });
  assert.equal(r.status, 1);
  assert.match(r.stderr, /cannot start/);
  assert.match(r.stderr, /public key \(ecp_\)/);
  assert.match(r.stderr, /ADMIN_PASSWORD_HASH is required/);
  assert.ok(!r.stderr.includes(secretValue) && !r.stdout.includes(secretValue));
});
