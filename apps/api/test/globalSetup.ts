import { execSync } from 'node:child_process';

const TEST_DATABASE_URL =
  'postgresql://sfa:sfa_dev_password@localhost:5433/sfa_oms_test?schema=public';

/**
 * Runs once for the whole suite.
 *
 * Pushes the current Prisma schema into the test database, so the tests always
 * run against the schema in the working tree rather than whatever happened to
 * be there from a previous run. A stale test schema produces failures that
 * look like application bugs and waste an afternoon.
 */
export default function setup(): void {
  execSync('npx prisma db push --skip-generate --accept-data-loss', {
    env: { ...process.env, DATABASE_URL: TEST_DATABASE_URL },
    stdio: 'pipe',
  });
}
