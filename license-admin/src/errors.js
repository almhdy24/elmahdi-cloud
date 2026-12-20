'use strict';

/** An error that is safe to describe to the signed-in owner. Never carries the key or raw upstream text. */
class AppError extends Error {
  constructor(code, { status = 0, http = 0, retryAfter = 0 } = {}) {
    super(code);
    this.name = 'AppError';
    this.code = String(code || 'unavailable').replace(/[^a-z0-9_]/gi, '').slice(0, 60) || 'unavailable';
    this.status = status;           // HTTP status the upstream answered (0 when none)
    this.http = http;               // status this app answers with
    this.retryAfter = retryAfter;
  }
}

const MESSAGES = {
  // Admin API and shared codes (docs/API.md)
  unknown_license: 'License not found. It may belong to another project or environment.',
  unknown_trial: 'Trial not found, or it was already reset.',
  trial_disabled: 'Free trials are turned off for this app.',
  invalid_trial: 'The trial is not valid.',
  idempotency_required: 'The request had no idempotency key. Reload the form and try again.',
  invalid_idempotency_key: 'The idempotency key is malformed. Reload the form and try again.',
  idempotency_mismatch: 'This form was already sent with different data. Reload the form and try again.',
  in_progress: 'The same request is still running. Wait a few seconds, then check the license list.',
  invalid_limit: 'The page size or offset is out of range.',
  invalid_input: 'The server rejected a value. Check the fields and try again.',
  inactive_license: 'The license is revoked or expired, so this action does not apply.',
  permanent: 'A permanent license has no end date, so it cannot be extended.',
  seat_limit: 'Every device seat is in use. Release a device first.',
  stale: 'That device seat no longer exists. Reload the license.',
  claimed: 'This account license is already bound to a user, so it needs no new code.',
  invalid_invite: 'The code is invalid, used or expired.',
  hardware_mismatch: 'The hardware fingerprint does not match.',
  invalid_user: 'That user does not exist or is suspended.',
  invalid_duration: 'Days must be a whole number from 1 to 3650.',
  invalid_seats: 'Seats are not valid for this mode. Account licenses use 0 seats, other modes 1 to 25.',
  pin_single_device: 'A pinned license holds exactly 1 seat.',
  fingerprint_required: 'A pinned license needs a 64-character hardware fingerprint (lowercase hex).',
  invalid_features: 'Features must be 1 to 16 names of lowercase letters, digits and underscores, starting with a letter.',
  auth_required: 'Authentication is not turned on for this environment, so account licenses and user search are unavailable.',
  unknown_action: 'The API does not know this action. The panel and the API may be out of date.',
  // Key, scope and environment problems (owner fixes them in the console)
  denied: 'The API refused the server key. Check that the key is active, belongs to the app in CLOUD_APP and holds the licenses.manage scope.',
  disabled: 'Licenses are turned off, the app is switched off or the environment is paused. Turn on Licenses in Project settings.',
  server_only: 'The key must be used from a server and must not send an Origin header.',
  unknown_app: 'The app in CLOUD_APP does not exist or is suspended.',
  unauthorized: 'The API did not accept the key.',
  project_trashed: 'The environment is in Trash. Restore it in the console.',
  license_required: 'Licenses are not available for this environment.',
  not_found: 'The API route was not found. Check CLOUD_API_BASE, CLOUD_PROJECT, CLOUD_ENV and CLOUD_APP.',
  // Limits and availability
  too_many: 'Too many requests. Wait a moment and try again.',
  daily_limit: 'The app reached its daily request limit.',
  too_large: 'The request was too large.',
  invalid_json: 'The API could not read the request.',
  json_required: 'The API expected a JSON request.',
  schema_outdated: 'The API database needs an update. Import the latest control schema on the server.',
  not_initialized: 'The API is not initialised yet.',
  busy: 'The API is busy. Try again in a moment.',
  unavailable: 'The API is unavailable right now. Try again in a moment.',
  // Raised by this app
  invalid_response: 'The API answered with something unexpected.',
  upstream_timeout: 'The API did not answer within 15 seconds. The change may or may not have been saved: check the license before sending it again.',
  upstream_unreachable: 'The API could not be reached. Check CLOUD_API_BASE and the network.',
  upstream_redirect: 'The API answered with a redirect, which this app does not follow. Check CLOUD_API_BASE.',
  upstream_too_large: 'The API answer was too large.',
  invalid_form: 'The form data is not valid.',
  wrong_confirmation: 'The confirmation text did not match.',
  csrf: 'The form expired or came from another site. Reload the page and try again.',
  forbidden_origin: 'The request came from another site.',
  too_many_attempts: 'Too many failed sign-in attempts. Try again later.',
  not_found_page: 'That page does not exist.',
  method_not_allowed: 'That method is not allowed here.',
  payload_too_large: 'The request body is too large.',
  unsupported_media: 'The request content type is not supported.',
  internal: 'Something went wrong in the panel. Try again.',
};

/** HTTP status this app answers with for an upstream failure. */
function httpFor(status) {
  if (status === 0) return 502;
  if (status === 401 || status === 403 || status === 404 || status === 410) return 502; // our configuration, not the browser's fault
  if (status === 429) return 429;
  if (status >= 500) return 502;
  return status >= 400 ? status : 502;
}

function describe(err) {
  if (!(err instanceof AppError)) return { code: 'internal', status: 0, http: 500, message: MESSAGES.internal, retryAfter: 0 };
  const known = Object.hasOwn(MESSAGES, err.code);
  return {
    code: known ? err.code : (err.code || 'unavailable'),
    status: err.status,
    http: err.http || (err.code === 'unknown_license' || err.code === 'unknown_trial' ? 404 : httpFor(err.status)),
    message: known ? MESSAGES[err.code] : 'The API reported an error this panel does not know. Details are in the code below.',
    retryAfter: err.retryAfter,
  };
}

module.exports = { AppError, MESSAGES, describe, httpFor };
