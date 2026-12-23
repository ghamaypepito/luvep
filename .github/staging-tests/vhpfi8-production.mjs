import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const host = 'https://luvep.com';
const run = process.env.QA_RUN;
const revision = process.env.QA_REFUND_UI_HASH;
assert.match(revision, /^[a-f0-9]{64}$/);
assert.match(run, /^\d+-\d+$/);
const source = readFileSync('.github/staging-tests/vhpfi8-production.php');
const fixture = (action) => {
    for (let attempt = 1; ; attempt++) {
        try {
            return JSON.parse(execFileSync('ssh', [
                '-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=15',
                process.env.QA_USER + '@' + process.env.QA_HOST,
                'cd /var/www/epathways-production && QA_RUN=' + run + ' QA_ACTION=' + action + ' QA_REFUND_UI_HASH=' + revision + ' php',
            ], { input: source, encoding: 'utf8', stdio: ['pipe', 'pipe', 'inherit'] }));
        } catch (error) {
            if (error.status !== 255 || attempt === 3) throw new Error('Production test fixture step failed: ' + action);
        }
    }
};

let browser;
try {
    const data = fixture('setup');
    mkdirSync('proof', { recursive: true });
    browser = await chromium.launch();
    const page = await browser.newPage({ viewport: { width: 1440, height: 1050 } });
    const path = '/portal/immigration/cases/invoice';
    await page.goto(host + path);
    await page.locator('#email').fill(data.email);
    await page.locator('#password').fill(data.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');
    await page.goto(host + path);
    await page.getByRole('button', { name: 'Payment summary', exact: true }).click();
    await page.getByRole('searchbox', { name: 'Search payment summary' }).fill(data.caseName);
    const row = page.getByRole('row').filter({ hasText: data.caseName });
    const dialog = page.getByRole('dialog', { name: 'Refunds' });
    const take = (name) => page.screenshot({ path: 'proof/' + name + '-full-screen.png', fullPage: true });
    const open = async (capture = false) => {
        const actions = row.getByRole('button', { name: 'Actions for ' + data.caseName + ' Case' });
        await expect(actions).toHaveText('');
        await actions.click();
        const refunds = page.getByRole('menu').getByRole('button', { name: 'Refunds', exact: true });
        await expect(refunds).toBeVisible();
        if (capture) await take('00-payment-summary-refunds-menu');
        await refunds.click();
        await expect(dialog).toBeVisible();
    };
    const close = () => dialog.getByRole('button', { name: 'Close refunds' }).click();
    const check = (refunded, retained, status) => expect(row.getByRole('cell')).toHaveText([
        'NZD 1,000.00', 'NZD 1,000.00', refunded, retained, data.paidAt, 'NZD 0.00', status, '',
    ]);
    const approve = async (amount, reason) => {
        const select = dialog.getByLabel('Confirmed payment');
        const option = select.getByRole('option', { name: /QA ORIGINAL RECEIPT/ });
        await select.selectOption({ label: await option.textContent() });
        await dialog.getByLabel('Refund amount').fill(amount);
        await dialog.getByLabel('Refund reason').fill(reason);
        await dialog.getByRole('button', { name: 'Approve pending refund' }).click();
        await expect(dialog.getByText(reason, { exact: true })).toBeVisible();
    };
    const finish = async (reference) => {
        await dialog.getByRole('button', { name: 'Record transfer' }).click();
        await dialog.getByLabel('Refund date').fill(data.today);
        await dialog.getByLabel('Transfer reference').fill(reference);
        await dialog.getByRole('button', { name: 'Confirm refund' }).click();
        await expect(dialog.getByText(new RegExp(reference))).toBeVisible();
    };

    await open(true);
    await approve('250.00', 'Synthetic withdrawal — first instalment refund.');
    await take('01-pending-refund-reason');
    await close();
    await check('NZD 0.00', 'NZD 1,000.00', 'Refund pending');
    await take('02-pending-refund-summary');
    await open();
    await finish('QA-OUTBOUND-1');
    await close();
    await check('NZD 250.00', 'NZD 750.00', 'Partially refunded');
    await take('03-partial-refund-summary');
    await open();
    await approve('750.00', 'Synthetic withdrawal — remaining refund.');
    await finish('QA-OUTBOUND-2');
    await take('04-full-refund-history');
    await close();
    await check('NZD 1,000.00', 'NZD 0.00', 'Refunded');
    await take('05-full-refund-summary');
    fixture('verify');
    console.log('Pending, partial and full refunds passed UI, audit and original receipt verification.');
} finally {
    await browser?.close();
    fixture('cleanup');
    console.log('Synthetic production case and account cleaned up.');
}
