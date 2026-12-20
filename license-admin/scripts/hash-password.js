#!/usr/bin/env node
'use strict';
// Reads a password from the terminal (hidden) or stdin and prints an ADMIN_PASSWORD_HASH value.
// The password is never taken from argv, so it does not land in shell history or the process list.
const { hashPassword } = require('../src/password');

function readHidden(prompt) {
  return new Promise((resolve, reject) => {
    const stdin = process.stdin;
    process.stderr.write(prompt);
    let value = '';
    stdin.setRawMode(true);
    stdin.resume();
    stdin.setEncoding('utf8');
    const onData = (chunk) => {
      for (const ch of chunk) {
        if (ch === '\u0003') { stdin.setRawMode(false); process.stderr.write('\n'); reject(new Error('Cancelled')); return; }
        if (ch === '\r' || ch === '\n' || ch === '\u0004') { stdin.setRawMode(false); stdin.pause(); stdin.off('data', onData); process.stderr.write('\n'); resolve(value); return; }
        if (ch === '\u007f' || ch === '\b') value = value.slice(0, -1);
        else value += ch;
      }
    };
    stdin.on('data', onData);
  });
}

function readPipe() {
  return new Promise((resolve, reject) => {
    let data = '';
    process.stdin.setEncoding('utf8');
    process.stdin.on('data', (c) => { data += c; if (data.length > 4096) reject(new Error('Input too long')); });
    process.stdin.on('end', () => resolve(data.replace(/\r?\n$/, '')));
    process.stdin.on('error', reject);
  });
}

(async () => {
  let password;
  if (process.stdin.isTTY) {
    password = await readHidden('New admin password (12 characters or more): ');
    const again = await readHidden('Repeat the password: ');
    if (password !== again) throw new Error('The passwords do not match.');
  } else password = await readPipe();
  if (password.length < 12) throw new Error('Use at least 12 characters.');
  process.stdout.write((await hashPassword(password)) + '\n');
})().catch((e) => { process.stderr.write(e.message + '\n'); process.exit(1); });
