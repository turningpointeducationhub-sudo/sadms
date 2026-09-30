/**
 * Per-file test setup.
 *
 * The environment assignments MUST come before any import that pulls in
 * src/config/env.ts. dotenv does not overwrite variables that are already set,
 * so setting them here wins over apps/api/.env and keeps the suite pointed at
 * the test database — a suite that silently truncates the development database
 * is a very expensive mistake to make once.
 */
process.env.NODE_ENV = 'test';
process.env.DATABASE_URL =
  'postgresql://sfa:sfa_dev_password@localhost:5433/sfa_oms_test?schema=public';
process.env.JWT_ACCESS_SECRET = 'test_access_secret_at_least_32_characters_long';
process.env.JWT_REFRESH_SECRET = 'test_refresh_secret_at_least_32_characters_long';
process.env.JWT_ACCESS_EXPIRES_IN = '15m';
process.env.JWT_REFRESH_EXPIRES_IN = '30d';
// The lowest cost the config allows: hashing dominates the runtime of any
// auth test, and the cost factor is not what these tests are checking.
process.env.BCRYPT_ROUNDS = '10';
process.env.LOGIN_MAX_ATTEMPTS = '5';
process.env.LOGIN_WINDOW_MINUTES = '15';
process.env.CORS_ORIGIN = 'http://localhost:5173';

import { afterAll, beforeEach } from 'vitest';

// Imported after the environment is set, never before.
const { prisma } = await import('../src/db/prisma');

/**
 * Refuse to run against anything that is not the test database.
 *
 * This is not paranoia — it already happened. Running `vitest` from the
 * monorepo root skips apps/api/vitest.config.ts entirely, so this setup file
 * never executes, dotenv loads the DEVELOPMENT .env, and the suite writes into
 * the working database. That run polluted dev with 62 throwaway tenants; had
 * the truncation below also run, it would have destroyed the seed data
 * instead.
 *
 * The assertion is inside the beforeEach as well as here, so a config that
 * loads this file but is later pointed elsewhere still cannot wipe real data.
 */
function assertTestDatabase(): void {
  const url = process.env.DATABASE_URL ?? '';

  if (!/\/sfa_oms_test(\?|$)/.test(url)) {
    throw new Error(
      'Refusing to run tests: DATABASE_URL does not point at sfa_oms_test.\n' +
        `  Got: ${url.replace(/:\/\/[^@]*@/, '://***@')}\n` +
        '  Run the suite from apps/api (npm test) so vitest.config.ts is loaded.',
    );
  }
}

assertTestDatabase();

/** Tables cleared between tests, ordered so dependants go first. */
const TABLES = [
  'audit_logs', 'notifications', 'stock_movements', 'incentive_ledger',
  'incentive_rules', 'targets', 'order_status_history', 'order_items',
  'payments', 'invoices', 'orders', 'cart_items', 'carts',
  'offer_products', 'offers', 'banners', 'price_list_items', 'price_lists',
  'retailer_addresses', 'retailers', 'sales_executive_routes',
  'sales_executive_areas', 'sales_executives', 'products', 'tax_rates',
  'units', 'brands', 'categories', 'routes', 'areas',
  'password_reset_tokens', 'refresh_tokens', 'login_attempts',
  'number_sequences', 'settings', 'users', 'tenants',
];

/**
 * Wipe between tests.
 *
 * TRUNCATE needs ACCESS EXCLUSIVE on every table at once, so it queues behind
 * any transaction still touching one of them. The concurrency suite
 * deliberately creates lock contention, and a transaction that is still
 * rolling back when the next test starts made TRUNCATE wait — with no lock
 * timeout, it waited out the entire 20-second test budget and failed a test
 * that had done nothing wrong. The symptom moved from file to file run to run,
 * because the victim is simply whichever test happens to be next.
 *
 * Two changes make it deterministic: bound the wait, and retry. A lock held by
 * a finishing transaction clears in milliseconds, so one short retry is enough;
 * anything that survives several is a genuine leak and should say so loudly
 * rather than masquerade as a slow test.
 */
async function truncateAll(attempt = 1): Promise<void> {
  const statement =
    `TRUNCATE TABLE ${TABLES.map((table) => `"${table}"`).join(', ')} RESTART IDENTITY CASCADE`;

  try {
    // SET LOCAL needs a transaction to be local to.
    await prisma.$transaction([
      prisma.$executeRawUnsafe(`SET LOCAL lock_timeout = '2s'`),
      prisma.$executeRawUnsafe(statement),
    ]);
  } catch (error) {
    const lockTimeout = /55P03|lock timeout|canceling statement/i.test(String(error));

    if (lockTimeout && attempt < 5) {
      await new Promise((resolve) => setTimeout(resolve, 150 * attempt));

      return truncateAll(attempt + 1);
    }

    if (lockTimeout) {
      throw new Error(
        'Could not truncate between tests: a transaction is still holding table locks after ' +
        '5 attempts. Something is leaking an open transaction — look for a request that is ' +
        'not awaited, or a $transaction whose rejection is never handled.',
      );
    }

    throw error;
  }
}

beforeEach(async () => {
  // Re-checked before every destructive statement, not just at import.
  assertTestDatabase();

  await truncateAll();
});

afterAll(async () => {
  await prisma.$disconnect();
});
