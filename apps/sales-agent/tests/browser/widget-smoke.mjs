// Browser smoke test for the landing page and chat widget (demo mode, no API key needed).
//
//   cd apps/sales-agent
//   SALES_AGENT_DEMO_MODE=1 DB_DSN=sqlite:/tmp/sa-smoke.sqlite WEBSITE_URL=http://127.0.0.1:8099 \
//     php -S 127.0.0.1:8099 -t public &
//   node tests/browser/widget-smoke.mjs [screenshot-dir]
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { chromium, devices } = require('playwright');

const BASE = process.env.SMOKE_URL || 'http://127.0.0.1:8099/';
const shots = process.argv[2] || '';
let failures = 0;
const check = (ok, name) => {
  console.log(`${ok ? '  ok  ' : '  FAIL'} ${name}`);
  if (!ok) failures++;
};

const browser = await chromium.launch();
try {
  // Desktop
  const desktop = await browser.newContext({ viewport: { width: 1280, height: 860 }, deviceScaleFactor: shots ? 2 : 1 });
  const page = await desktop.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(String(e)));
  await page.goto(BASE, { waitUntil: 'networkidle' });
  check((await page.title()).includes('SADMS'), 'landing page loads');
  check(await page.locator('#pricing .plan').count() === 3, 'three plans rendered from pricing.json');
  check((await page.locator('#pricing').innerText()).includes('₹5,999'), 'Growth price shown');
  if (shots) await page.screenshot({ path: `${shots}/landing-desktop.png`, fullPage: false });

  const widget = page.locator('#sadms-chat');
  await page.getByRole('button', { name: 'Ask our assistant now' }).click();
  const panel = widget.locator('.panel');
  check(await panel.isVisible(), 'chat panel opens from the page button');
  check((await panel.innerText()).includes('AI assistant'), 'panel says it is an AI assistant');

  const input = widget.locator('textarea');
  await input.fill('Namaste, what does SADMS cost for 10 salesmen?');
  await input.press('Enter');
  await widget.locator('.msg.bot:not(.dots)').nth(1).waitFor({ timeout: 15000 });
  const reply = await widget.locator('.msg.bot:not(.dots)').nth(1).innerText();
  check(reply.includes('Demo mode'), 'reply arrives from chat.php');
  check(reply.includes('10 salesmen'), 'reply echoes the question (demo client)');

  await input.fill('<img src=x onerror="window.__xss=1"> **bold** https://example.com/x');
  await input.press('Enter');
  await widget.locator('.msg.bot:not(.dots)').nth(2).waitFor({ timeout: 15000 });
  const xss = await page.evaluate(() => window.__xss === 1);
  check(!xss, 'HTML in a reply is shown as text, never executed');
  const imgCount = await widget.locator('.msg img').count();
  check(imgCount === 0, 'no element injected from reply text');
  check(await widget.locator('.msg.bot a[href="https://example.com/x"]').count() === 1, 'http(s) links are linkified safely');
  if (shots) await page.screenshot({ path: `${shots}/chat-desktop.png` });

  await page.reload({ waitUntil: 'networkidle' });
  await page.getByRole('button', { name: 'Ask our assistant now' }).click();
  check(await widget.locator('.msg.me').count() === 2, 'transcript survives a reload');
  check(errors.length === 0, 'no JavaScript errors' + (errors.length ? ': ' + errors.join(' | ') : ''));
  await desktop.close();

  // Phone
  const phone = await browser.newContext({ ...devices['Pixel 7'] });
  const mob = await phone.newPage();
  await mob.goto(BASE, { waitUntil: 'networkidle' });
  const overflow = await mob.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  check(overflow <= 0, `no horizontal scroll on a phone (overflow ${overflow}px)`);
  if (shots) await mob.screenshot({ path: `${shots}/landing-phone.png` });
  await mob.locator('#sadms-chat .launch').click();
  const box = await mob.locator('#sadms-chat .panel').boundingBox();
  const vw = mob.viewportSize().width;
  check(box && Math.round(box.width) === vw, 'chat panel is full width on a phone');
  await mob.locator('#sadms-chat .chip').first().click();
  await mob.locator('#sadms-chat .msg.bot:not(.dots)').nth(1).waitFor({ timeout: 15000 });
  check(true, 'quick-reply chip sends a question');
  if (shots) await mob.screenshot({ path: `${shots}/chat-phone.png` });
  await phone.close();
} finally {
  await browser.close();
}
console.log(failures === 0 ? '\nbrowser smoke: all passed' : `\nbrowser smoke: ${failures} failed`);
process.exit(failures === 0 ? 0 : 1);
