'use strict';
const { h, raw, ut, clip } = require('./html');
const { int, str, arr, obj, makeFormatter } = require('./format');
const { describe, AppError } = require('./errors');
const norm = (e) => (e instanceof AppError ? describe(e) : e);

const STATUS = {
  active: ['ok', 'Active'], pending: ['warn', 'Pending'], expired: ['neutral', 'Expired'],
  revoked: ['danger', 'Revoked'], reset: ['neutral', 'Reset'],
};
const MODES = { device: 'Device', account: 'Account', combined: 'Device and account' };
const HARDWARE = { off: 'Off', required: 'Required', pinned: 'Pinned' };
const EVENTS = { issued: 'Issued', invited: 'Code issued', redeemed: 'Redeemed', extend: 'Extended', revoke: 'Revoked', release: 'Device released', cancel: 'Code canceled' };
const FLASH = {
  invited: 'New code issued.', extended: 'License extended.', released: 'Device released.', canceled: 'Pending code canceled.',
  revoked: 'License revoked.', trial_reset: 'Trial reset.', signed_out: 'Signed out.',
};
const NAV = [['/', 'Overview', 'home'], ['/licenses', 'Licenses', 'licenses'], ['/trials', 'Trials', 'trials'], ['/users', 'Users', 'users']];

const own = (map, key) => (typeof key === 'string' && Object.hasOwn(map, key) ? map[key] : null);

function qs(params) {
  const u = new URLSearchParams();
  for (const [k, v] of Object.entries(params)) if (v !== undefined && v !== null && v !== '') u.set(k, String(v));
  const s = u.toString();
  return s ? '?' + s : '';
}

