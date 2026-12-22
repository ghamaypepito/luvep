import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const host = 'https://luvep.com';
const run = process.env.QA_RUN;
assert.match(run, /^\d+-\d+$/);
const source = readFileSync('.github/staging-tests/payment-summary-unverified-production.php');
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
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
    const path = '/portal/immigration/cases/invoice';
    await page.goto(host + path);
    await page.locator('#email').fill(data.email);
    await page.locator('#password').fill(data.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');
    await page.goto(host + path);
    await page.getByRole('button', { name: 'Payment summary', exact: true }).click();
    const search = page.getByRole('searchbox', { name: 'Search payment summary' });
    await search.fill(data.casePrefix);
    const table = page.getByRole('table').filter({ has: page.getByRole('columnheader', { name: 'Payment Date' }) });

    const check = async (caseName, values) => {
        const row = table.getByRole('row').filter({ has: page.getByRole('link', { name: data.casePrefix + ' ' + caseName, exact: true }) });
        await expect(row.getByRole('cell')).toHaveText(values);
    };
    await expect(table.locator('tbody tr')).toHaveCount(5);
    await check('Legacy with total', ['NZD 1,200.00', '—', '—', '', 'Payment unverified']);
    await check('Legacy without total', ['—', '—', '—', '', 'Payment unverified']);
    await check('Confirmed paid', ['NZD 1,200.00', 'NZD 1,200.00', data.paymentDate, 'NZD 0.00', 'PAID']);
    await check('Confirmed partial', ['NZD 1,200.00', 'NZD 400.00', data.paymentDate, 'NZD 800.00', 'PARTIALLY PAID']);
    await check('Confirmed and legacy', ['NZD 1,500.00', '—', data.paymentDate, '', 'Payment unverified']);
    await table.screenshot({ path: 'proof/01-production-payment-summary-comparison.png' });

    await search.fill(data.casePrefix + ' Legacy with total');
    await expect(table.locator('tbody tr')).toHaveCount(1);
    await page.locator('section').filter({ has: search }).last().screenshot({ path: 'proof/02-production-legacy-invoice.png' });
    console.log('Verified five production cases: legacy with total, legacy without total, paid, partially paid, and mixed.');
} finally {
    await browser?.close();
    fixture('cleanup');
    console.log('Production test records and login cleaned up.');
}
