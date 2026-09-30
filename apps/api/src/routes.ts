import { randomUUID } from 'node:crypto';
import { Router } from 'express';
import { subscribe } from './lib/events';
import { asyncHandler, ok } from './lib/http';
import { authenticate, blockIfPasswordChangeRequired, currentUser } from './middleware/auth';
import authRoutes from './modules/auth/auth.routes';
import dashboardRoutes from './modules/dashboard/dashboard.routes';
import documentsRoutes from './modules/documents/documents.routes';
import filesRoutes, { publicFileRoutes } from './modules/files/files.routes';
import incentivesRoutes from './modules/incentives/incentives.routes';
import mastersRoutes from './modules/masters/masters.routes';
import ordersRoutes from './modules/orders/orders.routes';
import productsRoutes from './modules/products/products.routes';
import reportsRoutes from './modules/reports/reports.routes';
import retailersRoutes from './modules/retailers/retailers.routes';
import salesExecutivesRoutes from './modules/sales-executives/salesExecutives.routes';
import attendanceRoutes from './modules/attendance/attendance.routes';

/**
 * The complete API surface, and the authentication applied to each part of it.
 *
 * Keeping this in one file is deliberate: "is anything unprotected?" should be
 * answerable by reading a single screen rather than auditing every controller.
 */
const router = Router();

// ---- Public -----------------------------------------------------------
router.use('/auth', authRoutes);

/*
 * Image delivery, deliberately public.
 *
 * A product photograph is rendered with <img src>, and a browser will not
 * attach an Authorization header to that request. The unguessable UUID in the
 * path is what protects the file — see lib/storage.ts. Mounted above
 * `authenticate` because everything below it demands a token.
 */
router.use('/files', publicFileRoutes);

// ---- Everything below requires a valid access token --------------------
router.use(authenticate);
router.use(blockIfPasswordChangeRequired);

router.use('/dashboard', dashboardRoutes);
// Mounted at the root so the URLs read /documents/orders/:id/invoice.pdf
router.use('/documents', documentsRoutes);
router.use('/orders', ordersRoutes);
router.use('/reports', reportsRoutes);
router.use('/incentives', incentivesRoutes);
router.use('/files', filesRoutes);
router.use('/products', productsRoutes);
router.use('/retailers', retailersRoutes);
router.use('/sales-executives', salesExecutivesRoutes);
router.use('/attendance', attendanceRoutes);
router.use('/masters', mastersRoutes);

/**
 * GET /events — Server-Sent Events stream.
 *
 * Held open for the life of the tab. The response must not be compressed or
 * buffered, or the browser will not see an event until the buffer happens to
 * flush, which defeats the entire point.
 */
router.get('/events', (req, res) => {
  const user = currentUser(req);

  res.writeHead(200, {
    'Content-Type': 'text/event-stream',
    'Cache-Control': 'no-cache, no-transform',
    Connection: 'keep-alive',
    // Tells nginx not to buffer this response.
    'X-Accel-Buffering': 'no',
  });

  res.write(`event: connected\ndata: ${JSON.stringify({ userId: user.id })}\n\n`);

  const unsubscribe = subscribe({
    id: randomUUID(),
    tenantId: user.tenantId,
    userId: user.id,
    role: user.role,
    res,
  });

  req.on('close', unsubscribe);
});

/** Notifications backing the bell icon. */
router.get(
  '/notifications',
  asyncHandler(async (req, res) => {
    const { prisma } = await import('./db/prisma');
    const user = currentUser(req);

    const [items, unreadCount] = await Promise.all([
      prisma.notification.findMany({
        where: { userId: user.id },
        orderBy: { createdAt: 'desc' },
        take: 30,
      }),
      prisma.notification.count({ where: { userId: user.id, readAt: null } }),
    ]);

    return ok(res, { items, unreadCount });
  }),
);

router.post(
  '/notifications/read',
  asyncHandler(async (req, res) => {
    const { prisma } = await import('./db/prisma');
    const user = currentUser(req);

    await prisma.notification.updateMany({
      where: { userId: user.id, readAt: null },
      data: { readAt: new Date() },
    });

    return ok(res, { message: 'All notifications marked as read.' });
  }),
);

export default router;
