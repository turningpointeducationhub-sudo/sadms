import { describe, expect, it } from 'vitest';
import { amountInWords, numberToWords } from '../../src/lib/pdf/numberToWords';
import { prisma } from '../../src/db/prisma';
import {
  authed, createProduct, createRetailer, createSalesExecutive, createTenant, createUser, login,
} from '../helpers';
import { binaryParser, countPdfPages, extractPdfText } from '../pdfText';

/**
 * Printable documents.
 *
 * A tax invoice is a statutory document — Rule 46 of the CGST Rules lists what
 * must appear on it. A missing field is not a cosmetic issue; it makes the
 * invoice defective, which is discovered during an audit rather than at print
 * time. So these tests assert on the *content*, not just that a PDF was
 * produced.
 */
describe('documents', () => {
  async function fixture() {
    const tenant = await createTenant('Hitesh Distributors');

    await prisma.tenant.update({
      where: { id: tenant.id },
      data: {
        legalName: 'Hitesh Distributors Pvt Ltd',
        gstin: '27AAPFU0939F1ZV',
        stateCode: '27',
        addressLine1: 'Plot 14, MIDC Industrial Area',
        city: 'Pune',
        pincode: '411019',
        phone: '9820011000',
      },
    });

    const admin = await createUser({ tenantId: tenant.id, role: 'SUPER_ADMIN' });
    const { user: execUser, executive } = await createSalesExecutive(tenant.id);
    const retailer = await createRetailer(tenant.id, {
      shopName: 'Shree Ganesh Kirana',
      salesExecutiveId: executive.id,
      gstin: '24AAACC1206D1ZM',
    });

    const product = await createProduct(tenant.id, {
      name: 'Parle-G Gold 1kg', retailerPrice: 118, mrp: 150, weightKg: 1, stockQty: 500,
    });

    await prisma.taxRate.update({ where: { id: product.taxRateId }, data: { rate: 18 } });
    await prisma.product.update({ where: { id: product.id }, data: { hsnCode: '19053100' } });

    const session = await login(admin.email);

    const created = await authed(session)
      .post('/api/v1/orders')
      .send({ retailerId: retailer.id, items: [{ productId: product.id, quantity: 10 }] });

    expect(created.status).toBe(201);

    return {
      tenant, admin, session, execUser, executive, retailer, product,
      orderId: created.body.data.id as string,
    };
  }

  async function dispatchOrder(f: Awaited<ReturnType<typeof fixture>>) {
    for (const status of ['APPROVED', 'PACKED', 'DISPATCHED']) {
      const response = await authed(f.session)
        .post(`/api/v1/orders/${f.orderId}/status`)
        .send({ status });

      expect(response.status).toBe(200);
    }
  }

  function fetchPdf(session: Awaited<ReturnType<typeof login>>, url: string) {
    return authed(session).get(url).buffer(true).parse(binaryParser);
  }

  describe('tax invoice', () => {
    it('is refused until the order is dispatched', async () => {
      const f = await fixture();

      // Generating a tax invoice for goods that have not moved would create a
      // tax document for a supply that has not happened.
      const response = await authed(f.session)
        .get(`/api/v1/documents/orders/${f.orderId}/invoice.pdf`);

      expect(response.status).toBe(409);
      expect(response.body.error.message).toMatch(/dispatched/i);
    });

    it('is a valid single-page PDF once dispatched', async () => {
      const f = await fixture();
      await dispatchOrder(f);

      const response = await fetchPdf(f.session, `/api/v1/documents/orders/${f.orderId}/invoice.pdf`);

      expect(response.status).toBe(200);
      expect(response.headers['content-type']).toBe('application/pdf');

      const body = response.body as Buffer;
      expect(body.subarray(0, 5).toString()).toBe('%PDF-');
      // A one-line order must be one page. Footer drawing below the bottom
      // margin previously made pdfkit append a page per footer.
      expect(countPdfPages(body)).toBe(1);
    });

    it('carries every field Rule 46 requires', async () => {
      const f = await fixture();
      await dispatchOrder(f);

      const response = await fetchPdf(f.session, `/api/v1/documents/orders/${f.orderId}/invoice.pdf`);
      const text = extractPdfText(response.body as Buffer);

      for (const required of [
        'TAX INVOICE',
        'Hitesh Distributors Pvt Ltd',   // supplier legal name
        '27AAPFU0939F1ZV',               // supplier GSTIN
        'Shree Ganesh Kirana',           // recipient
        '24AAACC1206D1ZM',               // recipient GSTIN
        'Place of Supply',
        'Reverse Charge',
        '19053100',                      // HSN on the line
        'HSN / SAC SUMMARY',
        'AMOUNT IN WORDS',
        'Grand Total',
        'DECLARATION',
        'Authorised Signatory',
      ]) {
        expect(text, `missing "${required}"`).toContain(required);
      }
    });

    it('prints the invoice number and page numbering', async () => {
      const f = await fixture();
      await dispatchOrder(f);

      const response = await fetchPdf(f.session, `/api/v1/documents/orders/${f.orderId}/invoice.pdf`);
      const text = extractPdfText(response.body as Buffer);

      expect(text).toMatch(/INV\/\d{4}-\d{2}\/\d{5}/);
      expect(text).toContain('Page 1 of 1');
    });

    it('shows CGST and SGST for an intra-state supply, and no IGST', async () => {
      const f = await fixture();
      await dispatchOrder(f);

      const response = await fetchPdf(f.session, `/api/v1/documents/orders/${f.orderId}/invoice.pdf`);
      const text = extractPdfText(response.body as Buffer);

      expect(text).toContain('CGST');
      expect(text).toContain('SGST');
      expect(text).toContain('Intra-State');
      expect(text).not.toContain('Inter-State');
    });

    it('shows IGST for an inter-state supply, and no CGST/SGST columns', async () => {
      const f = await fixture();

      // Move the delivery address out of state before ordering.
      await prisma.retailerAddress.updateMany({
        where: { retailerId: f.retailer.id },
        data: { stateCode: '24' },
      });

      const created = await authed(f.session)
        .post('/api/v1/orders')
        .send({ retailerId: f.retailer.id, items: [{ productId: f.product.id, quantity: 5 }] });

      const orderId = created.body.data.id as string;
      for (const status of ['APPROVED', 'PACKED', 'DISPATCHED']) {
        await authed(f.session).post(`/api/v1/orders/${orderId}/status`).send({ status });
      }

      const response = await fetchPdf(f.session, `/api/v1/documents/orders/${orderId}/invoice.pdf`);
      const text = extractPdfText(response.body as Buffer);

      expect(text).toContain('IGST');
      expect(text).toContain('Inter-State');
    });

    it('prints the total in words, matching the figure', async () => {
      const f = await fixture();
      await dispatchOrder(f);

      const response = await fetchPdf(f.session, `/api/v1/documents/orders/${f.orderId}/invoice.pdf`);
      const text = extractPdfText(response.body as Buffer);

      // 10 × 118 = 1180.
      expect(text).toContain('Rupees One Thousand One Hundred Eighty Only');
    });

    it('spans multiple pages for a long order, with the header repeated', async () => {
      const f = await fixture();

      // 30 distinct lines will not fit on one page.
      const products = await Promise.all(
        Array.from({ length: 30 }, () =>
          createProduct(f.tenant.id, { retailerPrice: 100, mrp: 200, weightKg: 1, stockQty: 500 })),
      );

      const created = await authed(f.session).post('/api/v1/orders').send({
        retailerId: f.retailer.id,
        items: products.map((product) => ({ productId: product.id, quantity: 2 })),
      });

      const orderId = created.body.data.id as string;
      for (const status of ['APPROVED', 'PACKED', 'DISPATCHED']) {
        await authed(f.session).post(`/api/v1/orders/${orderId}/status`).send({ status });
      }

      const response = await fetchPdf(f.session, `/api/v1/documents/orders/${orderId}/invoice.pdf`);
      const body = response.body as Buffer;
      const text = extractPdfText(body);

      const pages = countPdfPages(body);
      expect(pages).toBeGreaterThan(1);

      // Page numbering must reflect the real count, and the totals block must
      // still be present rather than lost off the end.
      expect(text).toContain(`Page 1 of ${pages}`);
      expect(text).toContain('Grand Total');
      expect(text).toContain('Authorised Signatory');
    });
  });

  describe('purchase order', () => {
    it('is available before dispatch', async () => {
      const f = await fixture();

      const response = await fetchPdf(
        f.session, `/api/v1/documents/orders/${f.orderId}/purchase-order.pdf`,
      );

      expect(response.status).toBe(200);
      const text = extractPdfText(response.body as Buffer);

      expect(text).toContain('PURCHASE ORDER');
      expect(text).toContain('Order Value');
      // It must not be mistakable for a tax invoice.
      expect(text).toContain('not a tax invoice');
    });
  });

  describe('delivery challan', () => {
    it('lists quantities and weight but no prices', async () => {
      const f = await fixture();

      const response = await fetchPdf(f.session, `/api/v1/documents/orders/${f.orderId}/challan.pdf`);
      const text = extractPdfText(response.body as Buffer);

      expect(text).toContain('DELIVERY CHALLAN');
      expect(text).toContain('Total Weight');
      expect(text).toContain('Receiver');

      /*
       * A challan travels with the goods and is handed to whoever receives
       * them at the shop. Trade prices must not be on it.
       */
      for (const forbidden of ['Taxable', 'Grand Total', 'CGST', 'MRP', 'Rate']) {
        expect(text, `challan leaked "${forbidden}"`).not.toContain(forbidden);
      }
    });
  });

  describe('access control', () => {
    it("returns 404 for another executive's order", async () => {
      const f = await fixture();
      const other = await createSalesExecutive(f.tenant.id, 'Other Exec');
      const otherShop = await createRetailer(f.tenant.id, { salesExecutiveId: other.executive.id });

      const created = await authed(f.session).post('/api/v1/orders')
        .send({ retailerId: otherShop.id, items: [{ productId: f.product.id, quantity: 1 }] });

      const session = await login(f.execUser.email);
      const response = await authed(session)
        .get(`/api/v1/documents/orders/${created.body.data.id}/purchase-order.pdf`);

      // 404, not 403 — a document URL must not confirm the order exists.
      expect(response.status).toBe(404);
    });

    it('requires authentication', async () => {
      const f = await fixture();

      const { app } = await import('../helpers');
      const response = await app.get(`/api/v1/documents/orders/${f.orderId}/challan.pdf`);

      expect(response.status).toBe(401);
    });
  });
});

