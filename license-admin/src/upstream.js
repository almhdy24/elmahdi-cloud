'use strict';
const { AppError } = require('./errors');

const MAX_RESPONSE = 2 * 1024 * 1024;

/** Client for POST {base}/api/v1/projects/{p}/envs/{e}/apps/{a}/licenses/admin/{op}. The key never leaves this module. */
function createUpstream({ base, project, env, app, key, timeoutMs = 15000, fetchImpl = globalThis.fetch }) {
  const url = (op) => `${base}/api/v1/projects/${project}/envs/${env}/apps/${app}/licenses/admin/${op}`;

  async function call(op, body = {}, { idem } = {}) {
    const headers = { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Project-Key': key };
    if (idem) headers['Idempotency-Key'] = idem;
    let res, text;
    try {
      res = await fetchImpl(url(op), { method: 'POST', redirect: 'manual', signal: AbortSignal.timeout(timeoutMs), headers, body: JSON.stringify(body) });
      if (res.type === 'opaqueredirect' || (res.status >= 300 && res.status < 400)) {
        try { await res.body?.cancel(); } catch { /* ignore */ }
        throw new AppError('upstream_redirect', { status: res.status, http: 502 });
      }
      text = await readCapped(res);
    } catch (e) {
      if (e instanceof AppError) throw e;
      const timeout = e && (e.name === 'TimeoutError' || e.name === 'AbortError');
      throw new AppError(timeout ? 'upstream_timeout' : 'upstream_unreachable', { http: timeout ? 504 : 502 });
    }
    let data;
    try { data = JSON.parse(text); } catch { data = null; }
    const retryAfter = Number.parseInt(res.headers.get('retry-after') || '', 10) || 0;
    if (!data || typeof data !== 'object' || Array.isArray(data)) throw new AppError('invalid_response', { status: res.status, http: 502 });
    if (!res.ok || data.ok !== true) {
      throw new AppError(typeof data.code === 'string' && data.code ? data.code : 'invalid_response', { status: res.status, retryAfter });
    }
    return { data, status: res.status, replay: res.headers.get('idempotent-replay') === 'true' };
  }

  return { call };
}

async function readCapped(res) {
  if (!res.body) return '';
  const chunks = [];
  let size = 0;
  for await (const chunk of res.body) {
    size += chunk.length;
    if (size > MAX_RESPONSE) { throw new AppError('upstream_too_large', { status: res.status, http: 502 }); }
    chunks.push(chunk);
  }
  return Buffer.concat(chunks).toString('utf8');
}

module.exports = { createUpstream };
