// Drives the billing portal and saves the screenshots.
// Usage: node shots.mjs <app-url> <out-dir>
import { chromium } from 'playwright';

const [base, out] = process.argv.slice(2);
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1280, height: 1000 }, deviceScaleFactor: 2 });
const errors = [];
page.on('pageerror', (e) => errors.push(e.message));

await page.goto(base);
await page.locator('.inv').first().waitFor();
await page.screenshot({ path: `${out}/portal.png` });

// Lena is on Starter: upgrade her to Pro now, with a prorated invoice.
await page.locator('#customer').selectOption({ label: 'Lena Novak' });
await page.locator('#sub').getByText('lena@novak.example').waitFor();
await page.locator('[data-plan="pro-monthly"]').click();
await page.locator('.inv.fresh').waitFor();
await page.screenshot({ path: `${out}/upgrade.png`, fullPage: true });

// Northwind moves to Starter: scheduled for renewal, nothing charged now.
await page.locator('#customer').selectOption({ label: 'Northwind Studio' });
await page.locator('[data-plan="starter-monthly"]').waitFor();
await page.locator('[data-plan="starter-monthly"]').click();
await page.getByText('Changes to').waitFor();
await page.screenshot({ path: `${out}/downgrade.png` });

await browser.close();
if (errors.length) {
  console.error(errors.join('\n'));
  process.exit(1);
}
