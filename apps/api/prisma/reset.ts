/**
 * Reset to an empty, usable application.
 *
 * Removes every piece of business data — orders, invoices, products, shops,
 * field staff, masters, history — and leaves the minimum an operator needs to
 * sign in and start entering their own: one organisation, one Super Admin, the
 * statutory GST slabs and a set of units.
 *
 * WHY THOSE FOUR SURVIVE
 *
 *   Organisation  Every row in this system is scoped by `tenantId`. With no
 *                 tenant there is nothing for data to belong to.
 *   Super Admin   Without a login there is no way back into the product, and
 *                 no screen from which to create the first user.
 *   GST rates     `Product.taxRateId` is NOT NULL. With no tax rate on file the
 *                 product form cannot be submitted at all, so "empty" would
 *                 mean "unusable".
 *   Units         `Product.unitId` is NOT NULL, for the same reason.
 *
 * Everything optional goes: categories, brands, areas, routes and price lists
 * are nullable on the records that reference them, so an empty system is a
 * working system. Delete the surviving GST rates and units from Masters if you
 * would rather define your own — just create replacements before adding stock.
 *
 * USAGE
 *
 *   npm run db:reset -- --confirm
 *   COMPANY_NAME="Acme Distributors" COMPANY_GSTIN=27AAPFU0939F1ZV \
 *     ADMIN_EMAIL=owner@acme.com npm run db:reset -- --confirm
 *
 * Re-runnable: run it again whenever you want to start over.
 */
import { PrismaClient } from '@prisma/client';
import bcrypt from 'bcryptjs';

const prisma = new PrismaClient();

const env = (key: string, fallback: string) => process.env[key]?.trim() || fallback;

const COMPANY_NAME = env('COMPANY_NAME', 'My Distribution Company');
const COMPANY_SLUG = env('COMPANY_SLUG', 'my-company');
const COMPANY_GSTIN = env('COMPANY_GSTIN', '');
const COMPANY_STATE = env('COMPANY_STATE_CODE', '27');
const ADMIN_NAME = env('ADMIN_NAME', 'Administrator');
const ADMIN_EMAIL = env('ADMIN_EMAIL', 'admin@sfa.test');
const ADMIN_PHONE = env('ADMIN_PHONE', '9000000102');
const ADMIN_PASSWORD = env('ADMIN_PASSWORD', 'Admin@12345');

/**
 * Nothing is deleted without an explicit flag.
 *
 * A destructive script that runs on a bare `npm run` is one stray shell-history
 * arrow away from erasing a live book of orders.
 */
function assertConfirmed(): void {
  const confirmed = process.argv.includes('--confirm') || process.env.RESET_CONFIRM === 'yes';

  if (!confirmed) {
    console.error(
      '\nRefusing to run: this erases every order, invoice, product, shop and user.\n' +
      '\n  npm run db:reset -- --confirm\n',
    );
    process.exit(1);
  }

  // A last guard against pointing this at the wrong database by accident.
  const url = process.env.DATABASE_URL ?? '';
  if (/prod|production|live/i.test(url) && process.env.RESET_ALLOW_PRODUCTION !== 'yes') {
    console.error(
      '\nRefusing to run: DATABASE_URL looks like a production database.\n' +
      'Set RESET_ALLOW_PRODUCTION=yes only if you are certain.\n',
    );
    process.exit(1);
  }
}

/** The GST slabs in force in India. Statutory, not sample data. */
const TAX_RATES = [
  { name: 'Exempt (0%)', rate: 0, isDefault: false },
  { name: 'GST 5%', rate: 5, isDefault: false },
  { name: 'GST 12%', rate: 12, isDefault: false },
  { name: 'GST 18%', rate: 18, isDefault: true },
  { name: 'GST 28%', rate: 28, isDefault: false },
];

const UNITS = [
  { code: 'PCS', name: 'Pieces', decimalPlaces: 0 },
  { code: 'BOX', name: 'Box', decimalPlaces: 0 },
  { code: 'CTN', name: 'Carton', decimalPlaces: 0 },
  { code: 'KG', name: 'Kilogram', decimalPlaces: 3 },
  { code: 'LTR', name: 'Litre', decimalPlaces: 3 },
];

