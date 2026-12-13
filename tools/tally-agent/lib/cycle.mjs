// One round of the agent: report anything left over, check TallyPrime, collect work from SADMS, post each job to
// TallyPrime and report each answer straight away (so progress survives a crash or power cut mid-batch).
import os from 'node:os';
import * as sadmsApi from './sadms.mjs';
import * as tallyApi from './tally.mjs';

export const VERSION = '1.0.0';

/**
 * @param {{cfg:object,log:object,outbox:import('./outbox.mjs').Outbox,state:object,sadms?:object,tally?:object,isStopping?:()=>boolean}} ctx
 * @returns {Promise<{wait:number,sent:number}>} seconds to wait before the next round, jobs posted this round
 */
export async function runCycle(ctx) {
  const { cfg, log, outbox, state } = ctx;
  const sadms = ctx.sadms ?? sadmsApi;
  const tally = ctx.tally ?? tallyApi;
  const stopping = ctx.isStopping ?? (() => false);

  // 1. Answers TallyPrime already gave that SADMS has not heard yet.
  while (outbox.size > 0) {
    const batch = outbox.take(100);
    try {
      const data = await sadms.report(cfg, batch);
      outbox.drop(batch.length);
      log.info(`Reported ${batch.length} earlier answer(s) to SADMS.`);
      logOutcomes(log, data?.outcomes ?? [], new Map());
    } catch (e) {
      return { wait: failureWait(ctx, e), sent: 0 };
    }
  }

  // 2. Is TallyPrime up, and which companies are open?
  const probe = await tally.probeTally(cfg);
  note(ctx, 'tally', probe.reachable
    ? `TallyPrime is reachable (${probe.banner || 'running'})${probe.companies ? `; open companies: ${probe.companies.join(', ')}` : ''}.`
    : `TallyPrime is not reachable: ${probe.error}`, probe.reachable ? 'info' : 'warn');

  // 3. Heartbeat + work.
  let data;
  try {
    data = await sadms.poll(cfg, {
      agent: { version: VERSION, hostname: os.hostname(), platform: `${process.platform} ${os.release()}`, node: process.version },
      tally: probe,
      capacity: cfg.batchSize,
    });
  } catch (e) {
    return { wait: failureWait(ctx, e), sent: 0 };
  }
  state.failures = 0;
  if (data.minAgentVersion && compareVersions(VERSION, data.minAgentVersion) < 0) {
    note(ctx, 'version', `This agent is version ${VERSION}; SADMS expects at least ${data.minAgentVersion}. Please update the agent files.`, 'warn');
  }
  const pollSeconds = Math.max(10, Number(data.pollSeconds) || 60);
  if (!data.enabled) {
    note(ctx, 'status', `Waiting: ${data.message ?? 'Tally sync is off in SADMS.'}`, 'warn');

    return { wait: pollSeconds, sent: 0 };
  }
  const jobs = Array.isArray(data.jobs) ? data.jobs : [];
  if (jobs.length === 0) {
    note(ctx, 'status', data.message ? `Waiting: ${data.message}` : `Up to date with SADMS (company "${data.companyName}").`, data.message ? 'warn' : 'info');

    return { wait: data.more ? 2 : pollSeconds, sent: 0 };
  }
  note(ctx, 'status', `Sending to Tally company "${data.companyName}"…`, 'info');

  // 4. Each job to TallyPrime, each answer to SADMS.
  const labels = new Map(jobs.map((j) => [j.id, j.label]));
  let sent = 0;
  for (let i = 0; i < jobs.length; i++) {
    if (stopping()) break;
    const job = jobs[i];
    let result;
    try {
      const res = await tally.postToTally(cfg, job.xml);
      result = { jobId: job.id, leaseToken: job.leaseToken, transport: 'OK', httpStatus: res.status, response: res.text };
    } catch (e) {
      result = { jobId: job.id, leaseToken: job.leaseToken, transport: 'ERROR', error: e.message };
    }
    sent++;
    const batch = [result];
    if (result.transport !== 'OK') {
      // TallyPrime went away: hand the rest back now instead of letting them wait for the hand-out to expire.
      for (const rest of jobs.slice(i + 1)) {
        batch.push({ jobId: rest.id, leaseToken: rest.leaseToken, transport: 'ERROR', error: `Not sent: ${result.error}` });
      }
    }
    await deliver(ctx, sadms, batch, labels);
    if (result.transport !== 'OK') {
      log.warn(`TallyPrime stopped answering (${result.error}). Will try again shortly.`);

      return { wait: 30, sent };
    }
  }

  // Masters just created may have made vouchers ready: ask again straight away.
  return { wait: 1, sent };
}

async function deliver(ctx, sadms, results, labels) {
  try {
    const data = await sadms.report(ctx.cfg, results);
    logOutcomes(ctx.log, data?.outcomes ?? [], labels);
  } catch (e) {
    ctx.outbox.add(results);
    ctx.log.warn(`Could not report ${results.length} answer(s) to SADMS (${e.message}). Saved; will report them on the next round.`);
  }
}

function logOutcomes(log, outcomes, labels) {
  for (const o of outcomes) {
    const label = labels.get(o.jobId) ?? o.jobId;
    const line = `[${o.status}] ${label} — ${o.message}`;
    if (o.status === 'SYNCED') log.info(line);
    else if (o.status === 'FAILED') log.error(`${line} (fix it in Tally or on the SADMS Tally Sync screen, then Retry)`);
    else log.warn(line);
  }
}

/** Back off on SADMS failures: 30 s, 60 s, 2 min, 5 min (cap). A refused token waits 5 minutes. */
function failureWait(ctx, e) {
  ctx.state.failures = (ctx.state.failures ?? 0) + 1;
  if (e?.kind === 'auth') {
    note(ctx, 'sadms', `SADMS refused the agent token: ${e.message} Create a new token on the Tally Sync screen and put it in config.json.`, 'error');

    return 300;
  }
  note(ctx, 'sadms', `${e?.message ?? e}`, 'warn');

  return Math.min(300, 30 * 2 ** Math.min(ctx.state.failures - 1, 4));
}

/** Log a status line only when it changes, so an idle agent does not fill the log. */
function note(ctx, key, message, level) {
  ctx.state.notes ??= {};
  if (ctx.state.notes[key] === message) return;
  ctx.state.notes[key] = message;
  ctx.log[level](message);
}

export function compareVersions(a, b) {
  const pa = String(a).split('.').map((n) => parseInt(n, 10) || 0);
  const pb = String(b).split('.').map((n) => parseInt(n, 10) || 0);
  for (let i = 0; i < Math.max(pa.length, pb.length); i++) {
    if ((pa[i] ?? 0) !== (pb[i] ?? 0)) return (pa[i] ?? 0) < (pb[i] ?? 0) ? -1 : 1;
  }

  return 0;
}
