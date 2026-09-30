import { describe, expect, it } from 'vitest';
import { prisma } from '../../src/db/prisma';
import { authed, createRetailer, createTenant, createUser, login } from '../helpers';
import { app } from '../helpers';

/**
 * Image upload.
 *
 * An upload endpoint is the most direct route from "anonymous internet" to
 * "file on our disk served from our origin", so most of this file is about
 * what must be refused. The load-bearing test is the polyglot one: a file that
 * satisfies every client-supplied signal — extension, declared MIME type — and
 * is still not an image.
 */
describe('image upload', () => {
  async function fixture() {
    const tenant = await createTenant();
    const admin = await createUser({ tenantId: tenant.id, role: 'SUPER_ADMIN' });

    return { tenant, admin, session: await login(admin.email) };
  }

  /** Smallest valid PNG: signature plus a truncated IHDR. */
  const png = () =>
    Buffer.concat([
      Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]),
      Buffer.alloc(64, 1),
    ]);

  const jpeg = () => Buffer.concat([Buffer.from([0xff, 0xd8, 0xff, 0xe0]), Buffer.alloc(64, 2)]);
  const gif = () => Buffer.concat([Buffer.from('GIF89a'), Buffer.alloc(64, 3)]);
  const webp = () =>
    Buffer.concat([
      Buffer.from('RIFF'), Buffer.from([0, 0, 0, 0]), Buffer.from('WEBP'), Buffer.alloc(64, 4),
    ]);

  const send = (session: string, body: Buffer, filename: string, mime: string) =>
    authed(session)
      .post('/api/v1/files/images')
      .attach('file', body, { filename, contentType: mime });

  // =====================================================================
  // Accepting real images
  // =====================================================================

  it('accepts every supported format and reports what it detected', async () => {
    const f = await fixture();

    const cases = [
      ['a.png', 'image/png', png(), 'PNG'],
      ['b.jpg', 'image/jpeg', jpeg(), 'JPEG'],
      ['c.gif', 'image/gif', gif(), 'GIF'],
      ['d.webp', 'image/webp', webp(), 'WebP'],
    ] as const;

    for (const [name, mime, body, expected] of cases) {
      const response = await send(f.session, body, name, mime);

      expect(response.status).toBe(201);
      expect(response.body.data.format).toBe(expected);
      expect(response.body.data.url).toMatch(
        /^\/files\/\d{4}\/\d{2}\/[0-9a-f-]{36}\.[a-z0-9]+$/,
      );
    }
  });

  it('names the file from the detected type, not the uploaded name', async () => {
    const f = await fixture();

    // A genuine PNG that arrives claiming to be a JPEG.
    const response = await send(f.session, png(), 'photo.jpg', 'image/jpeg');

    expect(response.status).toBe(201);
    // Stored as .png, because that is what the bytes are.
    expect(response.body.data.url).toMatch(/\.png$/);
    expect(response.body.data.mime).toBe('image/png');
  });

  it('gives every upload a distinct key', async () => {
    const f = await fixture();

    const first = await send(f.session, png(), 'same.png', 'image/png');
    const second = await send(f.session, png(), 'same.png', 'image/png');

    // Identical bytes and filename must not overwrite one another, or editing
    // one product would silently change another's picture.
    expect(first.body.data.url).not.toBe(second.body.data.url);
  });

  // =====================================================================
  // Refusing what is not an image
  // =====================================================================

  it('refuses a script disguised as an image', async () => {
    const f = await fixture();

    /*
     * The attack this endpoint exists to stop. The filename says .png, the
     * declared MIME type says image/png, and the contents are HTML with a
     * script tag. Served back from our own origin it would run in the session
     * of whichever admin opened the product.
     */
    const payload = Buffer.from('<html><script>fetch("/api/v1/products")</script></html>');
    const response = await send(f.session, payload, 'innocent.png', 'image/png');

    expect(response.status).toBe(422);
    expect(response.body.error.details.file[0]).toMatch(/not a readable image/i);
  });

  it('refuses an SVG even though it is technically an image', async () => {
    const f = await fixture();

    // SVG is XML and can carry script. A product photo gains nothing from
    // being a vector, so the risk is not worth accepting.
    const svg = Buffer.from('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
    const response = await send(f.session, svg, 'logo.svg', 'image/svg+xml');

    expect(response.status).toBe(422);
  });

  it('refuses a PDF', async () => {
    const f = await fixture();

    const response = await send(f.session, Buffer.from('%PDF-1.7\n%bytes'), 'doc.pdf', 'application/pdf');

    expect(response.status).toBe(422);
  });

  it('refuses an empty file', async () => {
    const f = await fixture();

    const response = await send(f.session, Buffer.alloc(0), 'empty.png', 'image/png');

    expect(response.status).toBe(422);
  });

  // =====================================================================
  // Size
  // =====================================================================

  it('accepts an image just under 5 MB', async () => {
    const f = await fixture();

    const large = Buffer.concat([
      Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]),
      Buffer.alloc(5 * 1024 * 1024 - 1024, 7),
    ]);

    const response = await send(f.session, large, 'big.png', 'image/png');

    expect(response.status).toBe(201);
  });

  it('refuses an image over 5 MB with a message that says so', async () => {
    const f = await fixture();

    const tooBig = Buffer.concat([
      Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]),
      Buffer.alloc(5 * 1024 * 1024 + 1024, 7),
    ]);

    const response = await send(f.session, tooBig, 'huge.png', 'image/png');

    expect(response.status).toBe(422);
    expect(response.body.error.details.file[0]).toMatch(/larger than 5 MB/i);
  });

  // =====================================================================
  // Access
  // =====================================================================

  it('requires a signed-in user to upload', async () => {
    const response = await app
      .post('/api/v1/files/images')
      .attach('file', png(), { filename: 'a.png', contentType: 'image/png' });

    expect(response.status).toBe(401);
  });

  it('keeps retailers out of the upload endpoint', async () => {
    const f = await fixture();

    const shopUser = await createUser({ tenantId: f.tenant.id, role: 'RETAILER' });
    const shop = await createRetailer(f.tenant.id, { shopName: 'Shop X' });

    await prisma.retailer.update({
      where: { id: shop.id },
      data: { userId: shopUser.id, allowDirectOrdering: true },
    });

    const response = await send(await login(shopUser.email), png(), 'a.png', 'image/png');

    expect(response.status).toBe(403);
  });

  // =====================================================================
  // Delivery
  // =====================================================================

  it('serves the stored image back with hardened headers', async () => {
    const f = await fixture();

    const uploaded = await send(f.session, png(), 'a.png', 'image/png');
    const response = await app.get(`/api/v1${uploaded.body.data.url}`);

    expect(response.status).toBe(200);
    expect(response.headers['content-type']).toBe('image/png');

    /*
     * These three headers are what stop a stored file being interpreted as
     * anything but an image, whatever ends up on disk.
     */
    expect(response.headers['x-content-type-options']).toBe('nosniff');
    expect(response.headers['content-security-policy']).toMatch(/sandbox/);
    expect(response.headers['content-disposition']).toBe('inline');
  });

  it('serves images without a token, because an img tag cannot send one', async () => {
    const f = await fixture();

    const uploaded = await send(f.session, jpeg(), 'a.jpg', 'image/jpeg');

    // Deliberately unauthenticated — the UUID in the path is the capability.
    const response = await app.get(`/api/v1${uploaded.body.data.url}`);

    expect(response.status).toBe(200);
  });

  it('refuses path traversal in the key', async () => {
    for (const key of [
      '2026/08/..%2f..%2f..%2fetc%2fpasswd',
      '2026/08/not-a-uuid.png',
      '../../etc/passwd',
      '2026/08/00000000-0000-0000-0000-000000000000.png',
    ]) {
      const response = await app.get(`/api/v1/files/${key}`);

      // Either rejected outright or simply absent — never a file outside the
      // upload directory.
      expect([400, 404]).toContain(response.status);
    }
  });

  // =====================================================================
  // Using the result on a product
  // =====================================================================

  it('accepts an uploaded path as a product image', async () => {
    const f = await fixture();

    const [unit, taxRate] = await Promise.all([
      prisma.unit.create({ data: { tenantId: f.tenant.id, code: 'PCS', name: 'Pieces' } }),
      prisma.taxRate.create({ data: { tenantId: f.tenant.id, name: 'GST 18%', rate: 18 } }),
    ]);

    const uploaded = await send(f.session, png(), 'a.png', 'image/png');

    const response = await authed(f.session).post('/api/v1/products').send({
      sku: 'IMG001', name: 'Pictured Product',
      unitId: unit.id, taxRateId: taxRate.id,
      mrp: 100, retailerPrice: 90, distributorPrice: 80, purchasePrice: 70,
      imageUrl: uploaded.body.data.url,
    });

    expect(response.status).toBe(201);
    expect(response.body.data.imageUrl).toBe(uploaded.body.data.url);
  });

  it('still accepts an external https image address', async () => {
    const f = await fixture();

    const [unit, taxRate] = await Promise.all([
      prisma.unit.create({ data: { tenantId: f.tenant.id, code: 'PCS', name: 'Pieces' } }),
      prisma.taxRate.create({ data: { tenantId: f.tenant.id, name: 'GST 18%', rate: 18 } }),
    ]);

    const response = await authed(f.session).post('/api/v1/products').send({
      sku: 'IMG002', name: 'Linked Product',
      unitId: unit.id, taxRateId: taxRate.id,
      mrp: 100, retailerPrice: 90, distributorPrice: 80, purchasePrice: 70,
      imageUrl: 'https://cdn.example.com/product.jpg',
    });

    // Rows predating uploads hold URLs, and a later move to S3 would write
    // them again — both forms have to remain valid.
    expect(response.status).toBe(201);
  });

  it('rejects a javascript: address in the image field', async () => {
    const f = await fixture();

    const [unit, taxRate] = await Promise.all([
      prisma.unit.create({ data: { tenantId: f.tenant.id, code: 'PCS', name: 'Pieces' } }),
      prisma.taxRate.create({ data: { tenantId: f.tenant.id, name: 'GST 18%', rate: 18 } }),
    ]);

    const response = await authed(f.session).post('/api/v1/products').send({
      sku: 'IMG003', name: 'Bad Product',
      unitId: unit.id, taxRateId: taxRate.id,
      mrp: 100, retailerPrice: 90, distributorPrice: 80, purchasePrice: 70,
      imageUrl: 'javascript:alert(document.cookie)',
    });

    expect(response.status).toBe(422);
  });
});