async function main(): Promise<void> {
  assertConfirmed();

  const host = (process.env.DATABASE_URL ?? '').replace(/\/\/[^@]*@/, '//***@');
  console.log(`\nResetting ${host}\n`);

  /*
   * Deleted child-first, in one transaction.
   *
   * Several relations are onDelete: Restrict — a product that has ever been
   * ordered cannot be removed while its order lines exist. Ordering the deletes
   * by dependency avoids relying on cascade behaviour that differs per relation,
   * and the transaction means a failure half way through leaves the book intact
   * rather than partly erased.
   */
  await prisma.$transaction([
    // Order graph
    prisma.orderStatusHistory.deleteMany(),
    prisma.payment.deleteMany(),
    prisma.invoice.deleteMany(),
    prisma.orderItem.deleteMany(),
    prisma.order.deleteMany(),

    // Carts
    prisma.cartItem.deleteMany(),
    prisma.cart.deleteMany(),

    // Ledgers and history
    prisma.stockMovement.deleteMany(),
    prisma.incentiveLedger.deleteMany(),
    prisma.incentiveRule.deleteMany(),
    prisma.target.deleteMany(),
    prisma.notification.deleteMany(),
    prisma.auditLog.deleteMany(),

    // Promotions
    prisma.offerProduct.deleteMany(),
    prisma.offer.deleteMany(),
    prisma.banner.deleteMany(),

    // Catalogue
    prisma.priceListItem.deleteMany(),
    prisma.product.deleteMany(),
    prisma.priceList.deleteMany(),
    prisma.category.deleteMany(),
    prisma.brand.deleteMany(),

    // Network
    prisma.retailerAddress.deleteMany(),
    prisma.retailer.deleteMany(),
    prisma.salesExecutiveRoute.deleteMany(),
    prisma.salesExecutiveArea.deleteMany(),
    prisma.salesExecutive.deleteMany(),
    prisma.route.deleteMany(),
    prisma.area.deleteMany(),

    // Auth. Sessions go too, so anyone signed in on a demo account is ejected
    // rather than left holding a token for a user that no longer exists.
    prisma.refreshToken.deleteMany(),
    prisma.passwordResetToken.deleteMany(),
    prisma.loginAttempt.deleteMany(),
    prisma.user.deleteMany(),

    // Document counters, so the first real order is number 00001.
    prisma.numberSequence.deleteMany(),

    prisma.setting.deleteMany(),
    prisma.tenant.deleteMany(),
  ]);

  console.log('  erased: all orders, invoices, products, shops, staff and history');

  // ---- Rebuild the minimum -------------------------------------------
  const tenant = await prisma.tenant.create({
    data: {
      name: COMPANY_NAME,
      slug: COMPANY_SLUG,
      legalName: COMPANY_NAME,
      // Left blank rather than invented: this GSTIN prints on every tax
      // invoice, and a plausible-looking placeholder is far more dangerous
      // than an obviously missing one.
      gstin: COMPANY_GSTIN || null,
      stateCode: COMPANY_STATE,
      currency: 'INR',
      timezone: 'Asia/Kolkata',
    },
  });

  await prisma.user.create({
    data: {
      tenantId: tenant.id,
      name: ADMIN_NAME,
      email: ADMIN_EMAIL,
      phone: ADMIN_PHONE,
      passwordHash: await bcrypt.hash(ADMIN_PASSWORD, 10),
      role: 'SUPER_ADMIN',
      status: 'ACTIVE',
    },
  });

  await prisma.taxRate.createMany({
    data: TAX_RATES.map((rate) => ({ ...rate, tenantId: tenant.id })),
  });

  await prisma.unit.createMany({
    data: UNITS.map((unit) => ({ ...unit, tenantId: tenant.id })),
  });

  console.log(`  organisation : ${tenant.name}${COMPANY_GSTIN ? ` (${COMPANY_GSTIN})` : ' — GSTIN not set'}`);
  console.log(`  GST rates    : ${TAX_RATES.length} (0, 5, 12, 18, 28%)`);
  console.log(`  units        : ${UNITS.length} (PCS, BOX, CTN, KG, LTR)`);
  console.log('\n  Sign in:');
  console.log(`    ${ADMIN_EMAIL} / ${ADMIN_PASSWORD}`);

  if (!COMPANY_GSTIN) {
    console.log(
      '\n  NOTE: no GSTIN is set for your company. Tax invoices are not valid\n' +
      '        without one. Re-run with COMPANY_GSTIN=... to set it.',
    );
  }

  console.log('\n  Next: Masters -> Categories, Brands, Areas, Routes, then Products,\n' +
    '        then Sales Executives, then Retailers.\n');
}

main()
  .catch((error) => {
    console.error(error);
    process.exit(1);
  })
  .finally(() => prisma.$disconnect());
