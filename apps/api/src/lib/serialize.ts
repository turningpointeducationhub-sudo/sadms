import { Prisma } from '@prisma/client';

/**
 * Converts Prisma values into JSON-safe ones.
 *
 * Prisma returns Decimal instances, which `JSON.stringify` renders as
 * `{"s":1,"e":2,"d":[...]}` — useless to the client. Every response goes
 * through here so a new endpoint cannot forget to convert.
 *
 * Decimal becomes a number rather than a string: our widest column is
 * Decimal(14,2), whose maximum is ~1e12, comfortably inside the 2^53 range
 * where a JS number is exact. Money is still stored and computed as Decimal
 * server-side — this conversion happens only at the response boundary.
 */
export function serialize<T>(value: T): T {
  return convert(value) as T;
}

function convert(value: unknown): unknown {
  if (value === null || value === undefined) return value;

  if (Prisma.Decimal.isDecimal(value)) {
    return (value as Prisma.Decimal).toNumber();
  }

  if (value instanceof Date) {
    return value.toISOString();
  }

  if (Array.isArray(value)) {
    return value.map(convert);
  }

  if (typeof value === 'object') {
    // Leave Buffers and other exotic objects alone.
    if (Buffer.isBuffer(value)) return value;

    const source = value as Record<string, unknown>;
    if (Object.getPrototypeOf(source) !== Object.prototype && Object.getPrototypeOf(source) !== null) {
      return value;
    }

    const result: Record<string, unknown> = {};
    for (const key of Object.keys(source)) {
      result[key] = convert(source[key]);
    }

    return result;
  }

  return value;
}

/** Strip fields that must never reach a client. */
export function omit<T extends Record<string, unknown>, K extends keyof T>(
  source: T,
  keys: readonly K[],
): Omit<T, K> {
  const result = { ...source };
  for (const key of keys) delete result[key];

  return result;
}
