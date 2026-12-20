'use strict';

const FEATURE = /^[a-z][a-z0-9_]{0,39}$/;
const MODES = ['device', 'account', 'combined'];
const HARDWARE = ['off', 'required', 'pinned'];

const clean = (v, max) => (typeof v === 'string' ? v.replace(/\0/g, '').slice(0, max) : '');
const wholeNumber = (s) => (/^\d{1,5}$/.test(String(s).trim()) ? Number(String(s).trim()) : NaN);

function parseFeatures(text) {
  return [...new Set(clean(text, 2000).toLowerCase().split(/[\s,;]+/).filter(Boolean))];
}

/** Validates the issue form with the same rules as the API, so mistakes are caught before the request. */
function parseIssue(f) {
  const values = {
    label: clean(f.label, 200).trim(), mode: clean(f.mode, 20), seats: clean(f.seats, 6).trim() || '1',
    hardware: clean(f.hardware, 20) || 'off', fingerprint: clean(f.fingerprint, 100).trim().toLowerCase(),
    subject: clean(f.subject, 100).trim(), features: clean(f.features, 2000).trim(),
    duration: f.duration === 'permanent' ? 'permanent' : 'days', days: clean(f.days, 6).trim() || '30',
  };
  const errors = {};
  if (!values.label || values.label.length > 80) errors.label = 'Enter a label of 1 to 80 characters.';
  if (!MODES.includes(values.mode)) { errors.mode = 'Choose a mode.'; values.mode = 'device'; }
  const account = values.mode === 'account';
  if (!HARDWARE.includes(values.hardware)) errors.hardware = 'Choose a hardware check.';
  let seats = account ? 0 : wholeNumber(values.seats);
  if (!account && !(seats >= 1 && seats <= 25)) errors.seats = 'Seats must be 1 to 25.';
  const hardware = account ? 'off' : values.hardware;
  if (hardware === 'pinned') {
    if (seats !== 1 && !errors.seats) errors.seats = 'A pinned license holds exactly 1 seat.';
    if (!/^[a-f0-9]{64}$/.test(values.fingerprint)) errors.fingerprint = 'A fingerprint is 64 lowercase hex characters.';
  }
  if (values.mode === 'device') values.subject = '';
  else if (values.subject && !/^[A-Za-z0-9_-]{1,32}$/.test(values.subject)) errors.subject = 'A user ID is up to 32 letters, digits, hyphens or underscores.';
  const features = parseFeatures(values.features);
  if (!features.length || features.length > 16 || !features.every((x) => FEATURE.test(x))) errors.features = 'Use 1 to 16 lowercase names (letters, digits, underscores, starting with a letter).';
  let days = 0;
  if (values.duration === 'days') {
    days = wholeNumber(values.days);
    if (!(days >= 1 && days <= 3650)) errors.days = 'Days must be 1 to 3650.';
  }
  const body = { label: values.label, mode: values.mode, features, seats: account ? 0 : seats, days, hardware };
  if (hardware === 'pinned') body.fingerprint = values.fingerprint;
  if (values.subject && values.mode !== 'device') body.subject = values.subject;
  return { values, errors, body, ok: Object.keys(errors).length === 0 };
}

function parseDays(text) {
  const n = wholeNumber(text);
  return n >= 1 && n <= 3650 ? n : null;
}

module.exports = { parseIssue, parseDays, parseFeatures, FEATURE };
