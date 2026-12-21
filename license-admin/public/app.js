(function () {
  'use strict';
  var $ = function (sel, root) { return (root || document).querySelector(sel); };
  var $$ = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };

  function copyText(text, button) {
    var done = function () {
      if (!button) return;
      var old = button.textContent;
      button.textContent = 'Copied';
      setTimeout(function () { button.textContent = old; }, 1500);
    };
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(done, function () { fallback(text, done); });
    } else fallback(text, done);
  }
  function fallback(text, done) {
    var area = document.createElement('textarea');
    area.value = text; area.setAttribute('readonly', '');
    area.className = 'skip';
    document.body.appendChild(area);
    area.select();
    try { document.execCommand('copy'); done(); } catch (e) { /* the code stays selectable on the page */ }
    document.body.removeChild(area);
  }

  document.addEventListener('click', function (e) {
    var t = e.target.closest ? e.target.closest('button') : null;
    if (!t) return;
    if (t.hasAttribute('data-copy')) {
      var el = $(t.getAttribute('data-copy'));
      if (el) copyText(el.textContent.trim(), t);
    } else if (t.hasAttribute('data-copy-text')) {
      copyText(t.getAttribute('data-copy-text'), t);
    } else if (t.hasAttribute('data-fill')) {
      var form = t.form || t.closest('form');
      var input = form && form.elements[t.getAttribute('data-target')];
      if (input) { input.value = t.getAttribute('data-fill'); input.dispatchEvent(new Event('input', { bubbles: true })); }
    }
  });

  document.addEventListener('submit', function (e) {
    var form = e.target;
    var message = form.getAttribute && form.getAttribute('data-confirm');
    if (message && !window.confirm(message)) { e.preventDefault(); return; }
    // Block a second tap; the form also carries an idempotency key, so a repeat could never duplicate a change.
    setTimeout(function () { $$('button[type=submit]', form).forEach(function (b) { b.disabled = true; }); }, 0);
  });
  window.addEventListener('pageshow', function () { $$('button[type=submit]').forEach(function (b) { b.disabled = false; }); });

  var issue = $('form[data-issue]');
  if (!issue) return;
  var el = issue.elements;
  function value(name) { var c = $('input[name=' + name + ']:checked', issue); return c ? c.value : ''; }
  function toggle(selector, show) {
    $$(selector, issue).forEach(function (n) {
      n.hidden = !show;
      $$('input, select', n).forEach(function (i) { if (i.name) i.disabled = !show; });
    });
  }
  function sync() {
    var mode = value('mode');
    toggle('[data-when-device]', mode !== 'account');
    toggle('[data-when-account]', mode !== 'device');
    var pinned = mode !== 'account' && el.hardware.value === 'pinned';
    toggle('[data-when-pinned]', pinned);
    if (pinned) el.seats.value = '1';
    toggle('[data-when-days]', value('duration') === 'days');
    function amount(input, unit) {
      if (!input.value || !input.validity.valid) return 'choose ' + unit + 's';
      return input.value + ' ' + unit + (Number(input.value) === 1 ? '' : 's');
    }
    var seats = mode === 'account' ? '' : ', ' + amount(el.seats, 'seat');
    var duration = value('duration') === 'days' ? amount(el.days, 'day') : 'permanent';
    $('[data-preview]', issue).textContent = mode + ' license' + seats + ', ' + duration;
    var fp = el.fingerprint, hint = $('[data-fp-hint]', issue);
    if (fp && pinned) {
      var ok = /^[a-f0-9]{64}$/.test(fp.value.trim());
      fp.setCustomValidity(ok ? '' : 'Enter 64 lowercase hex characters.');
      if (hint) hint.textContent = fp.value ? (ok ? 'Looks right.' : fp.value.trim().length + ' of 64 characters, lowercase 0-9 and a-f only.') : '64 lowercase hex characters (0-9, a-f).';
    } else if (fp) fp.setCustomValidity('');
  }
  var chips = $('[data-chips]', issue), featureInput = $('[data-features]', issue);
  function drawChips() {
    var seen = {}, names = featureInput.value.toLowerCase().split(/[\s,;]+/).filter(function (x) { if (!x || seen[x]) return false; seen[x] = 1; return true; });
    while (chips.firstChild) chips.removeChild(chips.firstChild);
    var bad = false;
    names.forEach(function (n) {
      var c = document.createElement('span');
      var ok = /^[a-z][a-z0-9_]{0,39}$/.test(n);
      if (!ok) bad = true;
      c.className = 'chip ' + (ok ? 'tag' : 'danger');
      c.textContent = n;
      chips.appendChild(c);
    });
    featureInput.setCustomValidity(bad || names.length > 16 ? 'Use up to 16 lowercase names: letters, digits, underscores, starting with a letter.' : '');
  }
  issue.addEventListener('change', sync);
  issue.addEventListener('input', function (e) { if (e.target === featureInput) drawChips(); if (e.target === el.fingerprint || e.target === el.days || e.target === el.seats) sync(); });
  sync(); drawChips();

  var search = $('[data-user-search]', issue), results = $('[data-user-results]', issue), timer = 0;
  if (search) search.addEventListener('input', function () {
    clearTimeout(timer);
    var term = search.value.trim();
    while (results.firstChild) results.removeChild(results.firstChild);
    if (term.length < 2) return;
    timer = setTimeout(function () {
      fetch('/users.json?search=' + encodeURIComponent(term), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          while (results.firstChild) results.removeChild(results.firstChild);
          var users = data && data.users ? data.users : [];
          if (!users.length) { var none = document.createElement('li'); none.className = 'faint'; none.textContent = data && data.error ? data.error.message : 'No users found.'; results.appendChild(none); return; }
          users.forEach(function (u) {
            var li = document.createElement('li'), b = document.createElement('button');
            b.type = 'button'; b.setAttribute('dir', 'auto');
            b.textContent = (u.name || '') + ' ' + (u.email || '') + ' (' + u.id + ')';
            b.addEventListener('click', function () { el.subject.value = u.id; while (results.firstChild) results.removeChild(results.firstChild); search.value = ''; });
            li.appendChild(b); results.appendChild(li);
          });
        }).catch(function () { /* the user ID field still works by hand */ });
    }, 250);
  });
})();
