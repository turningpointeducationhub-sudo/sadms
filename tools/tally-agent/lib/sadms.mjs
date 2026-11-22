// The two SADMS calls the agent makes, over HTTPS, with the agent token. The agent sends only its heartbeat and
// TallyPrime's answers — never business data of its own.

export class SadmsError extends Error {
  /** @param {'network'|'auth'|'server'|'client'} kind */
  constructor(kind, message, status = 0) {
    super(message);
    this.kind = kind;
    this.status = status;
  }
}

async function call(cfg, path, body) {
  let res;
  try {
    res = await fetch(`${cfg.sadmsUrl}${path}`, {
      method: 'POST',
      headers: { Authorization: `Bearer ${cfg.agentToken}`, 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify(body),
      signal: AbortSignal.timeout(cfg.sadmsTimeoutSeconds * 1000),
    });
  } catch (e) {
    const reason = e?.cause?.code ?? e?.name ?? 'ERROR';
    throw new SadmsError('network', `Cannot reach SADMS at ${cfg.sadmsUrl} (${reason}). Check the internet connection.`);
  }
  let json = null;
  try {
    json = await res.json();
  } catch {
    json = null;
  }
  if (res.status === 401) {
    throw new SadmsError('auth', json?.error?.message ?? 'SADMS refused the agent token (revoked or wrong).', 401);
  }
  if (!res.ok || json?.success !== true) {
    const message = json?.error?.message ?? `SADMS answered HTTP ${res.status}.`;
    throw new SadmsError(res.status >= 500 || res.status === 0 ? 'server' : 'client', message, res.status);
  }

  return json.data;
}

/** Heartbeat + collect work. */
export function poll(cfg, payload) {
  return call(cfg, '/tally-agent/poll', payload);
}

/** Report TallyPrime's answers. */
export function report(cfg, results) {
  return call(cfg, '/tally-agent/results', { results });
}
