import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const host = 'https://staging.epathways.co.nz';
const run = process.env.QA_RUN;
assert.match(run, /^\d+-\d+$/);
const source = readFileSync('.github/staging-tests/uaxfwn.php');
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
        const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
        await page.goto(host + destination);
        await page.locator('#email').fill(email);
        await page.locator('#password').fill(data.password);
        await page.getByRole('button', { name: 'Login', exact: true }).click();
        await page.waitForURL(url => url.pathname !== '/login');
        await page.goto(host + destination);
        return page;
    };

    const page = await session(data.actorEmail, '/portal/immigration/cases/invoice');
    await page.getByRole('button', { name: 'Payment summary', exact: true }).click();
    await page.getByRole('searchbox', { name: 'Search payment summary' }).fill(data.caseName);
    const row = page.getByRole('row').filter({ hasText: data.caseName });
    await row.getByRole('button', { name: 'Actions for ' + data.caseName + ' Case' }).click();
    await page.getByRole('menu').getByRole('button', { name: 'Refunds', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'Refunds' });
    const select = dialog.getByLabel('Confirmed payment');
    await select.selectOption({ label: await select.getByRole('option', { name: /QA ORIGINAL RECEIPT/ }).textContent() });
    await dialog.getByLabel('Refund amount').fill('250.00');
    await dialog.getByLabel('Refund reason').fill('Synthetic withdrawal for staging notification verification.');
    const submit = dialog.getByRole('button', { name: 'Submit refund request', exact: true });
    await expect(submit).toBeEnabled();
    await take(page, '00-staging-submit-refund-request');
    await submit.click();
    await expect(dialog.getByText('Synthetic withdrawal for staging notification verification.', { exact: true })).toBeVisible();
    await dialog.getByRole('button', { name: 'Close refunds' }).click();
    await expect(row.getByText('Refund pending', { exact: true })).toBeVisible();
    await take(page, '01-staging-refund-pending');

    const mail = fixture('verify');
    const dev = await session(data.devEmail, '/notifications');
    await expect(dev.getByText('Refund request pending', { exact: true })).toBeVisible();
    await expect(dev.getByText(new RegExp(mail.caseReference.replace(/[.*+?^{}()|[\]\\]/g, '\\$&')))).toBeVisible();
    await take(dev, '02-staging-dev-portal-notification');
    const finance = await session(data.ccEmails[1], '/notifications');
    await expect(finance.getByText('Refund request pending', { exact: true })).toHaveCount(0);
    await take(finance, '03-staging-finance-portal');

    const preview = await browser.newPage({ viewport: { width: 1120, height: 800 } });
    await preview.setContent('<style>body{margin:0;padding:40px;background:#f1f5f9;font:16px system-ui;color:#0f172a}main{max-width:900px;margin:auto;background:white;padding:28px;border:1px solid #cbd5e1;border-radius:12px} pre{white-space:pre-wrap;font:inherit;line-height:1.6}p{color:#475569}</style><main><h1>Captured staging email</h1><p>In-memory capture. No outbound email was sent.</p><h2>Configured production recipients</h2><pre id="production"></pre><h2>Captured message with controlled addresses</h2><pre id="message"></pre></main>');
    await preview.evaluate((data) => {
        document.querySelector('#production').textContent = 'To: ' + data.productionTo + '\nCC: ' + data.productionCc.join(', ');
        document.querySelector('#message').textContent = 'To: ' + data.to.join(', ') + '\nCC: ' + data.cc.join(', ') + '\nSubject: ' + data.subject + '\n\n' + data.body;
    }, mail);
    await take(preview, '04-staging-email-to-and-cc');
    console.log('One captured email, exact configured To and CC, one Dev portal alert, no CC portal alerts, and original receipt intact.');
} finally {
    await browser?.close();
    fixture('cleanup');
    console.log('Synthetic staging accounts and refund case cleaned up.');
}
