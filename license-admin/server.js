#!/usr/bin/env node
'use strict';
const path = require('node:path');
const { loadEnvFile } = require('./src/env');

loadEnvFile(process.env.ENV_FILE || path.join(__dirname, '.env'));

const { loadConfig, ConfigError } = require('./src/config');
const { createUpstream } = require('./src/upstream');
const { createApp } = require('./src/app');

let config;
try {
  config = loadConfig(process.env);
} catch (e) {
  if (e instanceof ConfigError) {
    process.stderr.write('license-admin cannot start. Fix these settings (see .env.example and README.md):\n' + e.problems.map((p) => ' - ' + p).join('\n') + '\n');
    process.exit(1);
  }
  throw e;
}

const upstream = createUpstream({ base: config.apiBase, project: config.project, env: config.env, app: config.app, key: config.serverKey, timeoutMs: config.upstreamTimeoutMs });
const { server, emit } = createApp({ config, upstream });

server.listen(config.port, config.host, () => {
  const a = server.address();
  process.stdout.write(`license-admin listening on http://${a.address}:${a.port}\n`
    + `  API      ${config.apiBase}  (${config.project}/${config.env}, app ${config.app})\n`
    + `  Server key  set (value never shown)\n`
    + `  Cookies  Secure=${config.cookieSecure ? 'on' : 'OFF'}  Session=${config.sessionSeconds / 3600} h  Trust proxy=${config.trustProxy ? 'on' : 'off'}\n`);
  if (!config.cookieSecure) process.stdout.write('  Warning: COOKIE_SECURE is off. Serve this app over HTTPS and set COOKIE_SECURE=1 outside local testing.\n');
});

let closing = false;
function shutdown(signal) {
  if (closing) return;
  closing = true;
  emit({ type: 'lifecycle', event: 'shutdown', signal });
  server.close(() => process.exit(0));
  server.closeIdleConnections();
  setTimeout(() => { server.closeAllConnections(); process.exit(0); }, 8000).unref();
}
process.on('SIGTERM', () => shutdown('SIGTERM'));
process.on('SIGINT', () => shutdown('SIGINT'));
process.on('unhandledRejection', () => { emit({ type: 'error', name: 'unhandledRejection' }); });
