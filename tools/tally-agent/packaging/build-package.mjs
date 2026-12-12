#!/usr/bin/env node
// Builds the office package for the Tally PC: dist/SADMS-Tally-Agent-<version>-win-x64.zip, holding the agent, its
// Windows launchers and the official Node.js runtime (node\node.exe), so nothing else has to be installed there.
//
//   node packaging/build-package.mjs                        build; downloads the pinned Node.js once into packaging/cache/
//   node packaging/build-package.mjs --runtime-zip <file>   use a Node.js zip you already have (it is still checked)
//   node packaging/build-package.mjs --verify <zip>         check a package: every file against its SHA256SUMS.txt
//   --out <dir>       where to write the zip (default: dist)
//   --allow-dirty     build uncommitted changes, for testing only (BUILD-INFO.txt says so)
//
// The Node.js zip must match packaging/node-runtime.json byte for byte (SHA-256), or nothing is built. File times and
// the recorded source come from the last git commit that changed anything packaged, never from the clock, so the same
// source gives the same files (and, with the same zlib, the same zip bytes).
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { existsSync, mkdirSync, readFileSync, readdirSync, renameSync, rmSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { buildZip, readZip } from './zip.mjs';

export const ROOT = 'SADMS-Tally-Agent';
export const AGENT_DIR = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
export const RUNTIME_FILE = path.join(AGENT_DIR, 'packaging', 'node-runtime.json');

/** The agent's own files that are packaged (plus every lib/*.mjs). Nothing else from the folder ever is. */
const TOP_LEVEL = ['README.md', 'agent.mjs', 'check-setup.cmd', 'config.example.json', 'install-autostart.cmd',
  'install-autostart.ps1', 'run-hidden.vbs', 'start-agent.cmd', 'uninstall-autostart.cmd', 'uninstall-autostart.ps1'];
/** Packaging inputs that change what is built, besides the packaged files themselves. */
const BUILD_INPUTS = ['package.json', 'packaging/build-package.mjs', 'packaging/node-runtime.json', 'packaging/zip.mjs'];
/** Windows reads these as plain ASCII, line by line: CRLF line ends, no byte-order mark, no other characters. */
const WINDOWS_SCRIPT = /\.(cmd|ps1|vbs)$/i;
const TOKEN = /tly_[0-9a-f]{40}/;

export const sha256 = (buf) => createHash('sha256').update(buf).digest('hex');

/** Packaged agent files, as paths relative to the agent folder (forward slashes), sorted. */
export function sourceFiles(agentDir = AGENT_DIR) {
  const lib = readdirSync(path.join(agentDir, 'lib')).filter((f) => f.endsWith('.mjs')).map((f) => `lib/${f}`);

  return [...TOP_LEVEL, ...lib].sort();
}

/** Line ends: CRLF for Windows scripts, LF for everything else (as stored in git), whatever the checkout did. */
export function normalizeText(file, buf) {
  const text = buf.toString('utf8');
  if (!Buffer.from(text, 'utf8').equals(buf)) throw new Error(`${file} is not valid UTF-8 text.`);
  const lf = text.replace(/\r\n/g, '\n');
  if (lf.includes('\r')) throw new Error(`${file} has a carriage return that does not end a line.`);
  if (!WINDOWS_SCRIPT.test(file)) return Buffer.from(lf, 'utf8');
  if (/[^\x09\x0a\x20-\x7e]/.test(lf)) {
    throw new Error(`${file} must be plain ASCII (no byte-order mark, accents or symbols): Windows reads it in the local code page.`);
  }

  return Buffer.from(lf.replace(/\n/g, '\r\n'), 'ascii');
}

/** Every relative import in a packaged module must itself be packaged, or the agent would not start. */
function checkImports(files) {
  for (const [file, buf] of files) {
    if (!file.endsWith('.mjs')) continue;
    for (const m of buf.toString('utf8').matchAll(/\b(?:from|import)\s*\(?\s*['"](\.{1,2}\/[^'"]+)['"]/g)) {
      const target = path.posix.normalize(path.posix.join(path.posix.dirname(file), m[1]));
      if (!files.has(target)) throw new Error(`${file} imports ${m[1]}, which would not be in the package.`);
    }
  }
}

/** The pinned runtime description (packaging/node-runtime.json), checked for shape. */
export function readRuntime(file = RUNTIME_FILE) {
  const r = JSON.parse(readFileSync(file, 'utf8'));
  const hex = /^[0-9a-f]{64}$/;
  const ok = r && /^v\d+\.\d+\.\d+$/.test(r.version) && r.platform === 'win-x64' && /^https:\/\/nodejs\.org\/dist\//.test(r.url)
    && hex.test(r.sha256) && Number.isInteger(r.size) && r.files
    && ['node.exe', 'LICENSE'].every((k) => r.files[k] && typeof r.files[k].from === 'string' && hex.test(r.files[k].sha256) && Number.isInteger(r.files[k].size));
  if (!ok) throw new Error(`${file} is incomplete: it needs version, platform "win-x64", a nodejs.org url, sha256, size and files.node.exe / files.LICENSE (from, sha256, size).`);

  return r;
}

/** node.exe and LICENSE from the official zip, after checking the zip and each file against the pin. */
export function extractRuntime(runtime, zipBuf) {
  const got = sha256(zipBuf);
  if (zipBuf.length !== runtime.size || got !== runtime.sha256) {
    throw new Error(`The Node.js zip does not match packaging/node-runtime.json (expected SHA-256 ${runtime.sha256}, got ${got}).`);
  }
  const zip = readZip(zipBuf);
  const out = {};
  for (const [name, spec] of Object.entries(runtime.files)) {
    const data = zip.extract(spec.from);
    if (data.length !== spec.size || sha256(data) !== spec.sha256) {
      throw new Error(`${spec.from} in the Node.js zip does not match packaging/node-runtime.json.`);
    }
    out[name] = data;
  }

  return out;
}

function buildInfo(version, source, runtime) {
  return [
    `SADMS Tally Agent ${version} - package for 64-bit Windows 10 and 11`,
    '',
    `Source     ${source.label}`,
    `Node.js    ${runtime.version}, ${runtime.line ?? 'LTS'}, in the node folder: the official Windows build, taken from`,
    `           ${runtime.url}`,
    `           (SHA-256 ${runtime.sha256}, as listed in Node.js's signed SHASUMS256.txt).`,
    '           Its publisher shows under node\\node.exe > Properties > Digital Signatures: "OpenJS Foundation".',
    'Checksums  SHA256SUMS.txt lists every file here with its SHA-256.',
    '',
    'Not included on purpose: config.json (it holds the agent token and is made on this PC), logs and state.',
    '',
  ].join('\n');
}

/**
 * Builds the package in memory.
 * @param {{agentDir?:string, runtime:object, runtimeZip:Buffer, source:{date:Date,label:string}}} options
 * @returns {{version:string, name:string, zip:Buffer, sha256:string, sums:string, files:string[]}}
 */
export function buildPackage({ agentDir = AGENT_DIR, runtime, runtimeZip, source }) {
  const pkg = JSON.parse(readFileSync(path.join(agentDir, 'package.json'), 'utf8'));
  const version = /export const VERSION = '([^']+)'/.exec(readFileSync(path.join(agentDir, 'lib', 'cycle.mjs'), 'utf8'))?.[1];
  if (!version || version !== pkg.version || !/^\d+\.\d+\.\d+$/.test(version)) {
    throw new Error(`The agent version must be the same x.y.z in lib/cycle.mjs (${version}) and package.json (${pkg.version}).`);
  }

  const files = new Map();
  for (const file of sourceFiles(agentDir)) {
    const data = normalizeText(file, readFileSync(path.join(agentDir, file)));
    if (TOKEN.test(data.toString('utf8'))) throw new Error(`${file} contains an agent token (tly_...). A token must never be packaged.`);
    files.set(file, data);
  }
  checkImports(files);
  const node = extractRuntime(runtime, runtimeZip);
  files.set('node/node.exe', node['node.exe']);
  files.set('node/LICENSE', node.LICENSE);
  files.set('BUILD-INFO.txt', Buffer.from(buildInfo(version, source, runtime), 'utf8'));
  const sums = `${[...files.keys()].sort().map((file) => `${sha256(files.get(file))}  ${file}`).join('\n')}\n`;
  files.set('SHA256SUMS.txt', Buffer.from(sums, 'utf8'));

  const dirs = new Set([`${ROOT}/`]);
  for (const file of files.keys()) {
    const parts = file.split('/');
    for (let i = 1; i < parts.length; i++) dirs.add(`${ROOT}/${parts.slice(0, i).join('/')}/`);
  }
  const zip = buildZip([
    ...[...dirs].map((name) => ({ name, dir: true })),
    ...[...files].map(([file, data]) => ({ name: `${ROOT}/${file}`, data })),
  ], source.date);

  return { version, name: `SADMS-Tally-Agent-${version}-${runtime.platform}.zip`, zip, sha256: sha256(zip), sums, files: [...files.keys()].sort() };
}

