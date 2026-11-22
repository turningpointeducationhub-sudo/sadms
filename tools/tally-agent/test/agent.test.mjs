import assert from 'node:assert/strict';
import { execFile } from 'node:child_process';
import { mkdtempSync, readFileSync, writeFileSync } from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';
import { ConfigError, validateConfig } from '../lib/config.mjs';
import { compareVersions, runCycle } from '../lib/cycle.mjs';
import { Outbox } from '../lib/outbox.mjs';
import { TallyTransportError, decodeTallyResponse, parseCompanies, postToTally, probeTally } from '../lib/tally.mjs';
import { memoryLog, startMockSadms, startMockTally } from './mocks.mjs';

const TOKEN = `tly_${'ab12'.repeat(10)}`;
const AGENT = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'agent.mjs');
const tmp = () => mkdtempSync(path.join(os.tmpdir(), 'tally-agent-'));
const cfgFor = (over = {}) => validateConfig({ agentToken: TOKEN, sadmsUrl: 'http://127.0.0.1:1/api/v1', tallyUrl: 'http://127.0.0.1:1', logDir: tmp(), ...over });
const job = (n, xml = `<ENVELOPE><VOUCHER>${n}</VOUCHER></ENVELOPE>`) => ({ id: `00000000-0000-4000-8000-00000000000${n}`, leaseToken: `lease-${n}`, type: 'SALES_INVOICE', label: `Invoice INV-${n}`, xml });

test('config: defaults applied, URLs trimmed, every problem reported at once', () => {
  const cfg = validateConfig({ agentToken: ` ${TOKEN} `, sadmsUrl: 'https://sadms.shop/api/v1/' }, '/x');
  assert.equal(cfg.agentToken, TOKEN);
  assert.equal(cfg.sadmsUrl, 'https://sadms.shop/api/v1');
  assert.equal(cfg.tallyUrl, 'http://localhost:9000');
  assert.equal(cfg.tallyEncoding, 'utf-8');
  assert.equal(cfg.logDir, path.resolve('/x', 'logs'));
  assert.throws(() => validateConfig({ agentToken: 'PASTE-THE-TOKEN', sadmsUrl: 'http://sadms.shop/api/v1', batchSize: 99 }), (e) =>
    e instanceof ConfigError && /agentToken/.test(e.message) && /https/.test(e.message) && /batchSize/.test(e.message));
  assert.doesNotThrow(() => validateConfig({ agentToken: TOKEN, sadmsUrl: 'http://localhost:8080/api/v1' }), 'plain http allowed for a local test server');
});

test('encodings: UTF-8, UTF-8 BOM, UTF-16LE with and without BOM, UTF-16BE — Devanagari intact', () => {
  const text = '<RESPONSE>साखर ५० किलो <CREATED>1</CREATED></RESPONSE>';
  assert.equal(decodeTallyResponse(Buffer.from(text, 'utf8')), text);
  assert.equal(decodeTallyResponse(Buffer.concat([Buffer.from([0xef, 0xbb, 0xbf]), Buffer.from(text, 'utf8')])), text);
  assert.equal(decodeTallyResponse(Buffer.concat([Buffer.from([0xff, 0xfe]), Buffer.from(text, 'utf16le')])), text);
  assert.equal(decodeTallyResponse(Buffer.from(text, 'utf16le')), text);
  const le = Buffer.from(text, 'utf16le');
  const be = Buffer.alloc(le.length);
  for (let i = 0; i < le.length; i += 2) [be[i], be[i + 1]] = [le[i + 1], le[i]];
  assert.equal(decodeTallyResponse(Buffer.concat([Buffer.from([0xfe, 0xff]), be])), text);
});

test('companies: read from NAME attributes or elements, entities decoded; nothing readable means unknown', () => {
  assert.deepEqual(parseCompanies('<COLLECTION><COMPANY NAME="A &amp; B Traders"/><COMPANY NAME="C Ltd"></COMPANY></COLLECTION>'), ['A & B Traders', 'C Ltd']);
  assert.deepEqual(parseCompanies('<COMPANY><NAME>Only Element</NAME></COMPANY>'), ['Only Element']);
  assert.equal(parseCompanies('<RESPONSE>Unknown Request</RESPONSE>'), null);
});

