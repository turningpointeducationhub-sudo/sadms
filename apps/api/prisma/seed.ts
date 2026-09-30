/**
 * Seed data.
 *
 * Runs OUTSIDE any tenant context, so the Prisma extension does not scope its
 * queries — that is intentional and is why the tenantId is passed explicitly
 * everywhere below.
 *
 * Produces a realistic Indian FMCG distribution book: one tenant, three roles,
 * a priced and taxed catalogue, retailers spread across beats, and ~8 weeks of
 * historical orders so the dashboards, charts and target engine have something
 * true to display rather than empty states.
 */
import { PrismaClient, type OrderStatus, type Prisma } from '@prisma/client';
import bcrypt from 'bcryptjs';

const prisma = new PrismaClient();

const DEMO_PASSWORD = 'Admin@12345';
const TENANT_SLUG = 'hitesh-distributors';

/** Deterministic pseudo-random, so re-seeding produces the same book. */
let seedState = 42;
function random(): number {
  seedState = (seedState * 1103515245 + 12345) & 0x7fffffff;

  return seedState / 0x7fffffff;
}

function pick<T>(items: T[]): T {
  return items[Math.floor(random() * items.length)]!;
}

function randomInt(min: number, max: number): number {
  return Math.floor(random() * (max - min + 1)) + min;
}

function round(value: number, dp = 2): number {
  return Number(value.toFixed(dp));
}

