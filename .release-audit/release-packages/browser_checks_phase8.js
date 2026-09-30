// Real Chromium against a BUILT app (only /api/v1 responses are mocked; every call is answered locally, never reaching production).
// usage: node browser_checks_phase8.js http://localhost:4173
const { chromium } = require('/Users/hiteshkulkarni/Downloads/sfa-oms/node_modules/playwright');
const BASE = process.argv[2];
const env = (data) => ({ success: true, data });
const admin = { id: 'u1', tenantId: 't1', name: 'Admin', email: 'a@x.test', phone: null, role: 'SUPER_ADMIN', status: 'ACTIVE', avatarUrl: null, mustChangePassword: false, salesExecutiveId: null, retailerId: null };
const results = [];
const check = (name, ok, detail) => { results.push(ok); console.log(`${ok ? 'PASS' : 'FAIL'}: ${name}${detail ? '  ' + detail : ''}`); };

const ORDER_ID = 'order-1';
const order = { id: ORDER_ID, orderNumber: 'SO/2026-27/00224', status: 'OUT_FOR_DELIVERY', source: 'ADMIN', orderDate: '2026-09-15T10:00:00Z', notes: null, cancelReason: null, subtotal: 5000, discountAmount: 0, taxableAmount: 5000, cgstAmount: 0, sgstAmount: 0, igstAmount: 0, cessAmount: 0, roundOff: 0, totalAmount: 5000, totalWeightKg: 50, totalVolumeLtr: 20, totalQuantity: 50, paidAmount: 0, paymentStatus: 'UNPAID', balance: 5000, allowedTransitions: [], retailer: { id: 'r1', code: 'R1', shopName: 'Shop', phone: '9000000000', gstin: null }, salesExecutive: { employeeCode: 'E1', user: { name: 'Exec' } }, placedBy: { name: 'Exec' }, deliveryAddress: null, items: [{ id: 'oi1', productName: 'Real Product', sku: 'RP-1', hsnCode: '1234', unitCode: 'PCS', quantity: 50, unitPrice: 100, mrp: 100, taxRate: 0, taxableAmount: 5000, cgstAmount: 0, sgstAmount: 0, igstAmount: 0, lineTotal: 5000, weightKg: 50, volumeLtr: 20 }], statusHistory: [], invoice: null, hasPendingRateRequest: false };
const cn = { orderId: ORDER_ID, orderNumber: order.orderNumber, invoice: null, items: [], totals: {}, financialPosition: null, inconsistencies: [], creditNotes: [] };
const base = { orderId: ORDER_ID, orderNumber: order.orderNumber, orderStatus: 'OUT_FOR_DELIVERY', deliveryProgress: 'PARTIAL', resolutionState: 'PARTIAL', orderedQtyTotal: 50, deliveredQtyTotal: 10, closedQtyTotal: 0, remainingQtyTotal: 40,
  items: [{ orderItemId: 'oi1', productName: 'Real Product', sku: 'RP-1', unit: 'PCS', orderedQty: 50, cumulativeDeliveredQty: 10, cumulativeRejectedQty: 4, activeClosedQty: 0, remainingQty: 40, unresolvedPendingReturnQty: 4, dataInconsistent: false, deliveryEventItemId: 'dei1' }], attempts: [], dataInconsistencies: [] };
const full = { ...base, closures: [], returnHistory: [], returnDataInconsistencies: [], activeVehiclePlanId: 'vp1', activeVehiclePlanNumber: 'VP/1', activeVehiclePlanStatus: 'COMPLETED', releasedForReplanAt: null, releaseReason: null, releasedByUserName: null, releasedFromPlanNumber: null };

let company = { id: 't1', name: 'Tenant Trading', legalName: 'Tenant Trading', gstin: null, pan: null, stateCode: '27', email: null, phone: null, addressLine1: null, addressLine2: null, city: null, pincode: null, logoUrl: null, documentReadiness: { ready: false, missing: ['gstin', 'addressLine1', 'city', 'pincode'] }, historicalDocumentsProtected: true, pendingLegacySnapshots: { invoices: 0, creditNotes: 0 }, updatedAt: null };

async function page(browser, reconciliation) {
  const p = await (await browser.newContext({ viewport: { width: 1200, height: 900 } })).newPage();
  const rec = { errors: [], pageErrors: [], api: [], patches: [], undeployed: [], mutations: [] };
  p.on('pageerror', (e) => rec.pageErrors.push(e.message));
  p.on('console', (m) => { if (m.type() === 'error') rec.errors.push(m.text().slice(0, 160)); });
  await p.route('**/*', (route) => {
    const req = route.request(), url = req.url(), m = req.method();
    if (url.includes('/api/v1/')) {
      const path = url.split('/api/v1')[1].split('?')[0]; rec.api.push(m + ' ' + path);
      if (/release-for-replan|close-remaining|delivery-reconciliation\/returns/.test(path)) { rec.undeployed.push(m + ' ' + path); return route.fulfill({ status: 404, json: { success: false, error: { message: 'Not found' } } }); }
      if (path.startsWith('/auth/refresh') && m === 'POST') return route.fulfill({ json: env({ accessToken: 't', user: admin }) });
      if (path === '/company' && m === 'GET') return route.fulfill({ json: env(company) });
      if (path === '/company' && m === 'PATCH') { const body = JSON.parse(req.postData() || '{}'); rec.patches.push(body); company = { ...company, ...body, documentReadiness: company.documentReadiness }; delete company.confirmStateCodeChange; return route.fulfill({ json: env(company) }); }
      if (m !== 'GET') { rec.mutations.push(m + ' ' + path); return route.fulfill({ status: 500, json: { success: false, error: { message: 'blocked' } } }); }
      if (/\/orders\/[^/]+\/delivery-reconciliation$/.test(path)) return route.fulfill({ json: env(reconciliation) });
      if (/\/orders\/[^/]+\/credit-notes$/.test(path)) return route.fulfill({ json: env(cn) });
      if (/\/orders\/[^/]+\/payments/.test(path)) return route.fulfill({ json: env({ orderTotal: 5000, received: 0, balance: 5000, paymentStatus: 'UNPAID', payments: [] }) });
      if (/\/orders\/[^/]+$/.test(path)) return route.fulfill({ json: env(order) });
      return route.fulfill({ json: env([]) });
    }
    if (url.startsWith(BASE)) return route.continue();
    return route.fulfill({ status: 200, body: '', contentType: /css|fonts/.test(url) ? 'text/css' : 'application/octet-stream' });
  });
  return { p, rec };
}
const buttons = async (p) => ({
  release: await p.getByRole('button', { name: 'Release Remaining for Re-planning' }).count(),
  close: await p.getByRole('button', { name: 'Close Remaining Quantity' }).count(),
  ret: await p.getByRole('button', { name: 'Receive Rejected Return' }).count(),
});

