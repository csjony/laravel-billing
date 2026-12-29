// Drives the billing console and saves the screenshots for the demo page.
// Usage: node shots.mjs <app-url> <out-dir>
import { chromium } from 'playwright';

const [base, out] = process.argv.slice(2);
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1440, height: 940 }, deviceScaleFactor: 2 });
const errors = [];
page.on('pageerror', (e) => errors.push(e.message));
page.on('response', (r) => { if (r.url().includes('/api/') && r.status() >= 500) errors.push(`${r.status()} ${r.url()}`); });
const shot = (name, opts = {}) => page.screenshot({ path: `${out}/${name}.png`, ...opts });
const go = async (hash, waitFor) => { await page.goto(`${base}#/${hash}`); await page.locator(waitFor).first().waitFor(); await page.waitForTimeout(300); };

await go('', '.kpi');
await shot('overview');

await go('revenue', 'table.mv');
await shot('revenue', { fullPage: true });

await go('customers', 'tr[data-id]');
await shot('customers');

// A customer whose payment failed: the drawer, then a new card and a manual charge.
await go('customers', 'tr[data-id]');
await page.locator('[data-status="past_due"]').click();
await page.locator('tr[data-id]').first().waitFor();
// Pick a past-due customer whose invoice is still part way through its retries.
const pastDue = await page.locator('tr[data-id]').count();
for (let i = 0; i < pastDue; i++) {
  await page.locator('tr[data-id]').nth(i).click();
  await page.locator('.drawer-card .sub-card').waitFor();
  await page.waitForTimeout(300);
  if (await page.locator('.drawer-card tr[data-inv]', { hasText: 'Retrying' }).count()) break;
  await page.keyboard.press('Escape');
  await page.waitForTimeout(200);
}
await shot('customer');

await page.locator('[data-act="card"]').click();
await page.locator('input[value="4242"]').check();
await page.locator('.modal-card .btn.primary').click();
await page.locator('#toast', { hasText: 'Card saved' }).waitFor();
await page.locator('.drawer-card .facts', { hasText: '4242' }).waitFor();
await page.locator('.drawer-card tr[data-inv]', { hasText: 'Retrying' }).first().click();
await page.locator('[data-act="retry"]').click();
await page.locator('.drawer-card .badge.ok').waitFor();
await page.waitForTimeout(300);
await shot('recovered');

await go('invoices', 'tr[data-inv]');
await page.locator('[data-view="retrying"]').click();
await page.waitForTimeout(500);
await shot('invoices');

// Add seats to a Team customer mid-period: a prorated invoice, charged at once.
const key = (await (await page.request.get(`${base}demo/config`)).json()).api_key;
let teamId = null;
for (let p = 1; !teamId && p <= 10; p++) {
  const res = await (await page.request.get(`${base}api/customers?status=active&sort=newest&page=${p}`, { headers: { Authorization: `Bearer ${key}`, Accept: 'application/json' } })).json();
  teamId = res.data.find((c) => c.subscription?.plan?.code === 'team-monthly' && !c.subscription.cancel_at_period_end && !c.subscription.pending_quantity)?.id ?? null;
  if (p >= res.meta.last_page) break;
}
await go(`customers/${teamId}`, '.drawer-card .sub-card');
await page.locator('[data-act="seats"]').click();
const seats = page.locator('.modal-card [name="seats"]');
await seats.fill(String(Number(await seats.inputValue()) + 3));
await page.locator('.modal-card .btn.primary').click();
const added = (await page.locator('#toast', { hasText: 'Seats added' }).textContent()).match(/INV-[\d-]+/)[0];
const row = page.locator('.drawer-card tr[data-inv]', { hasText: added });
await row.waitFor();
await row.click();
await page.locator('.drawer-card .totals').waitFor();
await page.waitForTimeout(300);
await shot('seats');

await go('plans', '.plan-card');
await shot('plans', { fullPage: true });

await go('activity', '.tl');
await shot('activity');

await browser.close();
if (errors.length) {
  console.error(errors.join('\n'));
  process.exit(1);
}
