#!/usr/bin/env node
// SADMS Tally Agent — keeps TallyPrime in step with SADMS, with no manual entry.
//
//   node agent.mjs            run continuously (what start-agent.cmd and the Windows start-up shortcut do)
//   node agent.mjs --check    test the setup: config, TallyPrime, open companies, SADMS token — sends nothing
//   node agent.mjs --once     run a single round and exit (for testing)
//   node agent.mjs --config C:\path\config.json
//
// SADMS decides what goes to Tally and builds every XML document; this program only carries it to TallyPrime on this
// PC (http://localhost:9000) and carries TallyPrime's answer back. See README.md.
import { existsSync, mkdirSync, readFileSync, unlinkSync, writeFileSync } from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { ConfigError, loadConfig } from './lib/config.mjs';
import { VERSION, runCycle } from './lib/cycle.mjs';
import { createLogger } from './lib/log.mjs';
import { Outbox } from './lib/outbox.mjs';
import * as sadms from './lib/sadms.mjs';
import { probeTally } from './lib/tally.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));
const args = process.argv.slice(2);
const flag = (name) => args.includes(name);
const option = (name) => {
  const i = args.indexOf(name);
  return i >= 0 ? args[i + 1] : undefined;
};

if (flag('--version')) {
  console.log(VERSION);
  process.exit(0);
}
if (flag('--help')) {
  console.log('Usage: node agent.mjs [--check | --once] [--config <config.json>]');
  process.exit(0);
}
if (Number(process.versions.node.split('.')[0]) < 18) {
  console.error(`Node.js 18 or newer is required (this PC has ${process.version}). Install the LTS version from nodejs.org.`);
  process.exit(2);
}

const configFile = path.resolve(option('--config') ?? path.join(here, 'config.json'));
let cfg;
try {
  cfg = loadConfig(configFile);
} catch (e) {
  console.error(e instanceof ConfigError ? e.message : `Could not load the configuration: ${e.message}`);
  process.exit(2);
}
const stateDir = path.join(path.dirname(configFile), 'state');
const log = createLogger(cfg);

if (flag('--check')) {
  process.exit(await check());
}

// One agent per PC: two would only race each other for the same work.
const lockFile = path.join(stateDir, 'agent.lock');
if (!takeLock(lockFile)) {
  log.error(`Another SADMS Tally Agent is already running on this PC (see ${lockFile}). Not starting a second one.`);
  process.exit(3);
}

let stopping = false;
let wake = null;
const stop = () => {
  if (!stopping) log.info('Stopping after the current item…');
  stopping = true;
  wake?.();
};
process.on('SIGINT', stop);
process.on('SIGTERM', stop);
process.on('exit', () => releaseLock(lockFile));

const outbox = new Outbox(path.join(stateDir, 'unreported-answers.json'));
const ctx = { cfg, log, outbox, state: {}, isStopping: () => stopping };
log.info(`SADMS Tally Agent ${VERSION} started on ${os.hostname()} — SADMS ${cfg.sadmsUrl}, TallyPrime ${cfg.tallyUrl}.`);
if (outbox.size > 0) log.info(`${outbox.size} answer(s) from an earlier run will be reported first.`);

let exitCode = 0;
do {
  let result;
  try {
    result = await runCycle(ctx);
  } catch (e) {
    log.error(`Unexpected error: ${e?.stack ?? e}`);
    result = { wait: 60, sent: 0 };
    exitCode = 1;
  }
  if (flag('--once') || stopping) break;
  await new Promise((resolve) => {
    const timer = setTimeout(resolve, result.wait * 1000);
    wake = () => {
      clearTimeout(timer);
      resolve();
    };
  });
  wake = null;
} while (!stopping);
log.info('Stopped.');
process.exit(exitCode);

async function check() {
  let ok = true;
  const line = (good, text) => {
    console.log(`${good ? '  OK  ' : '  FAIL'}  ${text}`);
    if (!good) ok = false;
  };
  console.log(`SADMS Tally Agent ${VERSION} — setup check (nothing is sent to Tally)\n`);
  line(true, `Configuration: ${configFile}`);
  const probe = await probeTally(cfg);
  line(probe.reachable, probe.reachable ? `TallyPrime answers at ${cfg.tallyUrl}: ${probe.banner}` : `TallyPrime at ${cfg.tallyUrl}: ${probe.error}`);
  if (probe.reachable) {
    console.log(`        Open companies: ${probe.companies ? probe.companies.join(', ') : '(could not be listed — SADMS will rely on the company name in each request)'}`);
  }
  try {
    const data = await sadms.poll(cfg, { checkOnly: true, agent: { version: VERSION, hostname: os.hostname() }, tally: probe });
    line(true, `SADMS accepted the agent token (${cfg.sadmsUrl}).`);
    line(data.enabled === true, data.enabled ? `Tally sync is on in SADMS, for Tally company "${data.companyName}".` : `Tally sync is not ready in SADMS: ${data.message}`);
    if (data.enabled && probe.reachable && probe.companies) {
      const open = probe.companies.some((c) => c.toLowerCase() === String(data.companyName).toLowerCase());
      line(open, open ? `Company "${data.companyName}" is open in TallyPrime.` : `Company "${data.companyName}" is NOT open in TallyPrime — open it there.`);
    }
  } catch (e) {
    line(false, `SADMS: ${e.message}`);
  }
  console.log(ok ? '\nAll checks passed. Start the agent with start-agent.cmd.' : '\nFix the items marked FAIL, then run this check again.');

  return ok ? 0 : 1;
}

function takeLock(file) {
  mkdirSync(path.dirname(file), { recursive: true });
  if (existsSync(file)) {
    const pid = Number(readFileSync(file, 'utf8').trim());
    if (pid && pid !== process.pid && alive(pid)) return false;
  }
  writeFileSync(file, String(process.pid), 'utf8');

  return true;
}

function releaseLock(file) {
  try {
    if (Number(readFileSync(file, 'utf8').trim()) === process.pid) unlinkSync(file);
  } catch {
    // already gone
  }
}

function alive(pid) {
  try {
    process.kill(pid, 0);
    return true;
  } catch (e) {
    return e.code === 'EPERM';
  }
}
