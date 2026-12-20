'use strict';

/** Marker for already-safe HTML. Everything else interpolated through h`` is escaped. */
class Raw { constructor(s) { this.s = s; } toString() { return this.s; } }
const raw = (s) => new Raw(String(s));
const ESC = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;', '`': '&#96;' };
const esc = (v) => String(v ?? '').replace(/[&<>"'`]/g, (c) => ESC[c]);

function part(v) {
  if (v instanceof Raw) return v.s;
  if (Array.isArray(v)) return v.map(part).join('');
  if (v === null || v === undefined || v === false || v === true) return '';
  return esc(v);
}

/** Tagged template: escapes every interpolation unless it is Raw or an array of Raw. Always quote attributes. */
function h(strings, ...values) {
  let out = strings[0];
  for (let i = 0; i < values.length; i++) out += part(values[i]) + strings[i + 1];
  return new Raw(out);
}

const clip = (v, n = 200) => {
  const s = typeof v === 'string' ? v : v === null || v === undefined ? '' : String(v);
  return s.length > n ? s.slice(0, n) + '…' : s;
};

/** User-controlled text (labels, names, emails, ids): clipped and direction-aware. */
const ut = (v, n = 200) => h`<bdi dir="auto" class="ut">${clip(v, n)}</bdi>`;

module.exports = { Raw, raw, esc, h, clip, ut };
