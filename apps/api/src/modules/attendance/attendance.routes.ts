import { Router } from 'express';
import { asyncHandler, ok } from '../../lib/http';
import { authenticate, currentUser } from '../../middleware/auth';
import { ForbiddenError } from '../../lib/errors';
import { prisma } from '../../db/prisma';

const router = Router();

/**
 * POST /attendance/target-assign
 *
 * SUPER_ADMIN assigns a daily target to an employee.
 * Body: { employeeId, date, targetValue, metric?, notes? }
 *
 * Sales executives MUST NOT be able to assign their own targets.
 * Tenant isolation enforced — only employees within the same tenant.
 */
router.post(
  '/target-assign',
  authenticate,
  asyncHandler(async (req, res) => {
    const user = currentUser(req);

    // SUPER_ADMIN only
    if (!['SUPER_ADMIN'].includes(user.role)) {
      throw new ForbiddenError('Only SUPER_ADMIN can assign targets');
    }

    const { employeeId, date, targetValue, metric = 'WEIGHT_KG', notes } = req.body;

    if (!employeeId || !date || !targetValue) {
      throw new ForbiddenError('employeeId, date, and targetValue are required');
    }

    // Check if target already exists for this employee/date
    const existing = await prisma.target.findFirst({
      where: {
        salesExecutiveId: employeeId,
        periodStart: new Date(date),
        periodEnd: new Date(new Date(date).setHours(23, 59, 59)),
      },
    });

    if (existing) {
      throw new ForbiddenError('A target already exists for this employee on this date');
    }

    const target = await prisma.target.create({
      data: {
        tenantId: user.tenantId,
        salesExecutiveId: employeeId,
        period: 'DAILY',
        periodStart: new Date(date),
        periodEnd: new Date(new Date(date).setHours(23, 59, 59)),
        targetValue,
        metric,
        ...(notes && { notes }),
      },
    });

    return ok(res, target);
  }),
);

/**
 * PUT /attendance/target-update
 *
 * SUPER_ADMIN/Admin updates an existing target.
 * Body: { targetId, targetValue?, metric?, notes? }
 *
 * Sales executives MUST NOT be able to update their own targets.
 */
router.put(
  '/target-update',
  authenticate,
  asyncHandler(async (req, res) => {
    const user = currentUser(req);

    if (!['SUPER_ADMIN'].includes(user.role)) {
      throw new ForbiddenError('Only SUPER_ADMIN can update targets');
    }

    const { targetId, targetValue, metric, notes } = req.body;

    if (!targetId) {
      throw new ForbiddenError('targetId is required');
    }

    // Verify ownership/tenant
    const target = await prisma.target.findFirst({
      where: {
        id: targetId,
        tenantId: user.tenantId,
      },
    });

    if (!target) {
      throw new ForbiddenError('Target not found or access denied');
    }

    const updated = await prisma.target.update({
      where: { id: targetId },
      data: {
        ...(targetValue !== undefined && { targetValue }),
        ...(metric && { metric }),
        ...(notes !== undefined && { notes }),
        updatedAt: new Date(),
      },
    });

    return ok(res, updated);
  }),
);

export default router;