(async () => {
  const browser = await chromium.launch();
  const cases = [
    ['legacy backend (no capability map, no new keys)', base, { release: 0, close: 0, ret: 0 }],
    ['new backend keys present, ALL capabilities false (dormant release)', { ...full, capabilities: { closeRemaining: false, receiveReturn: false, releaseForReplan: false } }, { release: 0, close: 0, ret: 0 }],
    ['only closeRemaining enabled (7E4 release)', { ...full, capabilities: { closeRemaining: true, receiveReturn: false, releaseForReplan: false } }, { release: 0, close: 1, ret: 0 }],
    ['closeRemaining + receiveReturn enabled (7F2 release)', { ...full, capabilities: { closeRemaining: true, receiveReturn: true, releaseForReplan: false } }, { release: 0, close: 1, ret: 1 }],
    ['everything enabled (re-plan release)', { ...full, capabilities: { closeRemaining: true, receiveReturn: true, releaseForReplan: true } }, { release: 1, close: 1, ret: 1 }],
  ];
  for (const [name, payload, expected] of cases) {
    const { p, rec } = await page(browser, payload);
    await p.goto(`${BASE}/orders/${ORDER_ID}`, { waitUntil: 'networkidle' });
    await p.getByText('Real Product').first().waitFor({ timeout: 8000 });
    await p.waitForTimeout(500);
    const b = await buttons(p); const t = (await p.textContent('body')) || '';
    check(`ORDER DETAIL / ${name}`, JSON.stringify(b) === JSON.stringify(expected) && !/This screen ran into a problem/.test(t) && rec.pageErrors.length === 0 && rec.undeployed.length === 0 && rec.mutations.length === 0, `buttons=${JSON.stringify(b)} expected=${JSON.stringify(expected)} pageErrors=${rec.pageErrors.length} undeployedCalls=${rec.undeployed.length}`);
  }

  // company settings
  {
    const { p, rec } = await page(browser, base);
    await p.goto(`${BASE}/settings/company`, { waitUntil: 'networkidle' });
    await p.getByText('Company Settings').first().waitFor();
    let t = (await p.textContent('body')) || '';
    check('COMPANY SETTINGS / renders, GSTIN and address empty (nothing invented), missing-fields banner listed', /Documents are missing seller details/.test(t) && (await p.locator('#co-gstin').inputValue()) === '' && (await p.locator('#co-addressLine1').inputValue()) === '' && /GSTIN, Address, City, Pincode/.test(t));
    check('COMPANY SETTINGS / Save disabled until a change is made', await p.getByRole('button', { name: /save changes/i }).isDisabled());
    await p.locator('#co-city').fill('Pune');
    await p.getByRole('button', { name: /save changes/i }).click();
    await p.waitForTimeout(600);
    check('COMPANY SETTINGS / saves ONLY the changed field', rec.patches.length === 1 && JSON.stringify(rec.patches[0]) === JSON.stringify({ city: 'Pune' }), JSON.stringify(rec.patches));
    await p.locator('#co-stateCode').fill('29');
    check('COMPANY SETTINGS / state change: Save stays disabled until the tax warning is acknowledged', await p.getByRole('button', { name: /save changes/i }).isDisabled() && /new<\/b> orders|new orders/i.test((await p.textContent('body')) || ''));
    await p.getByRole('checkbox').check();
    check('COMPANY SETTINGS / state change: acknowledging enables Save', await p.getByRole('button', { name: /save changes/i }).isEnabled());
    await p.getByRole('button', { name: /discard/i }).click();
    check('COMPANY SETTINGS / no page errors, no console errors, no unexpected mutations', rec.pageErrors.length === 0 && rec.errors.length === 0 && rec.mutations.length === 0, JSON.stringify({ pe: rec.pageErrors, ce: rec.errors, mu: rec.mutations }));
    // sidebar entry visible to SUPER_ADMIN
    const navLinks = (await p.locator('aside a').allTextContents()).map((x) => x.trim());
    check('NAV / "Company Settings" sidebar link present for SUPER_ADMIN', navLinks.some((x) => /Company Settings/.test(x)), `sidebar links: ${navLinks.length}`);
  }
  await browser.close();
  const bad = results.filter((r) => !r).length;
  console.log(`\nSUMMARY: ${results.length} checks, ${results.length - bad} pass, ${bad} fail`);
  process.exit(bad ? 1 : 0);
})().catch((e) => { console.error('HARNESS ERROR', e); process.exit(2); });