async function main(): Promise<void> {
  console.log('Seeding…');

  const passwordHash = await bcrypt.hash(DEMO_PASSWORD, 10);

  // ===================================================================
  // Tenant
  // ===================================================================
  /*
   * Demo data owns the database — one tenant, not two.
   *
   * `db:reset` creates its own organisation, and seeding afterwards used to add
   * a second one alongside it. Because an email is only unique *within* a
   * tenant, both then held an `admin@sfa.test`, and signing in resolved to
   * whichever the database returned first — usually the empty one. The seed
   * reported 681 orders and every screen showed zero.
   *
   * Removing other tenants first makes seed and reset mutually exclusive:
   * whichever you ran last is what you get.
   */
  const strays = await prisma.tenant.findMany({
    where: { slug: { not: TENANT_SLUG } },
    select: { id: true, name: true },
  });

  if (strays.length > 0) {
    await prisma.tenant.deleteMany({ where: { id: { in: strays.map((t) => t.id) } } });
    console.log(`  removed ${strays.length} other organisation(s): ${strays.map((t) => t.name).join(', ')}`);
  }

  const tenant = await prisma.tenant.upsert({
    where: { slug: TENANT_SLUG },
    update: {},
    create: {
      name: 'Hitesh Distributors',
      slug: TENANT_SLUG,
      legalName: 'Hitesh Distributors Pvt Ltd',
      gstin: '27AAPFU0939F1ZV',
      pan: 'AAPFU0939F',
      stateCode: '27',
      email: 'accounts@hiteshdistributors.example',
      phone: '9820011000',
      addressLine1: 'Plot 14, MIDC Industrial Area',
      city: 'Pune',
      pincode: '411019',
    },
  });

  const tenantId = tenant.id;
  console.log(`  tenant: ${tenant.name}`);

  // Idempotency: wipe transactional data so re-running gives a clean book
  // rather than doubling every order.
  await prisma.$transaction([
    prisma.orderStatusHistory.deleteMany({ where: { order: { tenantId } } }),
    prisma.orderItem.deleteMany({ where: { order: { tenantId } } }),
    prisma.invoice.deleteMany({ where: { tenantId } }),
    prisma.order.deleteMany({ where: { tenantId } }),
    prisma.stockMovement.deleteMany({ where: { tenantId } }),
    prisma.target.deleteMany({ where: { tenantId } }),
    prisma.notification.deleteMany({ where: { tenantId } }),
    // IncentiveRule has no unique key on (tenantId, name), so `skipDuplicates`
    // cannot dedupe it — without this, every re-seed doubles the scheme book
    // and every incentive silently pays twice.
    prisma.incentiveRule.deleteMany({ where: { tenantId } }),
  ]);

  // ===================================================================
  // Units, tax rates, categories, brands
  // ===================================================================
  const unitData = [
    { code: 'PCS', name: 'Pieces', decimalPlaces: 0 },
    { code: 'BOX', name: 'Box', decimalPlaces: 0 },
    { code: 'CTN', name: 'Carton', decimalPlaces: 0 },
    { code: 'KG', name: 'Kilogram', decimalPlaces: 3 },
    { code: 'LTR', name: 'Litre', decimalPlaces: 3 },
  ];

  const units: Record<string, string> = {};
  for (const unit of unitData) {
    const record = await prisma.unit.upsert({
      where: { tenantId_code: { tenantId, code: unit.code } },
      update: {},
      create: { ...unit, tenantId },
    });
    units[unit.code] = record.id;
  }

  const taxRateData = [
    { name: 'Exempt (0%)', rate: 0, isDefault: false },
    { name: 'GST 5%', rate: 5, isDefault: false },
    { name: 'GST 12%', rate: 12, isDefault: false },
    { name: 'GST 18%', rate: 18, isDefault: true },
    { name: 'GST 28%', rate: 28, isDefault: false },
  ];

  const taxRates: Record<number, string> = {};
  for (const tax of taxRateData) {
    const record = await prisma.taxRate.upsert({
      where: { tenantId_rate: { tenantId, rate: tax.rate } },
      update: {},
      create: { ...tax, tenantId },
    });
    taxRates[tax.rate] = record.id;
  }

  const categoryData = [
    { code: 'BEV', name: 'Beverages', sortOrder: 10 },
    { code: 'SNCK', name: 'Snacks & Namkeen', sortOrder: 20 },
    { code: 'BISC', name: 'Biscuits & Cookies', sortOrder: 30 },
    { code: 'CONF', name: 'Confectionery', sortOrder: 40 },
    { code: 'DAIR', name: 'Dairy Products', sortOrder: 50 },
    { code: 'STPL', name: 'Staples & Grains', sortOrder: 60 },
    { code: 'PCARE', name: 'Personal Care', sortOrder: 70 },
    { code: 'HCARE', name: 'Home Care', sortOrder: 80 },
  ];

  const categories: Record<string, string> = {};
  for (const category of categoryData) {
    const record = await prisma.category.upsert({
      where: { tenantId_code: { tenantId, code: category.code } },
      update: {},
      create: { ...category, tenantId },
    });
    categories[category.code] = record.id;
  }

  const brandData = [
    { code: 'PARLE', name: 'Parle', company: 'Parle Products Pvt Ltd' },
    { code: 'BRIT', name: 'Britannia', company: 'Britannia Industries Ltd' },
    { code: 'AMUL', name: 'Amul', company: 'Gujarat Co-operative Milk Marketing Federation' },
    { code: 'TATA', name: 'Tata Consumer', company: 'Tata Consumer Products Ltd' },
    { code: 'HUL', name: 'Hindustan Unilever', company: 'Hindustan Unilever Ltd' },
    { code: 'NESTLE', name: 'Nestle', company: 'Nestle India Ltd' },
    { code: 'HALDI', name: 'Haldiram', company: 'Haldiram Foods International' },
  ];

  const brands: Record<string, string> = {};
  for (const brand of brandData) {
    const record = await prisma.brand.upsert({
      where: { tenantId_code: { tenantId, code: brand.code } },
      update: {},
      create: { ...brand, tenantId },
    });
    brands[brand.code] = record.id;
  }

  console.log(`  masters: ${unitData.length} units, ${taxRateData.length} GST rates, ${categoryData.length} categories, ${brandData.length} brands`);

  // ===================================================================
  // Price lists
  // ===================================================================
  const standardPriceList = await prisma.priceList.upsert({
    where: { tenantId_code: { tenantId, code: 'STD' } },
    update: {},
    create: { tenantId, code: 'STD', name: 'Standard Retail', isDefault: true },
  });

  await prisma.priceList.upsert({
    where: { tenantId_code: { tenantId, code: 'WHL' } },
    update: {},
    create: { tenantId, code: 'WHL', name: 'Wholesale' },
  });

  // ===================================================================
  // Areas & routes
  // ===================================================================
  const areaData = [
    { code: 'PUN-C', name: 'Pune City', city: 'Pune' },
    { code: 'PUN-R', name: 'Pune Rural', city: 'Pune' },
    { code: 'MUM-S', name: 'Mumbai Suburban', city: 'Mumbai' },
    { code: 'NAS', name: 'Nashik', city: 'Nashik' },
  ];

  const areas: Record<string, string> = {};
  for (const area of areaData) {
    const record = await prisma.area.upsert({
      where: { tenantId_code: { tenantId, code: area.code } },
      update: {},
      create: { ...area, tenantId, stateCode: '27' },
    });
    areas[area.code] = record.id;
  }

  const routeData = [
    { code: 'BT-KOTH', name: 'Kothrud Beat', area: 'PUN-C', visitDay: 1 },
    { code: 'BT-DECC', name: 'Deccan Beat', area: 'PUN-C', visitDay: 2 },
    { code: 'BT-HADA', name: 'Hadapsar Beat', area: 'PUN-C', visitDay: 3 },
    { code: 'BT-WAKD', name: 'Wakad Beat', area: 'PUN-C', visitDay: 4 },
    { code: 'BT-CHAK', name: 'Chakan Beat', area: 'PUN-R', visitDay: 5 },
    { code: 'BT-ANDH', name: 'Andheri Beat', area: 'MUM-S', visitDay: 1 },
    { code: 'BT-BORI', name: 'Borivali Beat', area: 'MUM-S', visitDay: 3 },
    { code: 'BT-NASH', name: 'Nashik Road Beat', area: 'NAS', visitDay: 6 },
  ];

  const routes: Record<string, string> = {};
  for (const route of routeData) {
    const record = await prisma.route.upsert({
      where: { tenantId_code: { tenantId, code: route.code } },
      update: {},
      create: {
        tenantId,
        areaId: areas[route.area]!,
        code: route.code,
        name: route.name,
        visitDay: route.visitDay,
      },
    });
    routes[route.code] = record.id;
  }

  console.log(`  field: ${areaData.length} areas, ${routeData.length} beats`);

  // ===================================================================
  // Users
  // ===================================================================
  const admin = await prisma.user.upsert({
    where: { tenantId_email: { tenantId, email: 'admin@sfa.test' } },
    update: {},
    create: {
      tenantId,
      name: 'System Administrator',
      email: 'admin@sfa.test',
      phone: '9820011001',
      passwordHash,
      role: 'SUPER_ADMIN',
      status: 'ACTIVE',
    },
  });

  const executiveData = [
    { code: 'EMP001', name: 'Sunil Deshmukh', email: 'sunil@sfa.test', phone: '9000000103', area: 'PUN-C', routes: ['BT-KOTH', 'BT-DECC'] },
    { code: 'EMP002', name: 'Priya Nair', email: 'priya@sfa.test', phone: '9820011004', area: 'PUN-C', routes: ['BT-HADA', 'BT-WAKD'] },
    { code: 'EMP003', name: 'Amit Shinde', email: 'amit@sfa.test', phone: '9820011005', area: 'PUN-R', routes: ['BT-CHAK'] },
    { code: 'EMP004', name: 'Farah Sheikh', email: 'farah@sfa.test', phone: '9820011006', area: 'MUM-S', routes: ['BT-ANDH', 'BT-BORI'] },
    { code: 'EMP005', name: 'Vikram Patil', email: 'vikram@sfa.test', phone: '9820011007', area: 'NAS', routes: ['BT-NASH'] },
  ];

  const executives: Array<{ id: string; code: string; name: string; routes: string[] }> = [];

  for (const item of executiveData) {
    const user = await prisma.user.upsert({
      where: { tenantId_email: { tenantId, email: item.email } },
      update: {},
      create: {
        tenantId,
        name: item.name,
        email: item.email,
        phone: item.phone,
        passwordHash,
        role: 'SALES_EXECUTIVE',
        status: 'ACTIVE',
      },
    });

    const executive = await prisma.salesExecutive.upsert({
      where: { tenantId_employeeCode: { tenantId, employeeCode: item.code } },
      update: {},
      create: {
        tenantId,
        userId: user.id,
        employeeCode: item.code,
        designation: 'Sales Executive',
        joiningDate: new Date('2025-01-10'),
      },
    });

    await prisma.salesExecutiveArea.upsert({
      where: { salesExecutiveId_areaId: { salesExecutiveId: executive.id, areaId: areas[item.area]! } },
      update: {},
      create: { salesExecutiveId: executive.id, areaId: areas[item.area]! },
    });

    for (const routeCode of item.routes) {
      await prisma.salesExecutiveRoute.upsert({
        where: { salesExecutiveId_routeId: { salesExecutiveId: executive.id, routeId: routes[routeCode]! } },
        update: {},
        create: { salesExecutiveId: executive.id, routeId: routes[routeCode]! },
      });
    }

    executives.push({ id: executive.id, code: item.code, name: item.name, routes: item.routes });
  }

  console.log(`  users: 1 admin, ${executives.length} sales executives`);

  // ===================================================================
  // Products
  // ===================================================================
  // [sku, name, category, brand, hsn, gst, unit, weightKg, purchase, ptd, ptr, mrp]
  const productData: Array<[string, string, string, string, string, number, string, number, number, number, number, number]> = [
    ['BEV-0001', 'Tata Tea Gold 250g', 'BEV', 'TATA', '09024020', 5, 'PCS', 0.25, 148, 156, 164, 190],
    ['BEV-0002', 'Nescafe Classic 50g', 'BEV', 'NESTLE', '21011110', 18, 'PCS', 0.05, 142, 150, 158, 180],
    ['BEV-0003', 'Amul Kool Kesar 180ml', 'BEV', 'AMUL', '22029930', 12, 'PCS', 0.18, 18, 19.5, 21, 25],
    ['BISC-0001', 'Parle-G Gold 1kg', 'BISC', 'PARLE', '19053100', 18, 'PCS', 1.0, 92, 97, 102, 120],
    ['BISC-0002', 'Britannia Good Day 200g', 'BISC', 'BRIT', '19053100', 18, 'PCS', 0.2, 32, 34, 36, 45],
    ['BISC-0003', 'Britannia Marie Gold 250g', 'BISC', 'BRIT', '19053100', 18, 'PCS', 0.25, 26, 27.5, 29, 35],
    ['SNCK-0001', 'Haldiram Aloo Bhujia 200g', 'SNCK', 'HALDI', '21069099', 12, 'PCS', 0.2, 42, 45, 48, 55],
    ['SNCK-0002', 'Kurkure Masala Munch 90g', 'SNCK', 'PARLE', '19059030', 18, 'PCS', 0.09, 16, 17, 18, 20],
    ['SNCK-0003', 'Haldiram Bhujia Sev 1kg', 'SNCK', 'HALDI', '21069099', 12, 'KG', 1.0, 190, 200, 212, 240],
    ['CONF-0001', 'Nestle Munch 32g', 'CONF', 'NESTLE', '18069010', 18, 'PCS', 0.032, 8.2, 8.8, 9.2, 10],
    ['CONF-0002', 'Parle Melody 200g Jar', 'CONF', 'PARLE', '17049020', 18, 'PCS', 0.2, 78, 83, 88, 100],
    ['DAIR-0001', 'Amul Butter 500g', 'DAIR', 'AMUL', '04051000', 12, 'PCS', 0.5, 245, 252, 262, 285],
    ['DAIR-0002', 'Amul Taaza Milk 1L', 'DAIR', 'AMUL', '04011000', 0, 'LTR', 1.03, 62, 64, 66, 72],
    ['DAIR-0003', 'Amul Cheese Slices 200g', 'DAIR', 'AMUL', '04061000', 12, 'PCS', 0.2, 118, 124, 130, 150],
    ['STPL-0001', 'Tata Salt 1kg', 'STPL', 'TATA', '25010010', 0, 'KG', 1.0, 22, 23, 24, 28],
    ['STPL-0002', 'Tata Sampann Toor Dal 1kg', 'STPL', 'TATA', '07136000', 0, 'KG', 1.0, 158, 165, 172, 195],
    ['STPL-0003', 'Tata Sampann Besan 500g', 'STPL', 'TATA', '11061000', 5, 'PCS', 0.5, 58, 61, 64, 75],
    ['PCARE-0001', 'Lux Soft Touch Soap 100g', 'PCARE', 'HUL', '34011110', 18, 'PCS', 0.1, 34, 36, 38, 45],
    ['PCARE-0002', 'Clinic Plus Shampoo 175ml', 'PCARE', 'HUL', '33051010', 18, 'PCS', 0.19, 92, 97, 102, 120],
    ['PCARE-0003', 'Close Up Toothpaste 150g', 'PCARE', 'HUL', '33061020', 18, 'PCS', 0.15, 72, 76, 80, 95],
    ['HCARE-0001', 'Surf Excel Easy Wash 1kg', 'HCARE', 'HUL', '34022000', 18, 'KG', 1.0, 128, 134, 140, 165],
    ['HCARE-0002', 'Vim Dishwash Bar 300g', 'HCARE', 'HUL', '34011190', 18, 'PCS', 0.3, 22, 23.5, 25, 30],
  ];

  const products: Array<{
    id: string; sku: string; name: string; hsnCode: string; unitCode: string;
    retailerPrice: number; mrp: number; taxRate: number; weightKg: number;
  }> = [];

  /*
   * Litres per unit for the liquid lines.
   *
   * Without this every volume-wise report reads 0.00 LTR and looks broken
   * rather than empty. Only liquids carry a volume; a biscuit packet has a
   * weight and no meaningful litre figure.
   */
  const volumeBySku: Record<string, number> = {
    'BEV-0003': 0.18,   // Amul Kool 180ml
    'DAIR-0002': 1.0,   // Taaza Milk 1L
    'PCARE-0002': 0.175, // Clinic Plus 175ml
  };

  for (const [sku, name, categoryCode, brandCode, hsn, gst, unitCode, weightKg, purchase, ptd, ptr, mrp] of productData) {
    const record = await prisma.product.upsert({
      where: { tenantId_sku: { tenantId, sku } },
      update: {},
      create: {
        tenantId,
        sku,
        name,
        categoryId: categories[categoryCode]!,
        brandId: brands[brandCode]!,
        unitId: units[unitCode]!,
        taxRateId: taxRates[gst]!,
        hsnCode: hsn,
        mrp,
        distributorPrice: ptd,
        retailerPrice: ptr,
        purchasePrice: purchase,
        isTaxInclusive: true,
        weightKg,
        volumeLtr: volumeBySku[sku] ?? 0,
        packSize: unitCode === 'KG' || unitCode === 'LTR' ? 1 : randomInt(12, 48),
        minOrderQty: 1,
        stockQty: randomInt(4000, 30000),
        reorderLevel: 100,
      },
    });

    products.push({
      id: record.id, sku, name, hsnCode: hsn, unitCode,
      retailerPrice: ptr, mrp, taxRate: gst, weightKg,
    });

    await prisma.priceListItem.upsert({
      where: { priceListId_productId: { priceListId: standardPriceList.id, productId: record.id } },
      update: {},
      create: { priceListId: standardPriceList.id, productId: record.id, price: ptr },
    });
  }

  console.log(`  catalogue: ${products.length} products`);

  // ===================================================================
  // Retailers
  // ===================================================================
  const retailerData: Array<[string, string, string, string, string | null, string, string, string, string, number]> = [
    ['RTL0001', 'Shree Ganesh Kirana', 'Mahesh Joshi', '9000000104', '27AAPFU0939F1ZV', 'kirana', 'Shop 12, Karve Road', 'Pune', 'BT-KOTH', 0],
    ['RTL0002', 'Sai Supermarket', 'Anita Kulkarni', '9822010002', null, 'supermarket', '45 Paud Road', 'Pune', 'BT-KOTH', 0],
    ['RTL0003', 'Deccan Provision Stores', 'Rajesh Patil', '9822010003', null, 'kirana', '8 FC Road', 'Pune', 'BT-DECC', 0],
    ['RTL0004', 'Om Sai Stores', 'Deepak Chavan', '9822010004', null, 'kirana', 'Bhosale Nagar', 'Pune', 'BT-DECC', 0],
    ['RTL0005', 'Balaji General Store', 'Suresh Jadhav', '9822010005', null, 'kirana', 'Near Bus Stand, Hadapsar', 'Pune', 'BT-HADA', 1],
    ['RTL0006', 'Green Valley Mart', 'Sneha Gaikwad', '9822010006', null, 'supermarket', 'Magarpatta Road', 'Pune', 'BT-HADA', 1],
    ['RTL0007', 'Wakad Fresh Mart', 'Neha Shah', '9822010007', null, 'supermarket', 'Datta Mandir Road, Wakad', 'Pune', 'BT-WAKD', 1],
    ['RTL0008', 'Jai Bhavani Wholesale', 'Ganesh Pawar', '9822010008', null, 'wholesaler', 'APMC Market, Chakan', 'Pune', 'BT-CHAK', 2],
    ['RTL0009', 'Krishna Medical & General', 'Sunita Rao', '9822010009', null, 'pharmacy', 'Station Road, Chakan', 'Pune', 'BT-CHAK', 2],
    ['RTL0010', 'Andheri Super Bazaar', 'Imran Qureshi', '9822010010', null, 'supermarket', 'Link Road, Andheri West', 'Mumbai', 'BT-ANDH', 3],
    ['RTL0011', 'Borivali Daily Needs', 'Kiran Mehta', '9822010011', null, 'kirana', 'SV Road, Borivali East', 'Mumbai', 'BT-BORI', 3],
    ['RTL0012', 'Nashik Trading Company', 'Prakash Wagh', '9822010012', null, 'wholesaler', 'Nashik Road Market', 'Nashik', 'BT-NASH', 4],
  ];

  const retailers: Array<{ id: string; code: string; executiveId: string; stateCode: string }> = [];
  const creditTerms: Array<[number, number]> = [[50000, 15], [100000, 21], [25000, 7], [200000, 30], [75000, 15]];

  for (const [index, item] of retailerData.entries()) {
    const [code, shopName, ownerName, phone, gstin, shopType, address, city, routeCode, executiveIndex] = item;
    const [creditLimit, creditDays] = creditTerms[index % creditTerms.length]!;
    const pincode = city === 'Mumbai' ? '400053' : city === 'Nashik' ? '422101' : '411004';

    // The first shop gets a portal login so the retailer role is exercisable.
    const enablePortal = index === 0;
    let userId: string | null = null;

    if (enablePortal) {
      const portalUser = await prisma.user.upsert({
        where: { tenantId_email: { tenantId, email: 'retailer@sfa.test' } },
        update: {},
        create: {
          tenantId,
          name: shopName,
          email: 'retailer@sfa.test',
          phone,
          passwordHash,
          role: 'RETAILER',
          status: 'ACTIVE',
        },
      });
      userId = portalUser.id;
    }

    const retailer = await prisma.retailer.upsert({
      where: { tenantId_code: { tenantId, code } },
      update: {},
      create: {
        tenantId,
        code,
        shopName,
        ownerName,
        phone,
        gstin,
        pan: gstin ? gstin.slice(2, 12) : null,
        shopType,
        userId,
        salesExecutiveId: executives[executiveIndex]!.id,
        routeId: routes[routeCode]!,
        priceListId: standardPriceList.id,
        creditLimit,
        creditDays,
        allowDirectOrdering: enablePortal,
        onboardedOn: new Date(Date.now() - (index * 23 + 5) * 86_400_000),
        addresses: {
          create: {
            label: 'Primary',
            isBilling: true,
            isDelivery: true,
            isDefault: true,
            contactName: ownerName,
            contactPhone: phone,
            addressLine1: address,
            city,
            stateCode: '27',
            pincode,
          },
        },
      },
    });

    retailers.push({
      id: retailer.id,
      code,
      executiveId: executives[executiveIndex]!.id,
      stateCode: '27',
    });
  }

  console.log(`  retailers: ${retailers.length}`);

  // ===================================================================
  // Orders — ~8 weeks of history
  // ===================================================================
  const addressByRetailer = new Map<string, string>();
  for (const retailer of retailers) {
    const address = await prisma.retailerAddress.findFirst({ where: { retailerId: retailer.id } });
    if (address) addressByRetailer.set(retailer.id, address.id);
  }

  const statusByAge = (daysAgo: number): OrderStatus => {
    if (daysAgo > 10) return 'DELIVERED';
    if (daysAgo > 6) return pick<OrderStatus>(['DELIVERED', 'DELIVERED', 'OUT_FOR_DELIVERY']);
    if (daysAgo > 3) return pick<OrderStatus>(['DISPATCHED', 'PACKED', 'DELIVERED']);
    if (daysAgo > 1) return pick<OrderStatus>(['APPROVED', 'PACKED', 'PENDING']);

    return pick<OrderStatus>(['PENDING', 'PENDING', 'APPROVED', 'CANCELLED']);
  };

  let orderSequence = 0;
  let orderCount = 0;

  for (let daysAgo = 56; daysAgo >= 0; daysAgo--) {
    const orderDate = new Date();
    orderDate.setDate(orderDate.getDate() - daysAgo);
    orderDate.setHours(randomInt(9, 18), randomInt(0, 59), 0, 0);

    // Sundays are quiet; weekdays busier. Makes the trend chart look like a
    // real distribution business rather than white noise.
    const ordersToday = orderDate.getDay() === 0 ? randomInt(2, 5) : randomInt(8, 18);

    for (let n = 0; n < ordersToday; n++) {
      const retailer = pick(retailers);
      const status = statusByAge(daysAgo);
      const lineCount = randomInt(2, 6);

      const chosen = new Set<string>();
      const items: Prisma.OrderItemCreateManyOrderInput[] = [];

      let subtotal = 0;
      let taxableTotal = 0;
      let cgstTotal = 0;
      let sgstTotal = 0;
      let totalWeight = 0;
      let totalQuantity = 0;

      for (let line = 0; line < lineCount; line++) {
        const product = pick(products);
        if (chosen.has(product.id)) continue;
        chosen.add(product.id);

        const quantity = randomInt(10, 150);
        const gross = round(quantity * product.retailerPrice);

        // Prices are tax-inclusive, so the taxable value is backed out of the
        // gross rather than having tax added on top — the same rule the API
        // applies in lib/gst.ts.
        const taxable = round((gross * 100) / (100 + product.taxRate));
        const gst = round(taxable * (product.taxRate / 100));
        const cgst = round(gst / 2);
        const sgst = round(gst - cgst);
        const lineWeight = round(quantity * product.weightKg, 3);

        items.push({
          productId: product.id,
          productName: product.name,
          sku: product.sku,
          hsnCode: product.hsnCode,
          unitCode: product.unitCode,
          quantity,
          unitPrice: product.retailerPrice,
          mrp: product.mrp,
          taxRate: product.taxRate,
          taxableAmount: taxable,
          cgstAmount: cgst,
          sgstAmount: sgst,
          igstAmount: 0,
          lineTotal: gross,
          weightKg: lineWeight,
        });

        subtotal = round(subtotal + gross);
        taxableTotal = round(taxableTotal + taxable);
        cgstTotal = round(cgstTotal + cgst);
        sgstTotal = round(sgstTotal + sgst);
        totalWeight = round(totalWeight + lineWeight, 3);
        totalQuantity += quantity;
      }

      if (items.length === 0) continue;

      orderSequence++;
      const orderNumber = `SO/2026-27/${String(orderSequence).padStart(5, '0')}`;

      const isDelivered = status === 'DELIVERED';
      const isCancelled = status === 'CANCELLED';

      await prisma.order.create({
        data: {
          tenantId,
          orderNumber,
          retailerId: retailer.id,
          salesExecutiveId: retailer.executiveId,
          placedByUserId: admin.id,
          billingAddressId: addressByRetailer.get(retailer.id) ?? null,
          deliveryAddressId: addressByRetailer.get(retailer.id) ?? null,
          status,
          source: 'SALES_EXECUTIVE',
          orderDate,
          approvedAt: ['PENDING', 'CANCELLED'].includes(status) ? null : orderDate,
          deliveredAt: isDelivered ? new Date(orderDate.getTime() + 2 * 86_400_000) : null,
          cancelledAt: isCancelled ? orderDate : null,
          subtotal,
          taxableAmount: taxableTotal,
          cgstAmount: cgstTotal,
          sgstAmount: sgstTotal,
          igstAmount: 0,
          totalAmount: subtotal,
          totalWeightKg: totalWeight,
          totalQuantity,
          itemCount: items.length,
          paymentStatus: isDelivered ? pick(['PAID', 'PAID', 'PARTIAL', 'UNPAID']) : 'UNPAID',
          paidAmount: isDelivered && random() > 0.4 ? subtotal : 0,
          items: { createMany: { data: items } },
          statusHistory: {
            create: { toStatus: status, changedByUserId: admin.id, remarks: 'Seeded order' },
          },
        },
      });

      orderCount++;
    }
  }

  console.log(`  orders: ${orderCount} across 8 weeks`);

  /*
   * Advance the document counter past the seeded orders.
   *
   * The seed writes order numbers directly rather than going through
   * nextDocumentNumber(), so without this the counter still reads zero and
   * the first real order collides on SO/2026-27/00001. Gap-free sequential
   * numbering means the sequence must always know what has already been used.
   */
  await prisma.numberSequence.upsert({
    where: {
      tenantId_documentType_financialYear: {
        tenantId,
        documentType: 'PURCHASE_ORDER',
        financialYear: '2026-27',
      },
    },
    create: {
      tenantId,
      documentType: 'PURCHASE_ORDER',
      financialYear: '2026-27',
      prefix: 'SO',
      currentValue: orderSequence,
    },
    update: { currentValue: orderSequence },
  });

  // ===================================================================
  // Targets — the brief's rule: 13,000 KG/month -> Rs 15,000
  //                              500 KG/day     -> Rs 500
  // ===================================================================
  const now = new Date();
  const monthStart = new Date(now.getFullYear(), now.getMonth(), 1);
  const monthEnd = new Date(now.getFullYear(), now.getMonth() + 1, 0);
  const todayStart = new Date(now.getFullYear(), now.getMonth(), now.getDate());

  for (const executive of executives) {
    // Achievement is read back from the orders just created, so the dashboard
    // numbers reconcile against the order list rather than being invented.
    const [monthly, daily] = await Promise.all([
      prisma.order.aggregate({
        where: {
          tenantId,
          salesExecutiveId: executive.id,
          status: { notIn: ['CANCELLED', 'REJECTED'] },
          orderDate: { gte: monthStart, lte: monthEnd },
        },
        _sum: { totalWeightKg: true },
      }),
      prisma.order.aggregate({
        where: {
          tenantId,
          salesExecutiveId: executive.id,
          status: { notIn: ['CANCELLED', 'REJECTED'] },
          orderDate: { gte: todayStart },
        },
        _sum: { totalWeightKg: true },
      }),
    ]);

    await prisma.target.create({
      data: {
        tenantId,
        salesExecutiveId: executive.id,
        period: 'MONTHLY',
        metric: 'WEIGHT_KG',
        periodStart: monthStart,
        periodEnd: monthEnd,
        targetValue: 13000,
        achievedValue: monthly._sum.totalWeightKg ?? 0,
        incentiveAmount: 15000,
      },
    });

    await prisma.target.create({
      data: {
        tenantId,
        salesExecutiveId: executive.id,
        period: 'DAILY',
        metric: 'WEIGHT_KG',
        periodStart: todayStart,
        periodEnd: todayStart,
        targetValue: 500,
        achievedValue: daily._sum.totalWeightKg ?? 0,
        incentiveAmount: 500,
      },
    });
  }

  /*
   * A realistic scheme book. Schemes stack, which is how trade incentives
   * actually work: a rep earns the base per-KG rate, plus any principal-funded
   * push on the lines they sold, plus the slab if they hit target.
   */
  await prisma.incentiveRule.createMany({
    data: [
      /*
       * The two headline schemes, both absolute thresholds so they need no
       * Target row per rep: cross 13,000 KG in the month and cross 500 KG on a
       * day. They stack — 14,000 KG including four 500 KG days pays
       * 15,000 + (4 x 500) = Rs 17,000.
       */
      { tenantId, name: 'Monthly 13,000 KG achievement', period: 'MONTHLY', metric: 'WEIGHT_KG',
        basis: 'THRESHOLD', scope: 'ALL', minQuantity: 13000, incentiveAmount: 15000, priority: 90 },
      { tenantId, name: 'Daily 500 KG achievement', period: 'DAILY', metric: 'WEIGHT_KG',
        basis: 'THRESHOLD', scope: 'ALL', minQuantity: 500, incentiveAmount: 500, priority: 80 },

      // Graded target slabs — percentage bands against an assigned target.
      { tenantId, name: 'Monthly target 90-100%', period: 'MONTHLY', metric: 'WEIGHT_KG',
        basis: 'TARGET_SLAB', scope: 'ALL', fromPercent: 90, toPercent: 100,
        incentiveAmount: 8000, priority: 50 },
      { tenantId, name: 'Monthly target 100% (13,000 KG)', period: 'MONTHLY', metric: 'WEIGHT_KG',
        basis: 'TARGET_SLAB', scope: 'ALL', fromPercent: 100, toPercent: 110,
        incentiveAmount: 15000, priority: 60 },
      { tenantId, name: 'Monthly target 110%+ stretch', period: 'MONTHLY', metric: 'WEIGHT_KG',
        basis: 'TARGET_SLAB', scope: 'ALL', fromPercent: 110, toPercent: null,
        incentiveAmount: 22000, priority: 70 },
      { tenantId, name: 'Daily target 500 KG', period: 'DAILY', metric: 'WEIGHT_KG',
        basis: 'TARGET_SLAB', scope: 'ALL', fromPercent: 100, toPercent: null,
        incentiveAmount: 500, priority: 40 },

      // Volume rate across everything sold.
      { tenantId, name: 'Base rate Rs 0.50 per KG', period: 'MONTHLY', metric: 'WEIGHT_KG',
        basis: 'PER_KG', scope: 'ALL', ratePerUnit: 0.5, minQuantity: 100, priority: 10 },

      // Principal-funded pushes.
      { tenantId, name: 'Amul push Rs 2.00 per KG', period: 'MONTHLY', metric: 'WEIGHT_KG',
        basis: 'PER_KG', scope: 'BRAND', brandId: brands.AMUL, ratePerUnit: 2, priority: 30 },
      { tenantId, name: 'Personal Care 1.5% of revenue', period: 'MONTHLY', metric: 'REVENUE',
        basis: 'PER_REVENUE', scope: 'CATEGORY', categoryId: categories.PCARE,
        ratePerUnit: 1.5, maxPayout: 10000, priority: 20 },
      { tenantId, name: 'Biscuits Rs 1.25 per KG', period: 'MONTHLY', metric: 'WEIGHT_KG',
        basis: 'PER_KG', scope: 'CATEGORY', categoryId: categories.BISC,
        ratePerUnit: 1.25, priority: 25 },
    ],
    skipDuplicates: true,
  });

  console.log(`  targets: ${executives.length * 2} (monthly 13,000 KG + daily 500 KG)`);

  console.log('\nDemo sign-in — CHANGE THESE BEFORE GOING LIVE:');
  console.log(`  admin@sfa.test     / ${DEMO_PASSWORD}   (Super Admin)`);
  console.log(`  sunil@sfa.test     / ${DEMO_PASSWORD}   (Sales Executive)`);
  console.log(`  retailer@sfa.test  / ${DEMO_PASSWORD}   (Retailer portal)`);
}

main()
  .catch((error) => {
    console.error('Seed failed:', error);
    process.exit(1);
  })
  .finally(() => void prisma.$disconnect());
