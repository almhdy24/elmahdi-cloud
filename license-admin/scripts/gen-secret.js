#!/usr/bin/env node
'use strict';
// Prints 32 random bytes as hex for SESSION_SECRET.
process.stdout.write(require('node:crypto').randomBytes(32).toString('hex') + '\n');
