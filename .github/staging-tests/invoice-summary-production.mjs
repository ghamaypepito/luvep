import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const host = 'https://luvep.com';
const run = process.env.QA_RUN;
assert.match(run, /^\d+-\d+$/);
const source = readFileSync('.github/staging-tests/invoice-summary-production.php');
const fixture = (action) => {
    for (let attempt = 1; ; attempt++) {
        try {
            return JSON.parse(execFileSync('ssh', [
                '-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=15',
                process.env.QA_USER + '@' + process.env.QA_HOST,
                'cd /var/www/epathways-production && QA_RUN=' + run + ' QA_ACTION=' + action + ' php',
            ], { input: source, encoding: 'utf8', stdio: ['pipe', 'pipe', 'inherit'] }));
        } catch (error) {
            if (error.status !== 255 || attempt === 3) throw new Error('Production fixture step failed: ' + action);
        }
    }
};

let browser;
try {
    const data = fixture('setup');
    mkdirSync('proof', { recursive: true });
    browser = await chromium.launch();
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 }, acceptDownloads: true });
    const path = '/portal/immigration/cases/invoice';
    await page.goto(host + path);
    await page.locator('#email').fill(data.email);
    await page.locator('#password').fill(data.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');
    await page.goto(host + path);

    const take = (locator, filename) => locator.screenshot({ path: 'proof/' + filename + '.png' });
    const proofs = page.getByRole('button', { name: /Proof of payment/i });
    const summary = page.getByRole('button', { name: 'Payment summary', exact: true });
    const dialog = page.getByRole('dialog');
    const menu = page.getByRole('menu');
    const proofRow = name => page.getByRole('row').filter({ hasText: data.caseName }).filter({ hasText: name });
    const actions = name => proofRow(name).getByRole('button', { name: 'Actions for ' + name });
    const prior = 'prior-receipt.png';

    await proofs.click();
    await actions(prior).click();
    await expect(menu.getByRole('button', { name: 'View' })).toBeVisible();
    await expect(menu.getByRole('link', { name: 'Download' })).toBeVisible();
    await expect(menu.getByRole('button', { name: 'Delete' })).toBeVisible();
    await take(menu, '01-production-proof-actions');
    const href = new URL(await menu.getByRole('link', { name: 'Download' }).getAttribute('href'), host);
    assert.equal(href.origin, host, 'Proof download must stay on production');
    const response = await page.request.get(href.toString(), { maxRedirects: 0 });
    assert.equal(response.status(), 200, 'Production proof download response');
    assert.match(response.headers()['content-disposition'] ?? '', /attachment.*prior-receipt\.png/i);
    const download = page.waitForEvent('download');
    await menu.getByRole('link', { name: 'Download' }).click();
    expect((await download).suggestedFilename()).toBe(prior);
    await actions(prior).click();
    await menu.getByRole('button', { name: 'View' }).click();
    await expect.poll(() => dialog.locator('img').evaluateAll(images => images.some(image => image.complete && image.naturalWidth > 0))).toBe(true);
    await dialog.getByLabel('Invoice currency').selectOption('NZD');
    await dialog.getByLabel('Payment record').selectOption('existing');
    const receipt = dialog.getByLabel('Existing confirmed payment');
    const option = receipt.getByRole('option', { name: /QA PRIOR TRANSFER.*400\.00/ });
    await expect(option).toHaveCount(1);
    await receipt.selectOption({ label: await option.textContent() });
    await expect(dialog).toContainText(/Remaining \$800\.00/);
    await take(dialog, '02-production-previous-payment');
    await dialog.getByRole('button', { name: 'Confirm payment' }).click();
    await expect(dialog).toHaveCount(0);
    await expect(proofRow(prior)).toContainText('supporting file');
    await actions(prior).click();
    await expect(menu.getByRole('button', { name: 'Delete' })).toHaveCount(0);
    await page.keyboard.press('Escape');

    const checkSummary = async (paid, balance, filename) => {
        await summary.click();
        await page.getByRole('searchbox', { name: 'Search payment summary' }).fill(data.caseName);
        const row = page.getByRole('row').filter({ hasText: data.caseName });
        await expect(row).toContainText('NZD 1,200.00');
        await expect(row).toContainText('NZD ' + paid);
        await expect(row).toContainText('NZD ' + balance);
        await expect(row).toContainText('PARTIALLY PAID');
        const table = page.getByRole('table').filter({ has: row });
        await take(table, filename);
    };
    await checkSummary('400.00', '800.00', '03-production-balance-before');

    await proofs.click();
    await actions('second-transfer.png').click();
    await menu.getByRole('button', { name: 'View' }).click();
    await dialog.getByLabel('Payment record').selectOption('new');
    await dialog.getByLabel(/Verified payment amount/).fill('300');
    await dialog.getByLabel('Payment date').fill(data.secondDate);
    await dialog.getByLabel('Transfer reference').fill('QA SECOND TRANSFER');
    await take(dialog, '04-production-second-payment');
    await dialog.getByRole('button', { name: 'Confirm payment' }).click();
    await expect(dialog).toHaveCount(0);
    await expect(proofRow('second-transfer.png')).toContainText('Confirmed');
    await checkSummary('700.00', '500.00', '05-production-balance-after');

    await proofs.click();
    const copy = 'unconfirmed-copy.png';
    await actions(copy).click();
    await menu.getByRole('button', { name: 'Delete' }).click();
    const confirmation = page.getByRole('heading', { name: 'Delete payment proof?' }).locator('..');
    if (await confirmation.count()) await take(confirmation, '06-production-delete-confirmation');
    await page.getByRole('button', { name: 'Delete proof' }).click();
    await expect(proofRow(copy)).toHaveCount(0);
    await expect(proofRow(prior)).toBeVisible();
    await expect(proofRow('second-transfer.png')).toBeVisible();
    fixture('verify');
    console.log('Production verified: previous $400 matched once, second $300 recorded, balance fell $800 to $500, and View, Download and eligible Delete worked.');
} finally {
    await browser?.close();
    fixture('cleanup');
    console.log('Production test records and login cleaned up.');
}