function makeViews(cfg) {
  const time = makeFormatter(cfg);

  const statusChip = (status) => {
    const found = own(STATUS, status);
    return found ? h`<span class="chip ${found[0]}"><i class="dot" aria-hidden="true"></i>${found[1]}</span>` : h`<span class="chip neutral"><i class="dot" aria-hidden="true"></i>${clip(str(status) || 'Unknown', 24)}</span>`;
  };
  const mono = (v, n = 64) => h`<code class="mono">${clip(v, n)}</code>`;
  const copyId = (id) => h`<span class="idcopy">${mono(id, 40)}<button type="button" class="mini" data-copy-text="${clip(id, 64)}" aria-label="Copy ID">Copy</button></span>`;
  const features = (list) => {
    const l = arr(list).filter((x) => typeof x === 'string').slice(0, 16);
    return l.length ? h`<span class="chips">${l.map((f) => h`<span class="chip tag">${clip(f, 40)}</span>`)}</span>` : raw('<span class="faint">None</span>');
  };

  const errorBanner = (e) => {
    if (!e) return '';
    const d = norm(e);
    return h`<div class="banner danger" role="alert"><p>${d.message}</p><p class="meta"><code class="chip mono code">${d.code}</code>${d.status ? h` <span class="chip mono code">HTTP ${d.status}</span>` : ''}${d.retryAfter ? h` <span>Retry in ${d.retryAfter} s.</span>` : ''}</p></div>`;
  };
  const flashBanner = (key, n) => {
    const text = own(FLASH, key);
    if (!text) return '';
    return h`<div class="banner ok" role="status"><p>${text}${key === 'trial_reset' && /^\d{1,3}$/.test(n || '') ? ` (${n})` : ''}</p></div>`;
  };

  function layout({ title, active = '', session = null, content, flash = '' }) {
    return h`<!doctype html>
<html lang="en" dir="ltr"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="color-scheme" content="light dark"><meta name="robots" content="noindex, nofollow">
<title>${title} · License admin</title>
<link rel="icon" href="/static/icon.svg" type="image/svg+xml">
<link rel="stylesheet" href="/static/app.css">
<script src="/static/app.js" defer></script>
</head><body>
<a class="skip" href="#main">Skip to content</a>
<header class="bar"><div class="bar-in">
<a class="brand" href="/"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path d="M12 2 4 5v6c0 5 3.4 9.7 8 11 4.6-1.3 8-6 8-11V5l-8-3Zm-1 14-3.5-3.5 1.4-1.4L11 13.2l4.1-4.1 1.4 1.4L11 16Z" fill="currentColor"/></svg><span>License admin</span></a>
${session ? h`<nav class="nav" aria-label="Main">${NAV.map(([href, name, key]) => h`<a href="${href}"${key === active ? raw(' aria-current="page"') : ''}>${name}</a>`)}</nav>
<div class="who"><span class="chip env" title="Project and environment"><bdi dir="ltr">${cfg.project}/${cfg.env}</bdi></span>
<form method="post" action="/logout"><input type="hidden" name="_csrf" value="${session.csrf}"><button class="quiet" type="submit">Sign out</button></form></div>` : ''}
</div></header>
<main id="main" class="page">${flash}${content}</main>
<footer class="foot"><span>App <bdi dir="ltr" class="mono">${cfg.app}</bdi> · times in ${cfg.tzLabel}</span>
${session ? h`<form method="post" action="/logout-all" data-confirm="Sign out of every browser? Everyone must sign in again."><input type="hidden" name="_csrf" value="${session.csrf}"><button class="linkish" type="submit">Sign out everywhere</button></form>` : ''}</footer>
</body></html>`;
  }

  const page = (ctx, opts) => layout({ ...opts, session: ctx.session });
  const head = (title, sub, actions = '') => h`<div class="head"><div><h1>${title}</h1>${sub ? h`<p class="sub">${sub}</p>` : ''}</div>${actions ? h`<div class="actions">${actions}</div>` : ''}</div>`;
  const hidden = (ctx, idem) => h`<input type="hidden" name="_csrf" value="${ctx.session.csrf}">${idem ? h`<input type="hidden" name="idem" value="${idem}">` : ''}`;

  function pager(base, params, offset, limit, count, more) {
    if (!count && !offset) return '';
    const prev = offset > 0 ? base + qs({ ...params, offset: Math.max(0, offset - limit) || '' }) : '';
    const next = more ? base + qs({ ...params, offset: offset + limit }) : '';
    return h`<nav class="pager" aria-label="Pages"><span>${count ? `Showing ${offset + 1} to ${offset + count}${more ? ', more available' : ''}` : 'No more results'}</span>
<span class="pager-links">${prev ? h`<a class="btn" href="${prev}" rel="prev">Previous</a>` : raw('<span class="btn off" aria-disabled="true">Previous</span>')}${next ? h`<a class="btn" href="${next}" rel="next">Next</a>` : raw('<span class="btn off" aria-disabled="true">Next</span>')}</span></nav>`;
  }

  // ---- pages -------------------------------------------------------------------------------------------------------

  function login({ token, error, notice }) {
    return layout({ title: 'Sign in', content: h`<section class="card narrow"><h1>Sign in</h1><p class="sub">Administration of licenses for <bdi dir="ltr" class="mono">${cfg.project}/${cfg.env}</bdi>.</p>
${notice ? h`<div class="banner ok" role="status"><p>${notice}</p></div>` : ''}${error ? h`<div class="banner danger" role="alert"><p>${error.message}</p>${error.code ? h`<p class="meta"><code class="chip mono code">${error.code}</code></p>` : ''}</div>` : ''}
<form method="post" action="/login" class="stack" autocomplete="off"><input type="hidden" name="_csrf" value="${token}">
<label>Username<input name="username" required maxlength="64" autocomplete="username" autocapitalize="none" spellcheck="false" autofocus></label>
<label>Password<input name="password" type="password" required maxlength="256" autocomplete="current-password"></label>
<label class="check"><input type="checkbox" name="remember" value="1" checked>Stay signed in for ${cfg.rememberDays} days on this device</label>
<button class="btn primary" type="submit">Sign in</button></form></section>` });
  }

  function dashboard(ctx, { licenses, more, trials, events, flash }) {
    const now = ctx.now;
    const rows = arr(licenses).map(obj);
    const count = (s) => rows.filter((r) => r.status === s).length;
    const plus = more ? '+' : '';
    const soon = rows.filter((r) => (r.status === 'active' || r.status === 'pending') && Number.isInteger(r.expires) && r.expires > now / 1000 && r.expires <= now / 1000 + 14 * 86400)
      .sort((a, b) => a.expires - b.expires);
    const tile = (label, n, status, href) => h`<a class="tile" href="${href}"><span class="n">${n}${plus}</span><span class="l">${status ? statusChip(status) : label}</span></a>`;
    return page(ctx, { title: 'Overview', active: 'home', flash: flashBanner(flash), content: h`${head('Overview', more ? 'Counts cover the newest 100 licenses.' : 'Licenses and trials of this app.', h`<a class="btn primary" href="/licenses/new">Issue license</a>`)}
<section class="tiles" aria-label="Licenses by status">${tile('', count('active'), 'active', '/licenses?status=active')}${tile('', count('pending'), 'pending', '/licenses?status=pending')}${tile('', count('expired'), 'expired', '/licenses?status=expired')}${tile('', count('revoked'), 'revoked', '/licenses?status=revoked')}
<a class="tile" href="/trials?status=active"><span class="n">${trials.n}${trials.more ? '+' : ''}</span><span class="l">Active trials</span></a></section>
<section class="card"><h2>Expiring in 14 days</h2>${soon.length ? h`<ul class="plain">${soon.map((r) => h`<li><a href="/licenses/${encodeURIComponent(str(r.id))}">${ut(r.label, 80)}</a> <span class="faint">${time(r.expires, now)}</span></li>`)}</ul>` : raw('<p class="faint">Nothing expires in the next 14 days.</p>')}</section>
<section class="card"><h2>Recent events</h2>${events.length ? h`<ul class="plain">${events.map((e) => h`<li><span>${own(EVENTS, e.action) || clip(str(e.action), 30)}</span> <a href="/licenses/${encodeURIComponent(str(e.license))}">${ut(e.label, 60)}</a> <span class="faint">${time(e.created, now)}</span></li>`)}</ul>` : raw('<p class="faint">No events yet.</p>')}</section>` });
  }

  function licenseTable(ctx, rows) {
    const now = ctx.now;
    return h`<div class="tablewrap"><table class="t"><thead><tr><th>Label</th><th>Status</th><th>Mode</th><th>Seats</th><th>Expires</th><th>Created</th></tr></thead><tbody>
${rows.map((r) => { const id = str(r.id); const devices = arr(r.devices).length; const seats = int(r.seats);
      return h`<tr><td data-label="Label"><a href="/licenses/${encodeURIComponent(id)}">${ut(r.label, 80) }</a><br><span class="faint mono small">${clip(id, 32)}</span>
<button type="button" class="mini" data-copy-text="${clip(r.label, 80)} / ${clip(id, 32)}">Copy label / ID</button></td>
<td data-label="Status">${statusChip(r.status)}</td><td data-label="Mode">${own(MODES, r.mode) || clip(str(r.mode), 20) || '—'}</td>
<td data-label="Seats">${r.mode === 'account' ? raw('<span class="faint">—</span>') : `${devices} of ${seats}`}</td>
<td data-label="Expires">${r.expires === null || r.expires === undefined ? 'Permanent' : time(r.expires, now)}</td><td data-label="Created">${time(r.created, now, { withRelative: false })}</td></tr>`; })}</tbody></table></div>`;
  }

  function licenses(ctx, { rows, filters, offset, limit, more, flash }) {
    const f = filters;
    const opt = (map, cur) => Object.entries(map).map(([k, v]) => h`<option value="${k}"${k === cur ? raw(' selected') : ''}>${Array.isArray(v) ? v[1] : v}</option>`);
    return page(ctx, { title: 'Licenses', active: 'licenses', flash: flashBanner(flash), content: h`${head('Licenses', 'Search by part of a label or an exact license ID or user ID.', h`<a class="btn" href="/licenses.csv${qs(f)}">Export CSV</a><a class="btn primary" href="/licenses/new">Issue license</a>`)}
<form class="filters" method="get" action="/licenses" role="search"><label class="grow">Search<input name="search" value="${f.search}" maxlength="80" placeholder="Label, license ID or user ID" dir="auto"></label>
<label>Status<select name="status"><option value="">Any</option>${opt(STATUS, f.status)}</select></label>
<label>Mode<select name="mode"><option value="">Any</option>${opt(MODES, f.mode)}</select></label>
<button class="btn" type="submit">Apply</button>${f.search || f.status || f.mode ? h`<a class="btn quiet" href="/licenses">Clear</a>` : ''}</form>
${rows.length ? licenseTable(ctx, rows) : h`<div class="empty"><p>${f.search || f.status || f.mode ? 'No licenses match these filters.' : 'No licenses yet. Issue one to get a one-time code for a user.'}</p><a class="btn primary" href="/licenses/new">Issue license</a></div>`}
${pager('/licenses', { search: f.search, status: f.status, mode: f.mode }, offset, limit, rows.length, more)}` });
  }

  const eventDay = new Intl.DateTimeFormat('en-GB', { timeZone: cfg.tzName, dateStyle: 'long' });
  const eventClock = new Intl.DateTimeFormat('en-GB', { timeZone: cfg.tzName, timeStyle: 'medium' });

  function timeline(events) {
    const list = arr(events).map(obj);
    if (!list.length) return raw('<p class="faint">No events.</p>');
    const days = new Map();
    for (const e of list) {
      const date = new Date(int(e.created) * 1000);
      const valid = date.getTime() > 0;
      const day = valid ? eventDay.format(date) : 'Unknown date';
      if (!days.has(day)) days.set(day, []);
      const clock = valid ? h`<time datetime="${date.toISOString()}">${eventClock.format(date)}</time>` : '';
      days.get(day).push(h`<li>${clock}<span class="what">${own(EVENTS, e.action) || clip(str(e.action), 30)}</span>${e.seat ? h` <span class="faint">device <code class="mono">${clip(str(e.seat), 8)}</code></span>` : ''}</li>`);
    }
    return h`${Array.from(days, ([day, entries]) => h`<h3>${day}</h3><ol class="timeline">${entries}</ol>`)}`;
  }

  function licenseDetail(ctx, { license, events, moreEvents, idem, error, flash }) {
    const l = obj(license), id = str(l.id), now = ctx.now / 1000;
    const status = str(l.status), dead = status === 'revoked' || status === 'expired';
    const devices = arr(l.devices).map(obj);
    const eid = encodeURIComponent(id);
    const act = (op, extra, label, cls = '', confirm = '') => h`<form method="post" action="/licenses/${eid}/${op}" class="inline"${confirm ? h` data-confirm="${confirm}"` : ''}>${hidden(ctx, idem(op))}${extra}<button class="btn ${cls}" type="submit">${label}</button></form>`;
    const pendingCode = Number.isInteger(l.code_until) && l.code_until > now;
    return page(ctx, { title: str(l.label) || 'License', active: 'licenses', flash: flashBanner(flash) , content: h`${errorBanner(error)}
<p class="crumb"><a href="/licenses">Licenses</a></p>
${head(h`${ut(l.label, 120)} ${statusChip(status)}`, '', status === 'revoked' ? '' : h`<a class="btn danger-o" href="/licenses/${eid}/revoke">Revoke</a>`)}
<section class="card"><dl class="kv">
<dt>License ID</dt><dd>${copyId(id)}</dd>
<dt>Mode</dt><dd>${own(MODES, l.mode) || clip(str(l.mode), 20) || '—'}</dd>
${l.mode !== 'account' ? h`<dt>Hardware</dt><dd>${own(HARDWARE, l.hardware) || clip(str(l.hardware), 20) || '—'}</dd><dt>Seats</dt><dd>${devices.length} of ${int(l.seats)} in use</dd>` : ''}
${l.hardware === 'pinned' && typeof l.fingerprint === 'string' && /^[a-f0-9]{64}$/.test(l.fingerprint)
  ? h`<dt>Fingerprint</dt><dd>${mono(l.fingerprint)} <button type="button" class="mini" data-copy-text="${l.fingerprint}">Copy fingerprint</button></dd>` : ''}
<dt>Features</dt><dd>${features(l.features)}</dd>
${l.subject ? h`<dt>User</dt><dd><a href="/users${qs({ search: str(l.subject) })}" class="mono">${clip(str(l.subject), 40)}</a></dd>` : ''}
<dt>Created</dt><dd>${time(l.created, ctx.now)}</dd>
<dt>Expires</dt><dd>${l.expires === null || l.expires === undefined ? 'Permanent' : time(l.expires, ctx.now)}</dd>
${l.revoked ? h`<dt>Revoked</dt><dd>${time(l.revoked, ctx.now)}</dd>` : ''}
<dt>Pending code</dt><dd>${pendingCode ? h`Valid until ${time(l.code_until, ctx.now)}` : raw('<span class="faint">None</span>')}</dd></dl></section>
${l.mode !== 'account' ? h`<section class="card"><h2>Devices</h2>${devices.length ? h`<div class="tablewrap"><table class="t"><thead><tr><th>Device</th><th>Seat</th><th>Redeemed</th><th></th></tr></thead><tbody>${devices.map((d) => h`<tr><td data-label="Device">${ut(d.name, 60)}</td><td data-label="Seat"><code class="mono">${clip(str(d.id), 12)}</code></td><td data-label="Redeemed">${time(d.created, ctx.now)}</td>
<td data-label="">${status === 'revoked' ? '' : h`<form method="post" action="/licenses/${eid}/release" class="inline" data-confirm="Release this device? It loses the license until it redeems a new code.">${hidden(ctx, idem('release-' + str(d.id)))}<input type="hidden" name="seat" value="${clip(str(d.id), 32)}"><button class="btn" type="submit">Release device</button></form>`}</td></tr>`)}</tbody></table></div>` : raw('<p class="faint">No device has redeemed this license yet.</p>')}</section>` : ''}
${status === 'revoked' ? '' : h`<section class="card"><h2>Actions</h2><div class="actionrow">
${dead || (l.mode === 'account' && l.subject) ? '' : act('invite', '', 'Issue replacement code', '', 'Issue a new code? The current code stops working.')}
${pendingCode ? act('cancel', '', 'Cancel pending code', '', 'Cancel the pending code? It stops working.') : ''}</div>
${l.expires === null || l.expires === undefined ? '' : h`<form method="post" action="/licenses/${eid}/extend" class="stack extend">${hidden(ctx, idem('extend'))}<label>Extend by (days)<input name="days" type="number" inputmode="numeric" min="1" max="3650" value="30" required></label>
<div class="shortcuts" aria-label="Shortcuts">${[30, 90, 365].map((n) => h`<button type="button" class="btn small" data-fill="${n}" data-target="days">${n} days</button>`)}</div>
<button class="btn primary" type="submit">Extend</button><p class="hint">An expired license restarts from now.</p></form>`}</section>`}
<section class="card"><h2>Events</h2>${timeline(events)}${moreEvents ? h`<p><a href="/licenses/${eid}/events${qs({ before: moreEvents })}">Older events</a></p>` : ''}</section>` });
  }

  function eventsPage(ctx, { license, events, next, before }) {
    const l = obj(license), eid = encodeURIComponent(str(l.id));
    return page(ctx, { title: 'Events', active: 'licenses', content: h`<p class="crumb"><a href="/licenses">Licenses</a> / <a href="/licenses/${eid}">${ut(l.label, 60)}</a></p>${head('Events', 'Newest first.')}
<section class="card">${timeline(events)}</section>
<p class="pager-links">${before ? h`<a class="btn" href="/licenses/${eid}/events">Newest</a>` : ''}${next ? h`<a class="btn" href="/licenses/${eid}/events${qs({ before: next })}">Older</a>` : ''}</p>` });
  }

  function issueForm(ctx, { v, errors = {}, error, idem }) {
    const mode = own(MODES, v.mode) ? v.mode : 'device';
    const seats = mode === 'account' ? '' : `, ${v.seats} seat${v.seats === '1' ? '' : 's'}`;
    const duration = v.duration === 'permanent' ? 'permanent' : `${v.days} day${v.days === '1' ? '' : 's'}`;
    const radio = (name, value, label, cur, hint) => h`<label class="radio"><input type="radio" name="${name}" value="${value}"${value === cur ? raw(' checked') : ''}><span>${label}${hint ? h`<small>${hint}</small>` : ''}</span></label>`;
    const err = (k) => (errors[k] ? h`<small class="err" role="alert">${errors[k]}</small>` : '');
    return page(ctx, { title: 'Issue license', active: 'licenses', content: h`<p class="crumb"><a href="/licenses">Licenses</a></p>${head('Issue license', 'You get a one-time code to give to the user. It is shown once and valid for 24 hours.')}${errorBanner(error)}
<form method="post" action="/licenses/new" class="card stack" data-issue>${hidden(ctx, idem)}
<label>Label<input name="label" value="${v.label}" required maxlength="80" dir="auto" autocomplete="off" placeholder="Who or what this is for">${err('label')}</label>
<fieldset><legend>Mode</legend><div class="radios">${radio('mode', 'device', 'Device', mode, 'Bound to up to 25 devices.')}${radio('mode', 'account', 'Account', mode, 'Bound to one user. No device seats.')}${radio('mode', 'combined', 'Device and account', mode, 'Both: a user on a device.')}</div>${err('mode')}</fieldset>
<div data-when-device><label>Seats<input name="seats" type="number" inputmode="numeric" min="1" max="25" value="${v.seats}" required>${err('seats')}</label>
<label>Hardware check<select name="hardware"><option value="off"${v.hardware === 'off' ? raw(' selected') : ''}>Off</option><option value="required"${v.hardware === 'required' ? raw(' selected') : ''}>Required: the app must send a fingerprint</option><option value="pinned"${v.hardware === 'pinned' ? raw(' selected') : ''}>Pinned: only one specific device</option></select>${err('hardware')}</label>
<label data-when-pinned>Hardware fingerprint<input name="fingerprint" value="${v.fingerprint}" maxlength="64" pattern="[a-f0-9]{64}" class="mono" dir="ltr" autocomplete="off" spellcheck="false" placeholder="64 lowercase hex characters"><small data-fp-hint>64 lowercase hex characters (0-9, a-f).</small>${err('fingerprint')}</label></div>
<label data-when-account>User ID <span class="faint">(optional)</span><input name="subject" value="${v.subject}" maxlength="32" class="mono" dir="ltr" autocomplete="off" spellcheck="false" placeholder="Leave empty to bind when the user redeems the code">${err('subject')}
<small>An account license bound to a user needs no code.</small></label>
<div data-when-account class="userpick"><label>Find a user<input type="search" data-user-search minlength="2" maxlength="80" placeholder="Email or name (2+ characters)" autocomplete="off" dir="auto"></label><ul class="plain results" data-user-results aria-live="polite"></ul></div>
<label>Features<input name="features" value="${v.features}" required dir="ltr" autocomplete="off" spellcheck="false" data-features placeholder="pro, export">${err('features')}<small>Lowercase names of 1 to 40 characters, separated by commas. 1 to 16 names.</small><span class="chips" data-chips aria-live="polite"></span></label>
<fieldset><legend>Duration</legend><div class="radios">${radio('duration', 'days', 'Limited', v.duration, 'Ends after the days below.')}${radio('duration', 'permanent', 'Permanent', v.duration, 'Never expires.')}</div>
<div data-when-days><label>Days<input name="days" type="number" inputmode="numeric" min="1" max="3650" value="${v.days}">${err('days')}</label>
<div class="shortcuts">${[30, 90, 365].map((n) => h`<button type="button" class="btn small" data-fill="${n}" data-target="days">${n} days</button>`)}</div></div></fieldset>
<output data-preview aria-live="polite">${mode} license${seats}, ${duration}</output>
<div class="actions"><button class="btn primary" type="submit">Issue license</button><a class="btn quiet" href="/licenses">Cancel</a></div></form>` });
  }

  function issued(ctx, { defaults, license, code, until, replay }) {
    const l = obj(license), id = str(l.id);
    return page(ctx, { title: 'License issued', active: 'licenses', content: h`${head('License issued', h`${ut(l.label, 80)} · ${statusChip(l.status)}`)}
${code ? h`<section class="card secret"><h2>One-time code</h2><p class="banner warn inline-banner" role="note">Copy it now. This panel does not store it and will not show it again. You can issue a replacement code from the license page.</p>
<p class="codebox"><code id="code" class="mono bigcode" dir="ltr">${code}</code></p>
<p><button class="btn primary" type="button" data-copy="#code">Copy code</button></p>
<p class="hint">Valid until ${time(until, ctx.now)} (24 hours). The app redeems it once with <code class="mono">redeem(code)</code>.${replay ? ' This request was a repeat of an earlier one, so the same code is shown.' : ''}</p></section>`
        : h`<section class="card"><p>This license is bound to a user, so it needs no code. The user gets it automatically.</p></section>`}
<p><a class="btn" href="/licenses/${encodeURIComponent(id)}">Open license</a> <a class="btn" href="/licenses/new${qs(defaults)}">Issue another</a> <a class="btn quiet" href="/licenses">All licenses</a></p>` });
  }

  function invited(ctx, { license, code, until, replay }) {
    const l = obj(license);
    return page(ctx, { title: 'Replacement code', active: 'licenses', content: h`${head('Replacement code', h`${ut(l.label, 80)}`)}
<section class="card secret"><h2>One-time code</h2><p class="banner warn inline-banner" role="note">The previous code stopped working. Copy this one now: it is not stored and will not be shown again.</p>
<p class="codebox"><code id="code" class="mono bigcode" dir="ltr">${code}</code></p><p><button class="btn primary" type="button" data-copy="#code">Copy code</button></p>
<p class="hint">Valid until ${time(until, ctx.now)} (24 hours).${replay ? ' This request was a repeat of an earlier one, so the same code is shown.' : ''}</p></section>
<p><a class="btn" href="/licenses/${encodeURIComponent(str(l.id))}">Back to license</a></p>` });
  }

  function revokeConfirm(ctx, { license, idem, error }) {
    const l = obj(license), id = str(l.id), eid = encodeURIComponent(id);
    return page(ctx, { title: 'Revoke license', active: 'licenses', content: h`<p class="crumb"><a href="/licenses/${eid}">${ut(l.label, 60)}</a></p>${head('Revoke license', '')}${errorBanner(error)}
<form method="post" action="/licenses/${eid}/revoke" class="card stack danger-card">${hidden(ctx, idem)}
<p>Revoking ends <strong>${ut(l.label, 80)}</strong> for good. Every device loses it at once and any pending code stops working. This cannot be undone.</p>
<label>Type the license label or ID to confirm<input name="confirm" required autocomplete="off" dir="auto" spellcheck="false" maxlength="200"></label>
<p class="hint">Label: ${ut(l.label, 80)} · ID: <code class="mono">${clip(id, 40)}</code></p>
<div class="actions"><button class="btn danger" type="submit">Revoke license</button><a class="btn quiet" href="/licenses/${eid}">Cancel</a></div></form>` });
  }

  function trials(ctx, { rows, status, offset, limit, more, idem, error, flash }) {
    const opts = { active: 'Active', expired: 'Expired', reset: 'Reset' };
    return page(ctx, { title: 'Trials', active: 'trials', flash: flashBanner(flash.key, flash.n), content: h`${errorBanner(error)}${head('Trials', 'Free trials of this app. Resetting lets a device or account start a new trial.')}
<form class="filters" method="get" action="/trials"><label>Status<select name="status"><option value="">Any</option>${Object.entries(opts).map(([k, v]) => h`<option value="${k}"${k === status ? raw(' selected') : ''}>${v}</option>`)}</select></label><button class="btn" type="submit">Apply</button></form>
${rows.length ? h`<div class="tablewrap"><table class="t"><thead><tr><th>Trial</th><th>Status</th><th>Device</th><th>Account</th><th>Features</th><th>Started</th><th>Expires</th><th></th></tr></thead><tbody>${rows.map((r) => { const id = str(r.id); return h`<tr>
<td data-label="Trial"><code class="mono">${clip(id, 12)}</code></td><td data-label="Status">${statusChip(r.status)}</td>
<td data-label="Device"><code class="mono">${clip(str(r.device), 8) || '—'}</code>${r.hardware ? h` <span class="chip tag">hardware</span>` : ''}</td>
<td data-label="Account">${r.subject ? h`<a class="mono" href="/users${qs({ search: str(r.subject) })}">${clip(str(r.subject), 12)}</a>` : raw('<span class="faint">—</span>')}</td>
<td data-label="Features">${features(r.features)}</td><td data-label="Started">${time(r.started, ctx.now, { withRelative: false })}</td><td data-label="Expires">${time(r.expires, ctx.now)}</td>
<td data-label="">${r.status === 'reset' ? '' : h`<form method="post" action="/trials/reset" class="inline" data-confirm="Reset this trial? The device and its account can start a new one.">${hidden(ctx, idem('trial-' + id))}<input type="hidden" name="trial" value="${clip(id, 32)}"><button class="btn" type="submit">Reset</button></form>`}</td></tr>`; })}</tbody></table></div>`
        : h`<div class="empty"><p>${status ? 'No trials with this status.' : 'No trials yet. They appear when an app calls startTrial().'}</p></div>`}
${pager('/trials', { status }, offset, limit, rows.length, more)}
<section class="card"><h2>Reset by account</h2><p class="sub">Resets every trial claimed by one user ID.</p><form method="post" action="/trials/reset" class="stack" data-confirm="Reset the trial of this user?">${hidden(ctx, idem('trial-account'))}<label>User ID<input name="subject" required maxlength="32" class="mono" dir="ltr" autocomplete="off" spellcheck="false"></label><button class="btn" type="submit">Reset trial</button></form></section>` });
  }

  function users(ctx, { search, rows, error, idem }) {
    return page(ctx, { title: 'Users', active: 'users', content: h`${errorBanner(error)}${head('Users', 'Find app users by email, name or ID to bind a license or reset a trial.')}
<form class="filters" method="get" action="/users" role="search"><label class="grow">Search<input name="search" value="${search}" minlength="2" maxlength="80" dir="auto" placeholder="At least 2 characters" required></label><button class="btn" type="submit">Search</button></form>
${rows === null ? '' : rows.length ? h`<div class="tablewrap"><table class="t"><thead><tr><th>Name</th><th>Email</th><th>ID</th><th>Status</th><th></th></tr></thead><tbody>${rows.map((u) => { const id = str(u.id); return h`<tr>
<td data-label="Name">${ut(u.name, 60) }</td><td data-label="Email">${ut(u.email, 80)}</td><td data-label="ID">${copyId(id)}</td>
<td data-label="Status"><span class="chip ${u.active ? 'ok' : 'danger'}"><i class="dot" aria-hidden="true"></i>${u.active ? 'Active' : 'Suspended'}</span> <span class="chip ${u.verified ? 'ok' : 'neutral'}"><i class="dot" aria-hidden="true"></i>${u.verified ? 'Verified' : 'Unverified'}</span></td>
<td data-label=""><a class="btn" href="/licenses/new${qs({ user: id })}">Issue license</a>
<form method="post" action="/trials/reset" class="inline" data-confirm="Reset the trial of this user?">${hidden(ctx, idem('user-' + id))}<input type="hidden" name="subject" value="${clip(id, 32)}"><button class="btn" type="submit">Reset trial</button></form></td></tr>`; })}</tbody></table></div>`
        : h`<div class="empty"><p>No users match “${clip(search, 60)}”.</p></div>`}` });
  }

  function errorPage(ctx, e, { title = 'Something went wrong', back = '/' } = {}) {
    const d = norm(e);
    return layout({ title, session: ctx ? ctx.session : null, content: h`<section class="card narrow"><h1>${title}</h1>${errorBanner(d)}<p><a class="btn" href="${back}">Go back</a></p></section>` });
  }

  return { login, dashboard, licenses, licenseDetail, eventsPage, issueForm, issued, invited, revokeConfirm, trials, users, errorPage, errorBanner, FLASH, MODES, time };
}

module.exports = { makeViews, qs };
