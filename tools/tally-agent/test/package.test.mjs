import assert from 'node:assert/strict';
import { execFile, execFileSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { test } from 'node:test';
import { promisify } from 'node:util';
import { VERSION } from '../lib/cycle.mjs';
import { AGENT_DIR, ROOT, buildPackage, readRuntime, sha256, sourceFiles, verifyPackage } from '../packaging/build-package.mjs';
import { buildZip, crc32, readZip } from '../packaging/zip.mjs';

const run = promisify(execFile);
const tmp = () => mkdtempSync(path.join(os.tmpdir(), 'tally-package-'));
const DATE = new Date('2026-12-01T10:20:30Z');
const SOURCE = { date: DATE, label: 'git commit 0000000 (test build)' };

/** A stand-in for the official Node.js zip: the same layout with tiny files, and a pin that matches it. */
function fakeRuntime({ exe = Buffer.from('MZ stand-in for node.exe'), license = Buffer.from('Node.js LICENSE (stand-in)') } = {}) {
  const top = 'node-v99.0.0-win-x64';
  const zip = buildZip([
    { name: `${top}/`, dir: true },
    { name: `${top}/node.exe`, data: exe },
    { name: `${top}/LICENSE`, data: license },
    { name: `${top}/npm.cmd`, data: Buffer.from('@echo npm\r\n') },
  ], DATE);
  const runtime = {
    version: 'v99.0.0', line: 'test', platform: 'win-x64', url: 'https://nodejs.org/dist/v99.0.0/node-v99.0.0-win-x64.zip',
    sha256: sha256(zip), size: zip.length,
    files: {
      'node.exe': { from: `${top}/node.exe`, sha256: sha256(exe), size: exe.length },
      LICENSE: { from: `${top}/LICENSE`, sha256: sha256(license), size: license.length },
    },
  };

  return { zip, runtime };
}

/** A copy of the agent folder's packaged files (and package.json), to modify freely. */
function copyAgent() {
  const dir = tmp();
  for (const file of [...sourceFiles(AGENT_DIR), 'package.json']) {
    mkdirSync(path.dirname(path.join(dir, file)), { recursive: true });
    writeFileSync(path.join(dir, file), readFileSync(path.join(AGENT_DIR, file)));
  }

  return dir;
}

function unpack(zip) {
  const dir = tmp();
  const z = readZip(zip);
  for (const e of z.entries.values()) {
    const target = path.join(dir, e.name);
    if (e.dir) mkdirSync(target, { recursive: true });
    else writeFileSync(target, z.extract(e.name));
  }

  return dir;
}

test('zip: stored and deflated entries round-trip with size and CRC-32 checks; damage and unsafe names are refused', async () => {
  assert.equal(crc32(Buffer.from('123456789')), 0xcbf43926, 'the standard CRC-32 check value');
  const text = Buffer.from('साखर ५० किलो\r\n'.repeat(5000), 'utf8');
  const noise = randomBytes(4000);
  const zip = buildZip([{ name: 'a/', dir: true }, { name: 'a/text.txt', data: text }, { name: 'a/noise.bin', data: noise }, { name: 'a/empty', data: Buffer.alloc(0) }], DATE);
  const z = readZip(zip);
  assert.deepEqual([...z.entries.keys()], ['a/', 'a/empty', 'a/noise.bin', 'a/text.txt'], 'sorted by name');
  assert.equal(z.entries.get('a/text.txt').method, 8, 'compressible data is deflated');
  assert.equal(z.entries.get('a/noise.bin').method, 0, 'incompressible data is stored');
  assert.ok(z.extract('a/text.txt').equals(text));
  assert.ok(z.extract('a/noise.bin').equals(noise));
  assert.equal(z.extract('a/empty').length, 0);
  const e = z.entries.get('a/text.txt');
  assert.deepEqual([e.time, e.day], [21135, 23937], '2026-12-01 10:20:30 as an MS-DOS time and date');

  const damaged = Buffer.from(zip);
  damaged[e.offset + 30 + 'a/text.txt'.length + 20] ^= 0xff;
  assert.throws(() => readZip(damaged).extract('a/text.txt'));
  for (const bad of ['../evil.txt', '/abs.txt', 'a\\b.txt', 'a//b.txt', 'ü.txt']) {
    assert.throws(() => buildZip([{ name: bad, data: Buffer.from('x') }], DATE), /Unsafe or non-ASCII/, bad);
  }
  assert.throws(() => buildZip([{ name: 'x', data: Buffer.from('1') }, { name: 'x', data: Buffer.from('2') }], DATE), /Duplicate/);

  // Interoperability: the system's own unzip reads it, where one is installed.
  try {
    execFileSync('unzip', ['-v'], { stdio: 'ignore' });
  } catch {
    return;
  }
  const file = path.join(tmp(), 't.zip');
  writeFileSync(file, zip);
  const { stdout } = await run('unzip', ['-t', file]);
  assert.match(stdout, /No errors detected/);
});

test('package: exactly the agent, its launchers, node\\node.exe + LICENSE, BUILD-INFO.txt and SHA256SUMS.txt — never config.json, state, logs or tests', () => {
  const dir = copyAgent();
  writeFileSync(path.join(dir, 'config.json'), JSON.stringify({ agentToken: `tly_${'cd34'.repeat(10)}` }));
  for (const [sub, name] of [['state', 'agent.lock'], ['logs', 'agent-2026-12-01.log'], ['test', 'x.test.mjs'], ['dist', 'old.zip']]) {
    mkdirSync(path.join(dir, sub), { recursive: true });
    writeFileSync(path.join(dir, sub, name), 'x');
  }
  const { zip, runtime } = fakeRuntime();
  const built = buildPackage({ agentDir: dir, runtime, runtimeZip: zip, source: SOURCE });

  assert.deepEqual(sourceFiles(dir), ['README.md', 'agent.mjs', 'check-setup.cmd', 'config.example.json', 'install-autostart.cmd',
    'install-autostart.ps1', 'lib/config.mjs', 'lib/cycle.mjs', 'lib/log.mjs', 'lib/outbox.mjs', 'lib/sadms.mjs', 'lib/tally.mjs',
    'run-hidden.vbs', 'start-agent.cmd', 'uninstall-autostart.cmd', 'uninstall-autostart.ps1']);
  const expected = [`${ROOT}/`, `${ROOT}/lib/`, `${ROOT}/node/`,
    ...[...sourceFiles(dir), 'node/node.exe', 'node/LICENSE', 'BUILD-INFO.txt', 'SHA256SUMS.txt'].map((f) => `${ROOT}/${f}`)].sort();
  const z = readZip(built.zip);
  assert.deepEqual([...z.entries.keys()], expected);
  assert.equal(built.name, `SADMS-Tally-Agent-${VERSION}-win-x64.zip`);
  assert.equal(z.extract(`${ROOT}/node/node.exe`).toString(), 'MZ stand-in for node.exe');
  assert.equal(z.extract(`${ROOT}/node/LICENSE`).toString(), 'Node.js LICENSE (stand-in)');
  assert.doesNotMatch(built.zip.toString('latin1'), /tly_[0-9a-f]{40}/, 'the token in config.json is nowhere in the zip');
});

test('package: the same source gives the same bytes — launchers CRLF, code byte-identical to git, whatever the checkout did', () => {
  // A checkout with the opposite line ends: launchers LF, code CRLF.
  const dir = copyAgent();
  for (const f of ['start-agent.cmd', 'run-hidden.vbs', 'install-autostart.ps1']) {
    writeFileSync(path.join(dir, f), readFileSync(path.join(dir, f), 'utf8').replace(/\r\n/g, '\n'));
  }
  for (const f of ['agent.mjs', 'lib/cycle.mjs', 'README.md']) {
    writeFileSync(path.join(dir, f), readFileSync(path.join(dir, f), 'utf8').replace(/\r?\n/g, '\r\n'));
  }
  const { zip, runtime } = fakeRuntime();
  const a = buildPackage({ agentDir: dir, runtime, runtimeZip: zip, source: SOURCE });
  const b = buildPackage({ runtime, runtimeZip: zip, source: SOURCE });
  const c = buildPackage({ runtime, runtimeZip: zip, source: SOURCE });
  assert.ok(b.zip.equals(c.zip), 'built twice: identical bytes');
  assert.ok(a.zip.equals(b.zip), 'line-end differences in the checkout change nothing');

  const z = readZip(a.zip);
  for (const f of sourceFiles(AGENT_DIR).filter((x) => /\.(cmd|ps1|vbs)$/.test(x))) {
    const text = z.extract(`${ROOT}/${f}`).toString('latin1');
    assert.ok(text.endsWith('\r\n') && !/[^\r]\n/.test(text), `${f}: every line ends CRLF`);
    assert.doesNotMatch(text, /[^\x09\x0a\x0d\x20-\x7e]/, `${f}: plain ASCII`);
  }
  for (const f of ['agent.mjs', 'lib/tally.mjs', 'config.example.json']) {
    assert.equal(z.extract(`${ROOT}/${f}`).toString('utf8'), readFileSync(path.join(AGENT_DIR, f), 'utf8').replace(/\r\n/g, '\n'), `${f} as stored in git`);
  }
});

test('package: SHA256SUMS.txt covers every file; verify passes it and names a changed, missing or private file', () => {
  const { zip, runtime } = fakeRuntime();
  const built = buildPackage({ runtime, runtimeZip: zip, source: SOURCE });
  const good = verifyPackage(built.zip);
  assert.deepEqual(good.problems, []);
  assert.equal(good.ok, true);
  assert.equal(good.checked, built.files.length - 1, 'every file except SHA256SUMS.txt itself');
  assert.match(good.buildInfo, new RegExp(`^SADMS Tally Agent ${VERSION.replace(/\./g, '\\.')} `));
  assert.match(good.buildInfo, /git commit 0000000 \(test build\)/);
  assert.match(good.buildInfo, /v99\.0\.0, test, in the node folder/);
  for (const line of built.sums.trim().split('\n')) {
    const [hash, file] = line.split('  ');
    assert.equal(sha256(readZip(built.zip).extract(`${ROOT}/${file}`)), hash, file);
  }

  const z = readZip(built.zip);
  const tampered = [...z.entries.values()]
    .filter((e) => e.name !== `${ROOT}/node/LICENSE`)
    .map((e) => (e.dir ? { name: e.name, dir: true } : { name: e.name, data: z.extract(e.name) }))
    .map((e) => (e.name === `${ROOT}/agent.mjs` ? { ...e, data: Buffer.concat([e.data, Buffer.from('// changed\n')]) } : e));
  tampered.push({ name: `${ROOT}/config.json`, data: Buffer.from('{}') });
  const bad = verifyPackage(buildZip(tampered, DATE));
  assert.equal(bad.ok, false);
  assert.ok(bad.problems.includes('does not match SHA256SUMS.txt: agent.mjs'), bad.problems.join('; '));
  assert.ok(bad.problems.includes('listed in SHA256SUMS.txt but missing: node/LICENSE'), bad.problems.join('; '));
  assert.ok(bad.problems.includes(`must never be shipped: ${ROOT}/config.json`), bad.problems.join('; '));
  assert.ok(bad.problems.includes('not in SHA256SUMS.txt: config.json'), bad.problems.join('; '));
});

test('package: refuses a Node.js zip unlike the pin, a token in any packaged file, a missing module, a BOM in a launcher, mismatched versions', () => {
  const { zip, runtime } = fakeRuntime();
  const other = fakeRuntime({ exe: Buffer.from('MZ a different node.exe') });
  assert.throws(() => buildPackage({ runtime, runtimeZip: other.zip, source: SOURCE }), /The Node\.js zip does not match packaging\/node-runtime\.json/);
  assert.throws(() => buildPackage({ runtime: { ...other.runtime, files: runtime.files }, runtimeZip: other.zip, source: SOURCE }),
    /node\.exe in the Node\.js zip does not match/, 'the zip matches but the file inside does not');

  const withToken = copyAgent();
  const example = path.join(withToken, 'config.example.json');
  writeFileSync(example, readFileSync(example, 'utf8').replace('PASTE-THE-TOKEN-FROM-SADMS-TALLY-SYNC-SCREEN', `tly_${'ef56'.repeat(10)}`));
  assert.throws(() => buildPackage({ agentDir: withToken, runtime, runtimeZip: zip, source: SOURCE }), /config\.example\.json contains an agent token/);

  const missing = copyAgent();
  rmSync(path.join(missing, 'lib', 'outbox.mjs'));
  assert.throws(() => buildPackage({ agentDir: missing, runtime, runtimeZip: zip, source: SOURCE }), /agent\.mjs imports \.\/lib\/outbox\.mjs/);

  const bom = copyAgent();
  writeFileSync(path.join(bom, 'start-agent.cmd'), `﻿${readFileSync(path.join(bom, 'start-agent.cmd'), 'utf8')}`);
  assert.throws(() => buildPackage({ agentDir: bom, runtime, runtimeZip: zip, source: SOURCE }), /start-agent\.cmd must be plain ASCII/);

  const version = copyAgent();
  writeFileSync(path.join(version, 'package.json'), JSON.stringify({ version: '9.9.9' }));
  assert.throws(() => buildPackage({ agentDir: version, runtime, runtimeZip: zip, source: SOURCE }), /same x\.y\.z in lib\/cycle\.mjs/);

  const pin = readRuntime();
  assert.match(pin.version, /^v\d+\.\d+\.\d+$/);
  assert.equal(pin.platform, 'win-x64');
  assert.ok(pin.url.endsWith(`/${pin.version}/node-${pin.version}-win-x64.zip`), 'the pinned URL is the official zip of that version');
});

test('package: unpacked, the agent runs from its own folder — every module it imports is inside', async () => {
  const { zip, runtime } = fakeRuntime();
  const dir = unpack(buildPackage({ runtime, runtimeZip: zip, source: SOURCE }).zip);
  const agent = path.join(dir, ROOT, 'agent.mjs');
  const { stdout } = await run(process.execPath, [agent, '--version']);
  assert.equal(stdout.trim(), VERSION);
  await assert.rejects(run(process.execPath, [agent, '--check']),
    (e) => e.code === 2 && /Copy config\.example\.json to config\.json/.test(e.stderr), 'no config.json yet: says what to do');
});

const cached = path.join(AGENT_DIR, 'packaging', 'cache', path.posix.basename(new URL(readRuntime().url).pathname));
test('package: with the real pinned Node.js (when already downloaded): node.exe and LICENSE exactly as pinned, verify passes',
  { skip: !existsSync(cached) && 'the pinned Node.js zip is not in packaging/cache yet (npm run package downloads it)' }, () => {
    const runtime = readRuntime();
    const built = buildPackage({ runtime, runtimeZip: readFileSync(cached), source: SOURCE });
    const z = readZip(built.zip);
    assert.equal(sha256(z.extract(`${ROOT}/node/node.exe`)), runtime.files['node.exe'].sha256);
    assert.equal(sha256(z.extract(`${ROOT}/node/LICENSE`)), runtime.files.LICENSE.sha256);
    assert.equal(verifyPackage(built.zip).ok, true);
  });
