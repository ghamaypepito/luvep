import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const host = 'https://staging.epathways.co.nz';
const run = process.env.QA_RUN;
assert.match(run, /^\d+-\d+$/);
const source = readFileSync('.github/staging-tests/de9yme.php');
const fixture = (action) => {
    for (let attempt = 1; ; attempt++) {
        try {
            return JSON.parse(execFileSync('ssh', [
                '-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=15',
                process.env.QA_USER + '@' + process.env.QA_HOST,
                'cd /var/www/epathways-staging && QA_RUN=' + run + ' QA_ACTION=' + action + ' php',
            ], { input: source, encoding: 'utf8', stdio: ['pipe', 'pipe', 'inherit'] }));
        } catch (error) {
            if (error.status !== 255 || attempt === 3) throw new Error('Staging fixture failed: ' + action);
        }
    }
};

let browser;
try {
    const data = fixture('setup');
    mkdirSync('proof', { recursive: true });
    browser = await chromium.launch();
    const take = (page, name) => page.screenshot({ path: 'proof/' + name + '.png', fullPage: true });
    const session = async (email, destination) => {
        const page = await browser.newPage({ viewport: { width: 1440, height: 1050 } });
        await page.goto(host + destination);
        await page.locator('#email').fill(email);
        await page.locator('#password').fill(data.password);
        await page.getByRole('button', { name: 'Login', exact: true }).click();
        await page.waitForURL(url => url.pathname !== '/login');
        await page.goto(host + destination);
        return page;
    };

    const finance = await session(data.financeEmail, '/portal/finance/invoice');
    const viewSummary = async () => {
        await finance.getByRole('button', { name: 'Payment summary', exact: true }).click();
        await finance.getByRole('searchbox', { name: 'Search payment summary' }).fill(data.name);
    };
    await viewSummary();
    const row = finance.getByRole('row').filter({ hasText: data.name });
    const dialog = finance.getByRole('dialog', { name: 'Refunds' });
    const open = async () => {
        await row.getByRole('button', { name: 'Actions for ' + data.name + ' Case' }).click();
        await finance.getByRole('menu').getByRole('button', { name: 'Refunds' }).click();
    };
    const close = () => dialog.getByRole('button', { name: 'Close refunds' }).click();
    const requestRefund = async (amount, reason, screenshot) => {
        await open();
        const receipt = dialog.getByLabel('Confirmed payment');
        await receipt.selectOption({ label: await receipt.getByRole('option', { name: /QA ORIGINAL RECEIPT/ }).textContent() });
        await dialog.getByLabel('Refund amount').fill(amount);
        await dialog.getByLabel('Refund reason').fill(reason);
        const submit = dialog.getByRole('button', { name: 'Submit refund request', exact: true });
        if (screenshot) await take(finance, screenshot);
        await submit.click();
        await expect(dialog.getByText(reason, { exact: true })).toBeVisible();
        await expect(dialog.getByRole('button', { name: 'Record transfer' })).toHaveCount(0);
        await close();
        await expect(row.getByText('Awaiting approval', { exact: true })).toBeVisible();
    };
    const record = async (reference, finalStatus, screenshot) => {
        await finance.reload();
        await viewSummary();
        await expect(row.getByText('Refund pending', { exact: true })).toBeVisible();
        await open();
        await dialog.getByRole('button', { name: 'Record transfer' }).click();
        await dialog.getByLabel('Refund date').fill(data.today);
        await dialog.getByLabel('Transfer reference').fill(reference);
        if (screenshot) await take(finance, screenshot);
        await dialog.getByRole('button', { name: 'Confirm refund' }).click();
        await expect(dialog.getByText(new RegExp(reference))).toBeVisible();
        await close();
        await expect(row.getByText(finalStatus, { exact: true })).toBeVisible();
    };

    await requestRefund('250.00', 'Synthetic withdrawal for QA', '01-staff-submit-refund');
    const first = fixture('submitted').first;
    const dev = await session(data.devEmail, '/notifications');
    await dev.getByText('Refund request submitted', { exact: true }).click();
    await expect(dev).toHaveURL(new RegExp('/admin/refund-requests\\?refund=' + first + '$'));
    const review = (page) => page.getByRole('article').filter({ hasText: data.name });
    const approve = async (page) => {
        await review(page).getByRole('button', { name: 'Approve refund', exact: true }).click();
        await page.getByRole('button', { name: 'Approve refund', exact: true }).last().click();
        await expect(review(page).getByText('Refund pending', { exact: true })).toBeVisible();
    };
    await expect(review(dev).getByText('Awaiting approval', { exact: true })).toBeVisible();
    await expect(dev.getByRole('link', { name: 'Refund requests', exact: true })).toBeVisible();
    await take(dev, '02-dev-refund-review');
    await approve(dev);
    const approved = fixture('approved');

    await record('QA-TRANSFER-1', 'Partially refunded', '03-finance-record-transfer');
    const completed = fixture('completed');
    const admin = await session(data.adminEmail, '/admin/refund-requests');
    await requestRefund('150.00', 'Synthetic duplicate request to decline');
    await admin.reload();
    await review(admin).getByRole('button', { name: 'Decline', exact: true }).click();
    await review(admin).getByLabel('Reason for declining').fill('QA duplicate request');
    await review(admin).getByRole('button', { name: 'Decline refund', exact: true }).click();
    await expect(review(admin).getByText('Declined', { exact: true })).toBeVisible();
    await take(admin, '04-admin-declined-refund');
    await finance.reload();
    await viewSummary();
    await requestRefund('750.00', 'Synthetic remaining refund');
    await admin.getByRole('link', { name: 'All refund requests', exact: true }).click();
    await approve(admin);
    await expect(review(admin).getByText('Approved by QA Admin', { exact: true })).toBeVisible();
    await record('QA-TRANSFER-2', 'Refunded');
    fixture('final');

    const preview = await browser.newPage({ viewport: { width: 1120, height: 850 } });
    await preview.setContent('<style>body{margin:0;padding:36px;background:#f1f5f9;font:16px system-ui;color:#0f172a}main{max-width:850px;margin:auto;background:white;padding:28px;border:1px solid #cbd5e1;border-radius:12px}pre{white-space:pre-wrap;font:inherit;line-height:1.55}p{color:#475569}</style><main><h1>Captured client refund emails</h1><p>Staging capture with a synthetic case. No outbound mail was sent.</p><h2>After Dev approval</h2><pre id="approved"></pre><h2>After Finance records the transfer</h2><pre id="completed"></pre></main>');
    await preview.evaluate((messages) => {
        for (const [key, mail] of Object.entries(messages)) {
            const routing = mail.cc.length ? '\nCC (staging): ' + mail.cc.join(', ') + '\nConfigured approval CC: ' + mail.productionCc.join(', ') : '\nCC: none';
            document.getElementById(key).textContent = 'To: ' + mail.to.join(', ') + routing + '\nSubject: ' + mail.subject + '\n\n' + mail.body;
        }
    }, { approved, completed });
    await take(preview, '05-captured-client-emails');
    console.log('Finance submission, Dev and Admin approval, Admin decline, released balance, partial and full completion, and both client emails verified.');
} finally {
    await browser?.close();
    fixture('cleanup');
    console.log('Synthetic staging records cleaned up.');
}
