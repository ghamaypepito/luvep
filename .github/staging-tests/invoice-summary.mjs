import { execFileSync } from 'node:child_process';
import { mkdirSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(execFileSync('php', ['.github/staging-tests/invoice-summary.php'], { encoding: 'utf8' }));
const host = 'http://127.0.0.1:8010';
mkdirSync('proof', { recursive: true });
const browser = await chromium.launch();
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
    await page.goto(host + '/portal/immigration/cases/invoice');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL((url) => url.pathname !== '/login');
    await page.goto(host + '/portal/immigration/cases/invoice');
    await page.getByRole('button', { name: /Proof of payment/i }).click();
    const actions = page.getByRole('button', { name: 'Actions for supporting-file.png' });
    await actions.click();
    const menu = page.getByRole('menu');
    await expect(menu.getByText('Download', { exact: true })).toBeVisible();
    await expect(menu.getByText('Delete', { exact: true })).toBeVisible();
    await menu.screenshot({ path: 'proof/01-proof-actions.png' });
    await menu.getByRole('button', { name: 'View', exact: true }).click();
    await page.getByLabel('Invoice currency').selectOption('NZD');
    await page.getByLabel('Payment record').selectOption('existing');
    const receipt = page.getByLabel('Existing confirmed payment');
    await expect(receipt.getByRole('option', { name: /QA PAYMENT 001/ })).toHaveCount(1);
    await receipt.selectOption({ label: await receipt.getByRole('option', { name: /QA PAYMENT 001/ }).textContent() });
    await page.getByRole('dialog').screenshot({ path: 'proof/02-existing-finance-payment.png' });
    await page.getByRole('button', { name: 'Confirm payment', exact: true }).click();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(page.getByRole('row').filter({ hasText: 'supporting-file.png' })).toContainText('supporting file');
    await page.getByRole('button', { name: 'Actions for unconfirmed-copy.png' }).click();
    await page.getByRole('menu').getByRole('button', { name: 'Delete' }).click();
    await page.getByRole('button', { name: 'Delete proof' }).click();
    await expect(page.getByRole('row').filter({ hasText: 'unconfirmed-copy.png' })).toHaveCount(0);
    await page.getByRole('button', { name: 'Payment summary' }).click();
    const summary = page.getByRole('row').filter({ hasText: 'QA Sample Case' });
    await expect(summary).toContainText('PARTIALLY PAID');
    await expect(summary).toContainText('NZD 400.00');
    await expect(summary).toContainText('NZD 800.00');
    await page.getByRole('table').screenshot({ path: 'proof/03-payment-summary.png' });
} finally {
    await browser.close();
}
