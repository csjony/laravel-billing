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
await page.locator('tr[data-id]').first().click();
await page.locator('.drawer-card .sub-card').waitFor();
await page.waitForTimeout(300);
await shot('customer');

await page.locator('[data-act="card"]').click();
await page.locator('input[value="4242"]').check();
await page.locator('.modal-card .btn.primary').click();
await page.locator('.drawer-card tr[data-inv]').first().waitFor();
await page.locator('.drawer-card tr[data-inv]').first().click();
await page.locator('[data-act="retry"]').click();
await page.locator('.drawer-card .badge.ok').waitFor();
await page.waitForTimeout(300);
await shot('recovered');

await go('invoices', 'tr[data-inv]');
await page.locator('[data-view="retrying"]').click();
await page.waitForTimeout(500);
await shot('invoices');

// Add seats to a Team customer mid-period: a prorated invoice, charged at once.
await go('customers', 'tr[data-id]');
await page.locator('#q').fill('');
await page.locator('[data-status="active"]').click();
await page.waitForTimeout(400);
const team = page.locator('tr[data-id]', { hasText: 'Team' }).filter({ hasNotText: 'yearly' }).first();
await team.click();
await page.locator('[data-act="seats"]').click();
const seats = page.locator('.modal-card [name="seats"]');
await seats.fill(String(Number(await seats.inputValue()) + 3));
await page.locator('.modal-card .btn.primary').click();
await page.locator('.drawer-card tr[data-inv]').first().waitFor();
await page.waitForTimeout(500);
await page.locator('.drawer-card tr[data-inv]').first().click();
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