/** Checks a package: one top folder, every file listed in SHA256SUMS.txt with the right hash, nothing private inside. */
export function verifyPackage(zipBuf) {
  const zip = readZip(zipBuf);
  const prefix = `${ROOT}/`;
  const problems = [];
  const names = [...zip.entries.keys()];
  for (const name of names) {
    if (!name.startsWith(prefix)) problems.push(`outside ${prefix}: ${name}`);
    if (/^[^/]+\/(config\.json|state\/|logs\/)/i.test(name)) problems.push(`must never be shipped: ${name}`);
  }
  const listed = new Map();
  let sums;
  try {
    sums = zip.extract(`${prefix}SHA256SUMS.txt`).toString('utf8');
  } catch (e) {
    return { ok: false, problems: [...problems, `SHA256SUMS.txt: ${e.message}`], checked: 0, buildInfo: '' };
  }
  for (const line of sums.split('\n').filter(Boolean)) {
    const m = /^([0-9a-f]{64}) {2}(\S.*)$/.exec(line);
    if (m) listed.set(m[2], m[1]);
    else problems.push(`unreadable SHA256SUMS.txt line: ${line}`);
  }
  let checked = 0;
  for (const e of zip.entries.values()) {
    if (e.dir || !e.name.startsWith(prefix) || e.name === `${prefix}SHA256SUMS.txt`) continue;
    const file = e.name.slice(prefix.length);
    const expected = listed.get(file);
    listed.delete(file);
    if (!expected) problems.push(`not in SHA256SUMS.txt: ${file}`);
    else if (sha256(zip.extract(e.name)) !== expected) problems.push(`does not match SHA256SUMS.txt: ${file}`);
    else checked++;
  }
  for (const file of listed.keys()) problems.push(`listed in SHA256SUMS.txt but missing: ${file}`);
  let info = '';
  try {
    info = zip.extract(`${prefix}BUILD-INFO.txt`).toString('utf8');
  } catch {
    problems.push('BUILD-INFO.txt is missing');
  }

  return { ok: problems.length === 0, problems, checked, buildInfo: info };
}

