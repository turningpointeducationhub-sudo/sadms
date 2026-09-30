import cookieParser from 'cookie-parser';
import cors from 'cors';
import express, { type Express } from 'express';
import helmet from 'helmet';
import { corsOrigins, isProduction } from './config/env';
import { errorHandler, notFoundHandler } from './middleware/error';
import { generalLimiter } from './middleware/rateLimit';
import apiRoutes from './routes';

export function createApp(): Express {
  const app = express();

  // Behind a load balancer or a reverse proxy, req.ip is otherwise always the
  // proxy's address — which would make the login rate limiter useless because
  // every attempt would appear to come from the same client.
  if (isProduction) {
    app.set('trust proxy', 1);
  }

  app.disable('x-powered-by');

  app.use(
    helmet({
      // The API serves JSON, not HTML, so a restrictive CSP costs nothing.
      contentSecurityPolicy: {
        directives: {
          defaultSrc: ["'none'"],
          frameAncestors: ["'none'"],
        },
      },
      crossOriginResourcePolicy: { policy: 'same-site' },
      hsts: isProduction ? { maxAge: 31_536_000, includeSubDomains: true } : false,
    }),
  );

  app.use(
    cors({
      origin(origin, callback) {
        // Same-origin and server-to-server requests send no Origin header.
        if (!origin || corsOrigins.includes(origin)) return callback(null, true);

        // Refuse by omitting the CORS headers rather than throwing. Throwing
        // here surfaces as a 500 and logs a stack trace for every scanner
        // that probes the API; returning false lets the browser block the
        // response itself, which is what actually enforces the policy.
        callback(null, false);
      },
      // Required so the browser will send and store the refresh-token cookie.
      credentials: true,
      methods: ['GET', 'POST', 'PATCH', 'PUT', 'DELETE', 'OPTIONS'],
    }),
  );

  // A body-size cap is a cheap denial-of-service defence: without it a single
  // request can make the process allocate arbitrary memory.
  app.use(express.json({ limit: '1mb' }));
  app.use(express.urlencoded({ extended: true, limit: '1mb' }));
  app.use(cookieParser());

  app.get('/health', (_req, res) => {
    res.json({ status: 'ok', uptime: process.uptime(), timestamp: new Date().toISOString() });
  });

  app.use('/api/v1', generalLimiter, apiRoutes);

  app.use(notFoundHandler);
  app.use(errorHandler);

  return app;
}
