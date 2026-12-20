'use strict';
const crypto = require('node:crypto');
const { createFake } = require('./fake-upstream');
const { loadConfig } = require('../src/config');
const { createUpstream } = require('../src/upstream');
const { createApp } = require('../src/app');
const { hashPassword } = require('../src/password');

const KEY = 'ecs_' + 'a1'.repeat(32);
const PASSWORD = 'correct horse battery staple';
const SECRET = crypto.randomBytes(32).toString('hex');
let hashed;
async function passwordHash() { return (hashed ??= await hashPassword(PASSWORD, { N: 1024, r: 8, p: 1 })); }

/** Starts the fake API and the panel on random local ports. */
async function start({ env = {}, clock } = {}) {
  const fake = createFake({ key: KEY });
  const apiPort = await fake.listen();
  const config = loadConfig({
    CLOUD_API_BASE: `http://127.0.0.1:${apiPort}`, CLOUD_PROJECT: 'my-project', CLOUD_ENV: 'prod', CLOUD_APP: 'my-app', CLOUD_SERVER_KEY: KEY,
    ADMIN_USER: 'admin', ADMIN_PASSWORD_HASH: await passwordHash(), SESSION_SECRET: SECRET, COOKIE_SECURE: '1', PORT: '0', ...env,
  });
  const logs = [];
  const upstream = createUpstream({ base: config.apiBase, project: config.project, env: config.env, app: config.app, key: config.serverKey, timeoutMs: env.__timeout || 15000 });
  const app = createApp({ config, upstream, log: (l) => logs.push(l), now: clock || (() => Date.now()) });
  await new Promise((r) => app.server.listen(0, '127.0.0.1', r));
  const base = `http://127.0.0.1:${app.server.address().port}`;
  const seen = [];
  const client = makeClient(base, seen);
  return {
    base, client, fake, logs, app, config, seen,
    newClient: () => makeClient(base, seen),
    async close() { app.server.closeAllConnections(); await new Promise((r) => app.server.close(r)); await fake.close(); },
  };
}

function makeClient(base, seen = []) {
  const jar = new Map();
  const store = (res) => {
    for (const line of res.headers.getSetCookie()) {
      const [pair, ...attrs] = line.split(';');
      const i = pair.indexOf('='); const name = pair.slice(0, i).trim(), value = pair.slice(i + 1).trim();
      const maxAge = attrs.map((a) => /max-age=(\d+)/i.exec(a)).find(Boolean);
      if (value === '' || (maxAge && Number(maxAge[1]) === 0)) jar.delete(name); else jar.set(name, value);
    }
  };
  const cookieHeader = () => [...jar].map(([k, v]) => `${k}=${v}`).join('; ');
  async function request(method, path, { form, headers = {}, body, type } = {}) {
    const h = { ...headers };
    if (jar.size) h.Cookie = cookieHeader();
    let payload = body;
    if (form) { payload = new URLSearchParams(form).toString(); h['Content-Type'] = type || 'application/x-www-form-urlencoded'; }
    const res = await fetch(base + path, { method, headers: h, body: payload, redirect: 'manual' });
    store(res);
    const text = await res.text();
    seen.push({ method, path, status: res.status, headers: JSON.stringify([...res.headers]), text });
    return { status: res.status, headers: res.headers, text, location: res.headers.get('location') };
  }
  const c = {
    jar, request,
    get: (p, o) => request('GET', p, o),
    post: (p, form, o) => request('POST', p, { form, ...o }),
    token: (html, i = 0) => [...html.matchAll(/name="_csrf" value="([a-f0-9]{64})"/g)][i]?.[1],
    idem: (html, i = 0) => [...html.matchAll(/name="idem" value="([a-f0-9]{32})"/g)][i]?.[1],
    async login(user = 'admin', pass = PASSWORD) {
      const page = await c.get('/login');
      return c.post('/login', { _csrf: c.token(page.text), username: user, password: pass });
    },
    /** GET a page, take its csrf and idem values, POST to the given path with extra fields. */
    async submit(pagePath, action, fields = {}, { form = 0 } = {}) {
      const page = await c.get(pagePath);
      return c.post(action, { _csrf: c.token(page.text), idem: c.idem(page.text, form), ...fields });
    },
  };
  return c;
}

module.exports = { start, KEY, PASSWORD, SECRET, passwordHash };