/** The last commit that changed anything packaged; refuses uncommitted changes unless allowDirty. */
export function gitSource(agentDir = AGENT_DIR, { allowDirty = false } = {}) {
  const paths = [...sourceFiles(agentDir), ...BUILD_INPUTS];
  const git = (...args) => execFileSync('git', ['-C', agentDir, ...args], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
  let last;
  try {
    last = git('log', '-1', '--format=%H %ct', '--', ...paths);
  } catch {
    throw new Error('Cannot read the git history of the agent folder. Build from a git checkout of the SADMS repository (with git installed).');
  }
  if (!last) throw new Error('The packaged files are not committed yet: commit them, then build.');
  const dirty = git('status', '--porcelain', '--', ...paths) !== '';
  if (dirty && !allowDirty) {
    throw new Error('The packaged files have uncommitted changes. Commit them first (or add --allow-dirty for a test build).');
  }
  const [commit, seconds] = last.split(' ');
  const date = new Date(Number(seconds) * 1000);
  const when = `${date.toISOString().slice(0, 16).replace('T', ' ')} UTC`;

  return { commit, date, dirty, label: `git commit ${commit} (${when})${dirty ? ' + UNCOMMITTED CHANGES - test build, not for release' : ''}` };
}

async function obtainRuntime(runtime, explicit) {
  if (explicit) return readFileSync(explicit);
  const cacheDir = path.join(AGENT_DIR, 'packaging', 'cache');
  const file = path.join(cacheDir, path.posix.basename(new URL(runtime.url).pathname));
  if (existsSync(file)) {
    const cached = readFileSync(file);
    if (sha256(cached) === runtime.sha256) return cached;
    rmSync(file);
  }
  console.log(`Downloading ${runtime.url} ...`);
  const res = await fetch(runtime.url);
  if (!res.ok) throw new Error(`Downloading ${runtime.url} failed: HTTP ${res.status}.`);
  const buf = Buffer.from(await res.arrayBuffer());
  if (sha256(buf) !== runtime.sha256) {
    throw new Error(`The downloaded ${path.basename(file)} does not match packaging/node-runtime.json (got SHA-256 ${sha256(buf)}).`);
  }
  mkdirSync(cacheDir, { recursive: true });
  writeFileSync(`${file}.tmp`, buf);
  renameSync(`${file}.tmp`, file);

  return buf;
}

function parseArgs(argv) {
  const opts = { out: path.join(AGENT_DIR, 'dist'), allowDirty: false };
  for (let i = 0; i < argv.length; i++) {
    const a = argv[i];
    const value = () => {
      if (i + 1 >= argv.length) throw new Error(`${a} needs a value.`);
      return argv[++i];
    };
    if (a === '--out') opts.out = path.resolve(value());
    else if (a === '--runtime-zip') opts.runtimeZip = path.resolve(value());
    else if (a === '--verify') opts.verify = path.resolve(value());
    else if (a === '--allow-dirty') opts.allowDirty = true;
    else if (a === '--help' || a === '-h') opts.help = true;
    else throw new Error(`Unknown option ${a} (see --help).`);
  }

  return opts;
}

async function main() {
  const opts = parseArgs(process.argv.slice(2));
  if (opts.help) {
    console.log('Usage: node packaging/build-package.mjs [--out <dir>] [--runtime-zip <node-vX-win-x64.zip>] [--allow-dirty]\n'
      + '       node packaging/build-package.mjs --verify <SADMS-Tally-Agent-x.y.z-win-x64.zip>');
    return 0;
  }
  if (opts.verify) {
    let result;
    try {
      result = verifyPackage(readFileSync(opts.verify));
    } catch (e) {
      result = { ok: false, problems: [e.message], buildInfo: '' };
    }
    if (result.buildInfo) console.log(`${result.buildInfo.trim()}\n`);
    if (!result.ok) {
      console.error(`NOT OK: ${path.basename(opts.verify)}\n - ${result.problems.join('\n - ')}`);
      return 1;
    }
    console.log(`OK: ${path.basename(opts.verify)} - ${result.checked} files match SHA256SUMS.txt (zip SHA-256 ${sha256(readFileSync(opts.verify))}).`);
    return 0;
  }

  const runtime = readRuntime();
  const source = gitSource(AGENT_DIR, { allowDirty: opts.allowDirty });
  const result = buildPackage({ runtime, runtimeZip: await obtainRuntime(runtime, opts.runtimeZip), source });
  mkdirSync(opts.out, { recursive: true });
  const target = path.join(opts.out, result.name);
  writeFileSync(`${target}.tmp`, result.zip);
  renameSync(`${target}.tmp`, target);
  writeFileSync(`${target}.sha256`, `${result.sha256}  ${result.name}\n`);
  console.log([
    `SADMS Tally Agent ${result.version}: office package built`,
    `  ${path.relative(process.cwd(), target) || target}  (${(result.zip.length / 1048576).toFixed(1)} MB)`,
    `  SHA-256  ${result.sha256}`,
    `  Source   ${source.label}`,
    `  Node.js  ${runtime.version} ${runtime.platform}, matches packaging/node-runtime.json`,
    `  ${result.files.length} files, each listed with its SHA-256 in SHA256SUMS.txt inside the zip.`,
  ].join('\n'));

  return 0;
}

if (process.argv[1] && pathToFileURL(path.resolve(process.argv[1])).href === import.meta.url) {
  main().then((code) => process.exit(code), (e) => {
    console.error(`Not built: ${e.message}`);
    process.exit(1);
  });
}
