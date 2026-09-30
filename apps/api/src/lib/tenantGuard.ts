import { prisma } from '../db/prisma';
import { ValidationError } from './errors';
import { logger } from './logger';

/**
 * Verify that every foreign key in a payload belongs to the caller's tenant.
 *
 * WHY THIS EXISTS
 * ---------------
 * The Prisma extension in db/prisma.ts scopes *queries* to the tenant, and it
 * stamps tenantId onto newly created rows. What it cannot do is inspect the
 * foreign keys inside a create payload: `unitId` is just a valid UUID as far
 * as the database is concerned.
 *
 * So without this check, tenant A could create a product referencing tenant
 * B's unit and GST rate. The row would correctly belong to A, but it would
 * point at B's master data — meaning:
 *
 *   - A's tax rate silently changes whenever B edits theirs
 *   - B cannot delete that unit, because an ON DELETE RESTRICT foreign key
 *     from a tenant B cannot even see now blocks it, with no explanation
 *   - A can infer which ids exist in B by which ones are accepted
 *
 * Every route that accepts a relation id must run its ids through here.
 */

type OwnableModel =
  | 'unit' | 'taxRate' | 'category' | 'brand' | 'area' | 'route'
  | 'priceList' | 'salesExecutive' | 'retailer' | 'product' | 'offer';

export interface TenantReference {
  /** Request field name, so the error can be shown against the right input. */
  field: string;
  model: OwnableModel;
  id: string | null | undefined;
  /** Human label for the message; defaults to a humanised model name. */
  label?: string;
}

/** @throws ValidationError listing every reference that failed. */
export async function assertTenantOwns(
  tenantId: string,
  references: TenantReference[],
): Promise<void> {
  const toCheck = references.filter(
    (reference): reference is TenantReference & { id: string } =>
      typeof reference.id === 'string' && reference.id.length > 0,
  );

  if (toCheck.length === 0) return;

  // One query per distinct reference, issued concurrently — the cost is a
  // handful of primary-key lookups, which is nothing next to the alternative.
  const results = await Promise.all(
    toCheck.map(async (reference) => {
      const delegate = prisma[reference.model] as unknown as {
        findFirst: (args: unknown) => Promise<{ id: string } | null>;
      };

      const found = await delegate.findFirst({
        // tenantId is passed explicitly rather than relying on the extension,
        // so this guard still holds if it is ever called outside a request.
        where: { id: reference.id, tenantId },
        select: { id: true },
      });

      return { reference, ok: found !== null };
    }),
  );

  const failures = results.filter((result) => !result.ok);

  if (failures.length === 0) return;

  logger.warn(
    {
      tenantId,
      fields: failures.map((failure) => failure.reference.field),
    },
    'Rejected payload referencing records outside the tenant',
  );

  const details: Record<string, string[]> = {};

  for (const failure of failures) {
    const label = failure.reference.label ?? humanise(failure.reference.model);
    // Deliberately identical to the message a genuinely missing id produces,
    // so this cannot be used to probe which ids exist in another tenant.
    details[failure.reference.field] = [`The selected ${label} does not exist.`];
  }

  throw new ValidationError(details);
}

function humanise(model: string): string {
  return model.replace(/([A-Z])/g, ' $1').trim().toLowerCase();
}
