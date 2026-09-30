import pino from 'pino';
import { env, isDevelopment, isTest } from '../config/env';

/**
 * Structured logging.
 *
 * `redact` is the important part: request logging would otherwise write
 * Authorization headers, cookies and password fields straight into the log
 * file, turning it into a credential store.
 */
export const logger = pino({
  // Silent under test: the suite deliberately triggers auth failures and
  // rejected payloads, and their log lines drown the actual test results.
  level: isTest ? 'silent' : isDevelopment ? 'debug' : 'info',
  redact: {
    paths: [
      'req.headers.authorization',
      'req.headers.cookie',
      'req.body.password',
      'req.body.currentPassword',
      'req.body.newPassword',
      'req.body.passwordConfirmation',
      'res.headers["set-cookie"]',
      '*.passwordHash',
      '*.tokenHash',
    ],
    censor: '[redacted]',
  },
  ...(isDevelopment
    ? {
        transport: {
          target: 'pino-pretty',
          options: {
            colorize: true,
            translateTime: 'HH:MM:ss',
            ignore: 'pid,hostname',
          },
        },
      }
    : {}),
  base: { env: env.NODE_ENV },
});

/** Partially masks a sensitive value for logs: "ad****om". */
export function redact(value: string | null | undefined): string {
  if (!value) return '';
  if (value.length <= 4) return '*'.repeat(value.length);

  return `${value.slice(0, 2)}${'*'.repeat(value.length - 4)}${value.slice(-2)}`;
}
