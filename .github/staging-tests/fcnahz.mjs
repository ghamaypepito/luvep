import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const host = 'https://staging.epathways.co.nz';
const run = process.env.QA_RUN;
assert.match(run, /^\d+-\d+$/);
const source = readFileSync('.github/staging-tests/fcnahz.php');
const fixture = (action) => {
    for (let attempt = 1; ; attempt++) {
        try {
            return JSON.parse(execFileSync('ssh', [
                '-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=15',
                process.env.QA_USER + '@' + process.env.QA_HOST,
                'cd /var/www/epathways-staging && QA_RUN=' + run + ' QA_ACTION=' + action + ' php',
            ], { input: source, encoding: 'utf8', stdio: ['pipe', 'pipe', 'inherit'] }));
        } catch (error) {
            if (error.status !== 255 || attempt === 3) throw new Error('Staging fixture step failed: ' + action);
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
    const summary = page.getByRole('button', { name: 'Payment summary', exact: true });
    const proofTab = page.getByRole('button', { name: /^Proof of payment/ });
    const take = (locator, name) => locator.screenshot({ path: 'proof/' + name + '.png' });

    const checkSummary = async (name) => {
        await summary.click();
        await page.getByRole('searchbox', { name: 'Search payment summary' }).fill(data.caseName);
        const row = page.getByRole('row').filter({ hasText: data.caseName });
        await expect(row.getByRole('cell')).toHaveText(['NZD 1,200.00', 'NZD 900.00', data.secondDate, 'NZD 300.00', 'PARTIALLY PAID']);
        await take(page.getByRole('table').filter({ has: row }), name);
    };
    await checkSummary('01-staging-balance-before');
    await proofTab.click();

    for (const [file, receipt, amount, index] of [
        ['inz-proof.png', 'QA INZ TRANSFER', '300.00', '02'],
        ['consultancy-proof.png', 'QA CONSULTANCY TRANSFER', '200.00', '04'],
    ]) {
        const row = page.getByRole('row').filter({ hasText: data.caseName }).filter({ hasText: file });
        await row.getByRole('button', { name: 'Actions for ' + file }).click();
        await page.getByRole('menu').getByRole('button', { name: 'View' }).click();
        const dialog = page.getByRole('dialog');
        const section = dialog.getByRole('region', { name: 'Payment link correction' });
        await expect(dialog).toContainText('QA ORIGINAL TRANSFER');
        await section.getByRole('button', { name: 'Correct payment link' }).click();
        const replacement = section.getByLabel('Replacement receipt');
        const option = replacement.getByRole('option', { name: new RegExp(receipt) });
        await replacement.selectOption({ label: await option.textContent() });
        const confirm = section.getByRole('button', { name: 'Confirm relink' });
        await expect(confirm).toBeDisabled();
        await section.getByLabel('Reason for correction').fill('Matched the file to its recorded transfer.');
        if (index === '02') await take(dialog, index + '-staging-review-link');
        await confirm.click();
        const audit = section.getByRole('region', { name: 'Payment link audit history' });
        await expect(audit).toContainText('From QA ORIGINAL TRANSFER');
        await expect(audit).toContainText('To ' + receipt);
        await expect(audit).toContainText('QA Relink Admin');
        await expect(audit).toContainText('Matched the file to its recorded transfer.');
        await expect(dialog).toContainText('Supporting document for $' + amount);
        await take(audit, index + '-staging-audit');
        await dialog.getByRole('button', { name: 'Close', exact: true }).click();
        await expect(row).toContainText('NZD ' + amount);
    }
    await checkSummary('05-staging-balance-after');
    fixture('verify');
    console.log('Two existing proof links corrected and audited. The original approval, proof files, three receipts and balance were preserved.');
} finally {
    await browser?.close();
    fixture('cleanup');
    console.log('Staging test records and login cleaned up.');
}