test('probe: TallyPrime up with its open companies; a closed port is reported, never thrown', async () => {
  const tally = await startMockTally({ companies: ['SAMPLE Company', 'Other Co'] });
  try {
    const probe = await probeTally(cfgFor({ tallyUrl: tally.url }));
    assert.equal(probe.reachable, true);
    assert.equal(probe.banner, 'TallyPrime Server is Running');
    assert.deepEqual(probe.companies, ['SAMPLE Company', 'Other Co']);
  } finally {
    await tally.close();
  }
  const down = await probeTally(cfgFor({ tallyUrl: tally.url }));
  assert.equal(down.reachable, false);
  assert.match(down.error, /not running|ECONNREFUSED/);
});

test('post: UTF-16 mode sends a BOM and the exact text; UTF-16 replies are decoded', async () => {
  const tally = await startMockTally({ utf16Replies: true, onImport: () => '<RESPONSE><CREATED>1</CREATED><LINEERROR>साखर</LINEERROR></RESPONSE>' });
  try {
    const xml = '<ENVELOPE><STOCKITEMNAME>शेंगदाणा तेल</STOCKITEMNAME></ENVELOPE>';
    const res = await postToTally(cfgFor({ tallyUrl: tally.url, tallyEncoding: 'utf-16le' }), xml);
    const sent = tally.imports()[0];
    assert.deepEqual([...sent.raw.subarray(0, 2)], [0xff, 0xfe]);
    assert.equal(sent.text, xml);
    assert.match(sent.contentType, /utf-16/);
    assert.match(res.text, /<LINEERROR>साखर<\/LINEERROR>/);
  } finally {
    await tally.close();
  }
});

test('cycle: each job goes to TallyPrime and each answer back to SADMS, with the heartbeat', async () => {
  const tally = await startMockTally();
  const sadms = await startMockSadms({ token: TOKEN, batches: [[job(1), job(2)]] });
  try {
    const ctx = { cfg: cfgFor({ tallyUrl: tally.url, sadmsUrl: sadms.url }), log: memoryLog(), outbox: new Outbox(path.join(tmp(), 'o.json')), state: {} };
    const result = await runCycle(ctx);
    assert.deepEqual(result, { wait: 1, sent: 2 });
    assert.deepEqual(tally.imports().map((r) => r.text), [job(1).xml, job(2).xml]);
    assert.deepEqual(sadms.reports.flat().map((r) => [r.jobId, r.leaseToken, r.transport]), [[job(1).id, 'lease-1', 'OK'], [job(2).id, 'lease-2', 'OK']]);
    assert.match(sadms.reports[0][0].response, /<CREATED>1<\/CREATED>/);
    assert.equal(sadms.polls[0].tally.reachable, true);
    assert.deepEqual(sadms.polls[0].tally.companies, ['SAMPLE Company']);
    assert.equal(sadms.polls[0].agent.version, '1.0.0');
    assert.ok(ctx.log.lines.some((l) => l.includes('[SYNCED] Invoice INV-1')));
    assert.deepEqual(await runCycle(ctx), { wait: 60, sent: 0 }, 'idle: wait the server poll interval');
  } finally {
    await tally.close();
    await sadms.close();
  }
});

test('cycle: TallyPrime stops answering mid-batch — the rest is handed straight back, then a short wait', async () => {
  const sadms = await startMockSadms({ token: TOKEN, batches: [[job(1), job(2), job(3)]] });
  let calls = 0;
  const fakeTally = {
    probeTally: async () => ({ reachable: true, banner: 'TallyPrime Server is Running', companies: null }),
    postToTally: async () => {
      calls++;
      if (calls > 1) throw new TallyTransportError('TallyPrime is not running (ECONNREFUSED)');
      return { status: 200, text: '<RESPONSE><CREATED>1</CREATED></RESPONSE>' };
    },
  };
  try {
    const ctx = { cfg: cfgFor({ sadmsUrl: sadms.url }), log: memoryLog(), outbox: new Outbox(path.join(tmp(), 'o.json')), state: {}, tally: fakeTally };
    assert.deepEqual(await runCycle(ctx), { wait: 30, sent: 2 });
    assert.equal(calls, 2, 'the third job is not attempted');
    assert.deepEqual(sadms.reports.map((batch) => batch.map((r) => r.transport)), [['OK'], ['ERROR', 'ERROR']]);
    assert.match(sadms.reports[1][1].error, /^Not sent: /);
  } finally {
    await sadms.close();
  }
});

