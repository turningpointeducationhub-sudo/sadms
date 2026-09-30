#!/usr/bin/env node
/**
 * First-run setup for a fresh machine.
 *
 * Creates both `.env` files from their examples and generates real JWT
 * secrets. The examples ship with the secrets blank on purpose — committing a
 * working secret is how a development key ends up in production — but the API
 * validates its environment at boot and refuses to start without them, so
 * copying the example by hand fails immediately with a message about minimum
 * length. This closes that gap.
 *
 * Deliberately uses only Node built-ins, so it can be run BEFORE `npm install`
 * on a machine that has nothing but Node.
 *
 *   node scripts/setup.mjs            # create anything missing
 *   node scripts/setup.mjs --force    # overwrite, e.g. to reset to localhost
 */
import { randomBytes } from 'node:crypto';
import { copyFileSync, existsSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const force = process.argv.includes('--force');

const green = (t) => `\x1b[32m${t}\x1b[0m`;
const yellow = (t) => `\x1b[33m${t}\x1b[0m`;
const red = (t) => `\x1b[31m${t}\x1b[0m`;

let failed = false;

// ---- Node version -----------------------------------------------------
const major = Number(process.versions.node.split('.')[0]);

if (major < 20) {
  console.error(red(`\n  Node ${process.versions.node} is too old — this project needs 20 or newer.`));
  console.error('  Install it from https://nodejs.org and run this again.\n');
  process.exit(1);
}

console.log(`\n  Node ${process.versions.node} ${green('OK')}`);

// ---- Environment files ------------------------------------------------
function ensureEnv(relative, transform) {
  const target = join(root, relative);
  const example = `${target}.example`;

  if (!existsSync(example)) {
    console.log(`  ${red('missing')} ${relative}.example — is this a complete checkout?`);
    failed = true;

    return;
  }

  if (existsSync(target) && !force) {
    console.log(`  ${yellow('kept')}    ${relative} (already exists — use --force to recreate)`);

    return;
  }

  copyFileSync(example, target);

  const contents = transform ? transform(readFileSync(target, 'utf8')) : null;
  if (contents !== null) writeFileSync(target, contents);

  console.log(`  ${green('created')} ${relative}`);
}

/** 48 random bytes, comfortably over the 32-character minimum. */
const secret = () => randomBytes(48).toString('base64url');

ensureEnv('apps/api/.env', (text) =>
  text
    .replace(/^JWT_ACCESS_SECRET=.*$/m, `JWT_ACCESS_SECRET=${secret()}`)
    // Deliberately a second, different value: one leaked secret must not also
    // let an attacker mint refresh tokens.
    .replace(/^JWT_REFRESH_SECRET=.*$/m, `JWT_REFRESH_SECRET=${secret()}`));

ensureEnv('apps/web/.env');

if (failed) process.exit(1);

// ---- What to do next --------------------------------------------------
console.log(`
  ${green('Setup complete.')} Next, on this machine:

    npm install                       install dependencies (a few minutes)
    docker compose up -d              start PostgreSQL on port 5433
    npm run db:push                   create the tables
    npm run db:reset -- --confirm     empty system  ${yellow('(or)')}  npm run db:seed  demo data
    npm run dev                       API on :4000, web on :5173

  Then open http://localhost:5173 and sign in as
    admin@sfa.test / Admin@12345

  No Docker? Install PostgreSQL 17 yourself, create a database, and point
  DATABASE_URL in apps/api/.env at it.
`);
