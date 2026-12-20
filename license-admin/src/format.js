'use strict';
const { h, raw } = require('./html');

const num = (v) => (typeof v === 'number' && Number.isFinite(v) ? v : null);
const int = (v, d = 0) => (Number.isInteger(v) ? v : d);
const str = (v) => (typeof v === 'string' ? v : typeof v === 'number' ? String(v) : '');
const arr = (v) => (Array.isArray(v) ? v : []);
const obj = (v) => (v && typeof v === 'object' && !Array.isArray(v) ? v : {});

function relative(diffSeconds) {
  const abs = Math.abs(diffSeconds);
  const units = [[31536000, 'year'], [2592000, 'month'], [86400, 'day'], [3600, 'hour'], [60, 'min']];
  if (abs < 45) return diffSeconds >= 0 ? 'in a moment' : 'just now';
  for (const [size, name] of units) {
    if (abs >= size) {
      const n = Math.floor(abs / size);
      const label = name === 'min' ? 'min' : n === 1 ? name : name + 's';
      return diffSeconds >= 0 ? `in ${n} ${label}` : `${n} ${label} ago`;
    }
  }
  return 'now';
}

function makeFormatter(cfg) {
  let fmt;
  try {
    fmt = new Intl.DateTimeFormat('en-GB', { timeZone: cfg.tzName, day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', hour12: false });
  } catch { fmt = new Intl.DateTimeFormat('en-GB', { timeZone: 'UTC', day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', hour12: false }); }
  /** seconds since epoch -> <time> with local time, zone label, relative text and ISO in the title. */
  return function time(sec, nowMs = Date.now(), { withRelative = true } = {}) {
    const n = num(sec);
    if (n === null || n <= 0) return raw('<span class="faint">—</span>');
    const d = new Date(n * 1000);
    if (Number.isNaN(d.getTime())) return raw('<span class="faint">—</span>');
    const iso = d.toISOString();
    const rel = relative(n - Math.floor(nowMs / 1000));
    return h`<time datetime="${iso}" title="${iso} · ${rel}">${fmt.format(d).replace(',', '')} <span class="tz">${cfg.tzLabel}</span>${withRelative ? h` <span class="rel">${rel}</span>` : ''}</time>`;
  };
}

module.exports = { num, int, str, arr, obj, relative, makeFormatter };
