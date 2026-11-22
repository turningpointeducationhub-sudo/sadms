// Console + one log file per day (logs/agent-YYYY-MM-DD.log), old files removed after logRetentionDays.
// The agent token is never written to the log.
import { appendFileSync, mkdirSync, readdirSync, statSync, unlinkSync } from 'node:fs';
import path from 'node:path';

export function createLogger(cfg, { quiet = false } = {}) {
  let ready = false;
  const secret = cfg.agentToken;

  function write(level, message) {
    const now = new Date();
    const stamp = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())} ${pad(now.getHours())}:${pad(now.getMinutes())}:${pad(now.getSeconds())}`;
    const text = String(message).split(secret).join('tly_****');
    const line = `${stamp} ${level.padEnd(5)} ${text}`;
    if (!quiet) (level === 'ERROR' ? console.error : console.log)(line);
    try {
      if (!ready) {
        mkdirSync(cfg.logDir, { recursive: true });
        prune(cfg.logDir, cfg.logRetentionDays);
        ready = true;
      }
      appendFileSync(path.join(cfg.logDir, `agent-${stamp.slice(0, 10)}.log`), `${line}\n`, 'utf8');
    } catch {
      // A full disk or locked file must never stop the sync.
    }
  }

  return {
    info: (m) => write('INFO', m),
    warn: (m) => write('WARN', m),
    error: (m) => write('ERROR', m),
  };
}

function prune(dir, days) {
  const cutoff = Date.now() - days * 86400000;
  for (const name of readdirSync(dir)) {
    if (/^agent-\d{4}-\d{2}-\d{2}\.log$/.test(name)) {
      const file = path.join(dir, name);
      if (statSync(file).mtimeMs < cutoff) unlinkSync(file);
    }
  }
}

function pad(n) {
  return String(n).padStart(2, '0');
}
