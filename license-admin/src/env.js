'use strict';
const fs = require('node:fs');

/** Tiny .env parser: KEY=VALUE, optional quotes, # comments. No expansion. */
function parseEnv(text) {
  const out = {};
  for (const raw of String(text).split(/\r?\n/)) {
    const line = raw.trim();
    if (!line || line.startsWith('#')) continue;
    const m = /^(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/.exec(line);
    if (!m) continue;
    let v = m[2].trim();
    const q = v[0];
    if (v.length >= 2 && (q === '"' || q === "'") && v.endsWith(q)) v = v.slice(1, -1);
    else v = v.replace(/\s+#.*$/, '');
    out[m[1]] = v;
  }
  return out;
}

/** Loads a file into target without overriding variables that are already set. */
function loadEnvFile(file, target = process.env) {
  let text;
  try { text = fs.readFileSync(file, 'utf8'); } catch (e) { if (e.code === 'ENOENT') return false; throw e; }
  for (const [k, v] of Object.entries(parseEnv(text))) if (target[k] === undefined) target[k] = v;
  return true;
}

module.exports = { parseEnv, loadEnvFile };