test('cycle: answers SADMS could not take are kept on disk and reported first next round', async () => {
  const tally = await startMockTally();
  const sadms = await startMockSadms({ token: TOKEN, batches: [[job(1)]], failReports: 1 });
  const file = path.join(tmp(), 'state', 'unreported.json');
  try {
    const ctx = { cfg: cfgFor({ tallyUrl: tally.url, sadmsUrl: sadms.url }), log: memoryLog(), outbox: new Outbox(file), state: {} };
    await runCycle(ctx);
    assert.equal(sadms.reports.length, 0);
    assert.equal(JSON.parse(readFileSync(file, 'utf8'))[0].jobId, job(1).id, 'saved to disk');
    assert.equal(new Outbox(file).size, 1, 'survives a restart');
    await runCycle(ctx);
    assert.equal(sadms.reports[0][0].jobId, job(1).id, 'reported on the next round');
    assert.equal(ctx.outbox.size, 0);
  } finally {
    await tally.close();
    await sadms.close();
  }
});

test('cycle: a refused token waits 5 minutes and says what to do; sync switched off sends nothing', async () => {
  const tally = await startMockTally();
  const refused = await startMockSadms({ token: 'tly_other' });
  try {
    const ctx = { cfg: cfgFor({ tallyUrl: tally.url, sadmsUrl: refused.url }), log: memoryLog(), outbox: new Outbox(path.join(tmp(), 'o.json')), state: {} };
    assert.deepEqual(await runCycle(ctx), { wait: 300, sent: 0 });
    assert.ok(ctx.log.lines.some((l) => l.startsWith('ERROR') && l.includes('Create a new token')));
  } finally {
    await refused.close();
  }
  const off = await startMockSadms({ token: TOKEN, enabled: false, message: 'Tally sync is turned off in SADMS.', batches: [[job(1)]] });
  try {
    const ctx = { cfg: cfgFor({ tallyUrl: tally.url, sadmsUrl: off.url }), log: memoryLog(), outbox: new Outbox(path.join(tmp(), 'o.json')), state: {} };
    assert.deepEqual(await runCycle(ctx), { wait: 60, sent: 0 });
    assert.equal(tally.imports().length, 0);
  } finally {
    await off.close();
    await tally.close();
  }
});

test('versions compare numerically', () => {
  assert.equal(compareVersions('1.0.0', '1.0.0'), 0);
  assert.equal(compareVersions('1.2.0', '1.10.0'), -1);
  assert.equal(compareVersions('2.0', '1.9.9'), 1);
});

test('CLI: --check passes against a working setup, --once sends a batch, a bad config exits 2 without a token leak', async () => {
  const run = promisify(execFile);
  const tally = await startMockTally();
  const sadms = await startMockSadms({ token: TOKEN, batches: [[job(1)]] });
  const dir = tmp();
  const config = path.join(dir, 'config.json');
  writeFileSync(config, JSON.stringify({ agentToken: TOKEN, sadmsUrl: sadms.url, tallyUrl: tally.url }));
  try {
    const checked = await run(process.execPath, [AGENT, '--check', '--config', config]);
    assert.match(checked.stdout, /All checks passed/);
    assert.match(checked.stdout, /Company "SAMPLE Company" is open in TallyPrime/);
    assert.equal(sadms.polls[0].checkOnly, true, 'check never collects work');
    await run(process.execPath, [AGENT, '--once', '--config', config]);
    assert.equal(tally.imports().length, 1);
    const logText = readFileSync(path.join(dir, 'logs', (await import('node:fs')).readdirSync(path.join(dir, 'logs'))[0]), 'utf8');
    assert.match(logText, /\[SYNCED\] Invoice INV-1/);
    assert.ok(!logText.includes(TOKEN), 'token never logged');
    writeFileSync(config, JSON.stringify({ agentToken: 'nope', sadmsUrl: sadms.url }));
    await assert.rejects(run(process.execPath, [AGENT, '--once', '--config', config]), (e) => e.code === 2 && /agentToken/.test(e.stderr));
  } finally {
    await tally.close();
    await sadms.close();
  }
});
