import { defineConfig } from 'vitest/config';

export default defineConfig({
  test: {
    globals: true,
    environment: 'node',

    // setup.ts sets the test DATABASE_URL and must run before any module
    // imports the Prisma client.
    setupFiles: ['./test/setup.ts'],
    globalSetup: ['./test/globalSetup.ts'],

    /*
     * Single fork, serial execution.
     *
     * These are integration tests against one real Postgres database that is
     * truncated between tests. Running files in parallel would have them
     * truncating each other's fixtures mid-assertion, producing failures that
     * depend on scheduling and are impossible to reproduce.
     *
     * The suite runs in a few seconds, so determinism is worth far more here
     * than parallelism. Split into per-worker databases if it ever stops
     * being fast enough.
     */
    pool: 'forks',
    poolOptions: { forks: { singleFork: true } },
    fileParallelism: false,

    testTimeout: 20_000,
    hookTimeout: 60_000,

    include: ['test/**/*.test.ts'],

    coverage: {
      provider: 'v8',
      reporter: ['text', 'html'],
      include: ['src/**/*.ts'],
      exclude: ['src/server.ts', 'src/types/**'],
    },
  },
});
