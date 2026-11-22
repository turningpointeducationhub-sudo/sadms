// Configuration: config.json next to agent.mjs (or --config <path>). Validated once at start-up so a typo is reported
// in plain words instead of surfacing later as a confusing network error.
import { readFileSync } from 'node:fs';
import path from 'node:path';

export const DEFAULTS = Object.freeze({
  sadmsUrl: 'https://sadms.shop/api/v1',
  tallyUrl: 'http://localhost:9000',
  // How the XML is sent to TallyPrime. UTF-8 suits TallyPrime; switch to utf-16le only if Marathi/Hindi names
  // arrive in Tally as "?" or boxes.
  tallyEncoding: 'utf-8',
  batchSize: 10,
  tallyTimeoutSeconds: 60,
  sadmsTimeoutSeconds: 60,
  logDir: 'logs',
  logRetentionDays: 14,
});

const TOKEN = /^tly_[0-9a-f]{40}$/;

export class ConfigError extends Error {}

/** Merge defaults with a parsed object and validate. Throws ConfigError listing every problem at once. */
export function validateConfig(raw, baseDir = process.cwd()) {
  if (raw === null || typeof raw !== 'object' || Array.isArray(raw)) {
    throw new ConfigError('config.json must contain a JSON object like config.example.json.');
  }
  const cfg = { ...DEFAULTS, ...raw };
  const problems = [];

  let sadms;
  try {
    sadms = new URL(String(cfg.sadmsUrl));
  } catch {
    problems.push('sadmsUrl is not a valid URL (e.g. "https://sadms.shop/api/v1").');
  }
  if (sadms && sadms.protocol !== 'https:' && !isLocal(sadms.hostname)) {
    problems.push('sadmsUrl must start with https:// — the agent token must never travel unencrypted.');
  }
  if (typeof cfg.agentToken !== 'string' || !TOKEN.test(cfg.agentToken.trim())) {
    problems.push('agentToken is missing or wrong. Create one in SADMS: Tally Sync > Agent > Create agent token, and paste it here.');
  }
  let tally;
  try {
    tally = new URL(String(cfg.tallyUrl));
  } catch {
    problems.push('tallyUrl is not a valid URL (e.g. "http://localhost:9000").');
  }
  if (tally && !['http:', 'https:'].includes(tally.protocol)) {
    problems.push('tallyUrl must start with http:// (TallyPrime listens on http://localhost:9000 by default).');
  }
  if (!['utf-8', 'utf-16le'].includes(cfg.tallyEncoding)) {
    problems.push('tallyEncoding must be "utf-8" or "utf-16le".');
  }
  for (const [key, min, max] of [['batchSize', 1, 25], ['tallyTimeoutSeconds', 5, 600], ['sadmsTimeoutSeconds', 5, 600], ['logRetentionDays', 1, 365]]) {
    if (!Number.isInteger(cfg[key]) || cfg[key] < min || cfg[key] > max) {
      problems.push(`${key} must be a whole number from ${min} to ${max}.`);
    }
  }
  if (problems.length > 0) {
    throw new ConfigError(`config.json has ${problems.length} problem(s):\n - ${problems.join('\n - ')}`);
  }

  return {
    ...cfg,
    agentToken: cfg.agentToken.trim(),
    sadmsUrl: String(cfg.sadmsUrl).replace(/\/+$/, ''),
    tallyUrl: String(cfg.tallyUrl).replace(/\/+$/, ''),
    logDir: path.resolve(baseDir, String(cfg.logDir)),
  };
}

export function loadConfig(file) {
  let text;
  try {
    text = readFileSync(file, 'utf8');
  } catch {
    throw new ConfigError(`Cannot read ${file}. Copy config.example.json to config.json and fill in your agent token.`);
  }
  let raw;
  try {
    raw = JSON.parse(text.replace(/^﻿/, ''));
  } catch (e) {
    throw new ConfigError(`${file} is not valid JSON: ${e.message}`);
  }

  return validateConfig(raw, path.dirname(path.resolve(file)));
}

function isLocal(host) {
  return host === 'localhost' || host === '127.0.0.1' || host === '[::1]';
}