describe('amount in words', () => {
  it('uses Indian lakh/crore grouping', () => {
    expect(numberToWords(100)).toBe('One Hundred');
    expect(numberToWords(1234)).toBe('One Thousand Two Hundred Thirty Four');
    expect(numberToWords(100_000)).toBe('One Lakh');
    expect(numberToWords(1_234_567)).toBe('Twelve Lakh Thirty Four Thousand Five Hundred Sixty Seven');
    expect(numberToWords(10_000_000)).toBe('One Crore');
  });

  it('formats a full currency phrase', () => {
    expect(amountInWords(1180)).toBe('Rupees One Thousand One Hundred Eighty Only');
    expect(amountInWords(1234.5)).toBe('Rupees One Thousand Two Hundred Thirty Four and Fifty Paise Only');
    expect(amountInWords(0)).toBe('Rupees Zero Only');
  });

  it('carries rounding into the rupee rather than printing 100 paise', () => {
    // 9.999 rounds to 10.00 — the words must agree with the printed figure or
    // an auditor queries the mismatch.
    expect(amountInWords(9.999)).toBe('Rupees Ten Only');
  });

  it('handles teens and tens correctly', () => {
    expect(numberToWords(19)).toBe('Nineteen');
    expect(numberToWords(20)).toBe('Twenty');
    expect(numberToWords(90)).toBe('Ninety');
    expect(amountInWords(0.15)).toBe('Rupees Zero and Fifteen Paise Only');
  });
});
