'use strict';
const crypto = require('node:crypto');
const { parseHash } = require('./password');

class ConfigError extends Error {
  constructor(problems) {
    super('Invalid configuration:\n - ' + problems.join('\n - '));
    this.name = 'ConfigError';
    this.problems = problems;
  }
}

const SLUG = /^[a-z][a-z0-9-]{1,39}$/;
const LOCAL_HOSTS = new Set(['localhost', '127.0.0.1', '[::1]']);

function flag(value, fallback) {
  if (value === undefined || value === '') return fallback;
  const v = String(value).trim().toLowerCase();
  if (['1', 'true', 'yes', 'on'].includes(v)) return true;
  if (['0', 'false', 'no', 'off'].includes(v)) return false;
  return fallback;
}

function validZone(name) {
  try { new Intl.DateTimeFormat('en-GB', { timeZone: name }); return true; } catch { return false; }
}

/** Reads and validates the environment. Never echoes secret values in messages. */
function loadConfig(env = process.env) {
  const problems = [];
  const get = (k, d = '') => (env[k] === undefined || env[k] === '' ? d : String(env[k]).trim());

  let apiBase = get('CLOUD_API_BASE', 'https://api.almhdy24.com');
  try {
    const u = new URL(apiBase);
    if (u.username || u.password) problems.push('CLOUD_API_BASE must not contain credentials.');
    else if (u.protocol === 'https:') apiBase = u.origin + u.pathname.replace(/\/+$/, '');
    else if (u.protocol === 'http:' && LOCAL_HOSTS.has(u.hostname)) apiBase = u.origin + u.pathname.replace(/\/+$/, '');
    else problems.push('CLOUD_API_BASE must use https (http is only allowed for localhost and 127.0.0.1).');
  } catch { problems.push('CLOUD_API_BASE is not a valid URL.'); }

  const project = get('CLOUD_PROJECT');
  const cloudEnv = get('CLOUD_ENV', 'prod');
  const app = get('CLOUD_APP');
  if (!SLUG.test(project)) problems.push('CLOUD_PROJECT is required: the project ID (lowercase letters, digits, hyphens, 2 to 40 characters).');
  if (!SLUG.test(cloudEnv)) problems.push('CLOUD_ENV must be an environment ID such as prod.');
  if (!SLUG.test(app)) problems.push('CLOUD_APP is required: the App ID that owns the server key.');

  const key = get('CLOUD_SERVER_KEY');
  if (!key) problems.push('CLOUD_SERVER_KEY is required: a Server (secret) key with the licenses.manage scope.');
  else if (key.startsWith('ecp_')) problems.push('CLOUD_SERVER_KEY is a public key (ecp_). A public key cannot call the license admin API and must never be used here. In the console open API keys, choose Create key, type Server (secret), and use the ecs_ key.');
  else if (!/^ecs_[a-f0-9]{64}$/.test(key)) problems.push('CLOUD_SERVER_KEY is not a valid server key (expected ecs_ followed by 64 lowercase hex characters).');

  const adminUser = get('ADMIN_USER', 'admin');
  if (adminUser.length > 64) problems.push('ADMIN_USER is too long (64 characters at most).');
  const hashText = get('ADMIN_PASSWORD_HASH');
  const passwordHash = parseHash(hashText);
  if (!hashText) problems.push('ADMIN_PASSWORD_HASH is required. Make one with: node scripts/hash-password.js');
  else if (!passwordHash) problems.push('ADMIN_PASSWORD_HASH is malformed (expected scrypt$N$r$p$saltBase64$hashBase64). Make one with: node scripts/hash-password.js');

  const secret = get('SESSION_SECRET');
  if (!secret) problems.push('SESSION_SECRET is required. Make one with: node scripts/gen-secret.js');
  else if (!/^[a-fA-F0-9]{64,}$/.test(secret) || secret.length % 2) problems.push('SESSION_SECRET must be at least 32 random bytes as hex (64 hex characters). Make one with: node scripts/gen-secret.js');

  const hours = Number(get('SESSION_HOURS', '8'));
  if (!Number.isFinite(hours) || hours <= 0 || hours > 168) problems.push('SESSION_HOURS must be a number between 0 and 168.');

  const rememberDays = Number(get('REMEMBER_DAYS', '30'));
  if (!Number.isFinite(rememberDays) || rememberDays < 1 || rememberDays > 90) problems.push('REMEMBER_DAYS must be a number between 1 and 90.');

  const port = Number(get('PORT', '3000'));
  if (!Number.isInteger(port) || port < 0 || port > 65535) problems.push('PORT must be a number between 0 and 65535.');

  const tzName = get('TZ_NAME', 'Africa/Khartoum');
  if (!validZone(tzName)) problems.push('TZ_NAME is not a valid IANA time zone.');

  if (problems.length) throw new ConfigError(problems);

  const production = get('NODE_ENV') === 'production';
  return {
    apiBase, project, env: cloudEnv, app, serverKey: key,
    adminUser, passwordHash,
    sessionSecret: Buffer.from(secret, 'hex'),
    cookieSecure: flag(env.COOKIE_SECURE, production),
    sessionSeconds: Math.round(hours * 3600),
    rememberDays, rememberSeconds: Math.round(rememberDays * 86400),
    // Sessions survive a restart when this file is set (default). Set STATE_FILE= (empty) to end every session on restart.
    stateFile: env.STATE_FILE === undefined ? require('node:path').join(__dirname, '..', '.state.json') : env.STATE_FILE,
    host: get('HOST', '127.0.0.1'), port,
    trustProxy: flag(env.TRUST_PROXY, false),
    tzName, tzLabel: get('TZ_LABEL', 'GMT+2 Khartoum').slice(0, 40),
    bodyLimit: 16 * 1024,
    upstreamTimeoutMs: 15000,
    // With a state file the id is fixed, so a restart keeps sessions; without one every start gets a new id and ends them.
    bootId: env.STATE_FILE === '' ? crypto.randomBytes(6).toString('hex') : 'p',
  };
}

module.exports = { loadConfig, ConfigError, SLUG };
