// Store screenshots from the live website (run on the Mac, see STORE-LISTING.md).
//   PTC_SITE=https://yourshop.in REVIEW_PHONE=9999900001 REVIEW_CODE=246810 node scripts/screenshots.mjs
// Uses the reviewer test login. It does not place orders: the tracking screenshot uses that account's latest order, if any.
import { chromium } from 'playwright';
import { mkdirSync } from 'node:fs';

const SITE = (process.env.PTC_SITE || '').replace(/\/$/, '');
const PHONE = process.env.REVIEW_PHONE || '';
const CODE = process.env.REVIEW_CODE || '';
if (!/^(https:\/\/|http:\/\/(127\.0\.0\.1|localhost)[:/])/.test(SITE + '/')) { console.error('Set PTC_SITE=https://yourshop.in'); process.exit(1); }

const sets = [
  // Google Play: phone portrait, 1080×2340
  { dir: 'store-screenshots/play', viewport: { width: 360, height: 780 }, scale: 3 },
  // Apple 6.9" iPhone: 1320×2868
  { dir: 'store-screenshots/apple', viewport: { width: 440, height: 956 }, scale: 3 },
];

async function token() {
  if (!PHONE || !CODE) return null;
  const post = async (path, body) => (await (await fetch(SITE + '/api' + path, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })).json()).data;
  await post('/auth/otp', { phone: PHONE });
  const v = await post('/auth/verify', { phone: PHONE, code: CODE });
  return v && v.token;
}

const browser = await chromium.launch();
const tok = await token();
if (!tok) console.warn('No review login: cart, checkout and tracking screens are skipped.');
for (const s of sets) {
  mkdirSync(s.dir, { recursive: true });
  const ctx = await browser.newContext({ viewport: s.viewport, deviceScaleFactor: s.scale, isMobile: true, hasTouch: true, colorScheme: 'light', reducedMotion: 'reduce' });
  await ctx.addInitScript(([t]) => {
    localStorage.setItem('ptc.loc', JSON.stringify({ lat: 0, lng: 0, text: 'Home' }));
    localStorage.setItem('ptc.locAsked', String(Date.now()));
    if (t) localStorage.setItem('ptc.token', JSON.stringify(t));
  }, [tok]);
  const p = await ctx.newPage();
  const shot = async (name) => { await p.waitForTimeout(700); await p.screenshot({ path: `${s.dir}/${name}.png` }); console.log(`${s.dir}/${name}.png`); };

  await p.goto(SITE + '/');
  await p.waitForSelector('.card');
  await shot('1-home');

  await p.goto(SITE + '/#/categories');
  await p.waitForTimeout(500);
  const firstCat = p.locator('a[href^="#/c/"]').first();
  if (await firstCat.count()) { await firstCat.click(); await p.waitForSelector('.card'); await shot('2-category'); }

  await p.locator('.card .thumb').first().click();
  await p.waitForSelector('.pd-pic');
  await shot('3-product');
  await p.keyboard.press('Escape');

  if (tok) {
    await p.goto(SITE + '/');
    await p.waitForSelector('.card [data-add]');
    for (let i = 0; i < 4; i++) {
      const add = p.locator('.card [data-add]').first();
      if (!(await add.count())) break;
      await add.scrollIntoViewIfNeeded();
      await add.click();
      await p.waitForTimeout(300);
    }
    await p.locator('#cartBar').click();
    await shot('4-cart');
    await p.keyboard.press('Escape');
    await p.goto(SITE + '/#/checkout');
    await p.waitForSelector('.coupon-panel, #placeOrder');
    const applied = await p.evaluate(() => { const b = document.querySelector('.coupon-panel [data-coupon-apply]'); if (b) b.click(); return !!b; });
    if (applied) await p.waitForTimeout(3200); // let the "applied" message fade
    await p.evaluate(() => { const el = document.querySelector('.coupon-panel') || document.querySelector('.bill-row.total'); if (el) el.scrollIntoView({ block: 'center' }); });
    await shot('5-checkout');
    await p.goto(SITE + '/#/orders');
    const order = p.locator('[href^="#/order/"]').first();
    if (await order.count()) { await order.click(); await p.waitForSelector('.track-hero'); await shot('6-tracking'); }
    // Leave the test account's cart empty again.
    await p.evaluate(() => localStorage.removeItem('ptc.cart2'));
  }
  await ctx.close();
}
await browser.close();
