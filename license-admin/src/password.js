'use strict';
const crypto = require('node:crypto');

const DEFAULTS = { N: 32768, r: 8, p: 1 };
const KEYLEN = 32;

function scrypt(password, salt, N, r, p, keylen) {
  return new Promise((resolve, reject) => {
    crypto.scrypt(password.normalize('NFKC'), salt, keylen, { N, r, p, maxmem: 256 * N * r + 4 * 1024 * 1024 },
      (err, key) => (err ? reject(err) : resolve(key)));
  });
}

/** Parses scrypt$N$r$p$saltB64$hashB64. Returns null when malformed or outside sane bounds. */
function parseHash(text) {
  const parts = String(text || '').split('$');
  if (parts.length !== 6 || parts[0] !== 'scrypt') return null;
  const [N, r, p] = parts.slice(1, 4).map((x) => (/^\d{1,8}$/.test(x) ? Number(x) : NaN));
  if (!Number.isInteger(N) || N < 1024 || N > 1 << 17 || (N & (N - 1)) !== 0) return null;
  if (!Number.isInteger(r) || r < 1 || r > 16 || !Number.isInteger(p) || p < 1 || p > 4) return null;
  if (!/^[A-Za-z0-9+/]+={0,2}$/.test(parts[4]) || !/^[A-Za-z0-9+/]+={0,2}$/.test(parts[5])) return null;
  const salt = Buffer.from(parts[4], 'base64');
  const hash = Buffer.from(parts[5], 'base64');
  if (salt.length < 8 || hash.length < 16 || hash.length > 128) return null;
  return { N, r, p, salt, hash };
}

async function hashPassword(password, params = DEFAULTS) {
  const salt = crypto.randomBytes(16);
  const key = await scrypt(password, salt, params.N, params.r, params.p, KEYLEN);
  return ['scrypt', params.N, params.r, params.p, salt.toString('base64'), key.toString('base64')].join('$');
}

async function verifyPassword(password, parsed) {
  const key = await scrypt(String(password), parsed.salt, parsed.N, parsed.r, parsed.p, parsed.hash.length);
  return crypto.timingSafeEqual(key, parsed.hash);
}

module.exports = { DEFAULTS, parseHash, hashPassword, verifyPassword };
