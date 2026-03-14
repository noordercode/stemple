#!/usr/bin/env node
/*
 * Stemple player build — concatenates assets/src/*.js into the shipped
 * assets/dist/stemple.js.
 *
 * The source files are byte fragments of one IIFE, not standalone ES modules:
 *   - constants.js opens `(function(){`
 *   - init.js closes `})();`
 *   - everything between is concatenated verbatim in MODULES order.
 *
 * Because the build is a pure byte concatenation (Buffers, no re-encoding),
 * the output is identical to hand-editing dist directly — modulo the one-line
 * generated-file header prepended below. That keeps the build trivially
 * verifiable: `dist` minus its first line must equal the concatenated sources.
 *
 * Zero npm dependencies — pure Node stdlib. Run via `npm run build`.
 */
const fs = require('fs');
const path = require('path');

const ROOT = path.join(__dirname, '..');
const SRC  = path.join(ROOT, 'stemple', 'assets', 'src');
const DIST = path.join(ROOT, 'stemple', 'assets', 'dist', 'stemple.js');

// Concatenation order. constants first (IIFE opener + shared config),
// init last (orchestration + boot + IIFE closer). The middle order follows
// declaration-before-use: log/helpers/prebuffer/ramp/sync are all referenced
// from inside init().
const MODULES = ['constants', 'log', 'helpers', 'prebuffer', 'ramp', 'sync', 'init'];

const HEADER = '/* Stemple player runtime — generated from assets/src/*.js by bin/build-js.js. Do not edit directly; edit the sources and run `npm run build`. */\r\n';

const parts = [Buffer.from(HEADER, 'utf8')];
for (const name of MODULES) {
  const file = path.join(SRC, name + '.js');
  if (!fs.existsSync(file)) {
    console.error(`FATAL: missing source ${path.relative(ROOT, file)}`);
    process.exit(1);
  }
  parts.push(fs.readFileSync(file)); // raw Buffer — preserves CRLF byte-for-byte
}

const out = Buffer.concat(parts);
fs.writeFileSync(DIST, out);
console.log(`Built ${path.relative(ROOT, DIST)} from ${MODULES.length} sources (${out.length} bytes).`);
