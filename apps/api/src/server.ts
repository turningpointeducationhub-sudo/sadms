import { createApp } from './app';
import { env } from './config/env';
import { connectDatabase, disconnectDatabase } from './db/prisma';
import { startHeartbeat } from './lib/events';
import { logger } from './lib/logger';

async function bootstrap(): Promise<void> {
  await connectDatabase();

  const app = createApp();
  const server = app.listen(env.PORT, () => {
    logger.info(`API listening on http://localhost:${env.PORT} (${env.NODE_ENV})`);
  });

  const heartbeat = startHeartbeat();

  /**
   * Graceful shutdown.
   *
   * Stop accepting new connections, let in-flight requests finish, then close
   * the database pool. Killing the process outright would abort a request
   * mid-transaction — which, for an order being placed, means a half-written
   * order in the database.
   */
  const shutdown = async (signal: string): Promise<void> => {
    logger.info(`${signal} received, shutting down gracefully`);

    clearInterval(heartbeat);

    const forceExit = setTimeout(() => {
      logger.error('Shutdown timed out after 15s; forcing exit');
      process.exit(1);
    }, 15_000);
    forceExit.unref();

    server.close(async () => {
      try {
        await disconnectDatabase();
        clearTimeout(forceExit);
        logger.info('Shutdown complete');
        process.exit(0);
      } catch (error) {
        logger.error({ err: error }, 'Error during shutdown');
        process.exit(1);
      }
    });
  };

  process.on('SIGTERM', () => void shutdown('SIGTERM'));
  process.on('SIGINT', () => void shutdown('SIGINT'));

  // An unhandled rejection leaves the process in an unknown state. Log it and
  // exit so the supervisor restarts cleanly rather than serving from a
  // corrupted one.
  process.on('unhandledRejection', (reason) => {
    logger.fatal({ err: reason }, 'Unhandled promise rejection');
    void shutdown('unhandledRejection');
  });

  process.on('uncaughtException', (error) => {
    logger.fatal({ err: error }, 'Uncaught exception');
    process.exit(1);
  });
}

bootstrap().catch((error) => {
  logger.fatal({ err: error }, 'Failed to start server');
  process.exit(1);
});
