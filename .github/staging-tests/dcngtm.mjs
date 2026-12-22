import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync } from 'node:fs';
import pdfParse from 'pdf-parse/lib/pdf-parse.js';
import { chromium, expect } from '@playwright/test';

const run = process.env.QA_RUN;
assert.match(run, /^\d+-\d+$/);
const origin = 'https://staging.epathways.co.nz';
const source = readFileSync('.github/staging-tests/dcngtm.php');
const hash = createHash('sha256').update(readFileSync('app/Services/ArpOffshoreDocuments.php')).digest('hex');

function fixture(mode) {
    const command = 'cd /var/www/epathways-staging && QA_MODE=' + mode + ' QA_RUN=' + run + ' QA_HASH=' + hash + ' php';
    for (let attempt = 1; ; attempt++) {
        try {
            const output = execFileSync('ssh', [
                '-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=20',
                process.env.STAGING_SSH_USER + '@' + process.env.STAGING_SSH_HOST, command,
            ], { input: source, encoding: 'utf8', stdio: ['pipe', 'pipe', 'inherit'] });
            return JSON.parse(output);
        } catch (error) {
            if (error.status !== 255 || attempt === 3) throw new Error('Staging fixture failed during ' + mode);
        }
    }
}

let browser;
let step = 'setup';
try {
    const data = fixture('setup');
    assert.equal(data.origin, origin);
    mkdirSync('proof', { recursive: true });
    browser = await chromium.launch({ channel: 'chrome' });
    const context = await browser.newContext({ viewport: { width: 1520, height: 970 } });
    const page = await context.newPage();
    step = 'staging sign-in';
    await page.goto(origin + '/login');
    await page.getByLabel('Your Email').fill(data.adminEmail);
    await page.locator('input[type=password]').fill(data.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');

    step = 'regular Offshore and ARP fee editor';
    await page.goto(origin + '/admin/leads/proposals-agreements');
    await page.getByRole('button', { name: /^Agreements/ }).click();
    await page.getByRole('button', { name: 'New document', exact: true }).click();
    const modal = page.getByRole('heading', { name: 'New proposal or agreement' }).locator('../../../..');
    await modal.getByPlaceholder('Search name, email or LP ID…').fill(data.leadName);
    await modal.getByRole('button', { name: new RegExp(data.leadName) }).click();
    await modal.locator('select').filter({ has: page.locator('option[value=offshore]') }).selectOption('offshore');
    const documentType = modal.locator('select').filter({ has: page.locator('option[value=consultancy_offshore_arp]') });
    await documentType.selectOption('consultancy_offshore');
    await expect(modal.getByText('Fees · NZ$', { exact: true })).toBeVisible();
    await documentType.selectOption('consultancy_offshore_arp');
    await expect(modal.getByLabel('Account currency')).toHaveValue('AED');
    await expect(modal.getByText('Fees · AED', { exact: true })).toBeVisible();
    await modal.getByLabel('Package fee').fill('4321');

    step = 'ARP preview and PDF';
    const preview = page.frameLocator('iframe[title="Document preview"]');
    await expect(preview.locator('body')).toContainText(/AED\s+4,321\.00/);
    const amount = preview.getByText(/AED\s+4,321\.00/).first();
    await expect(modal.getByRole('button', { name: 'Download PDF', exact: true })).toBeEnabled();
    await expect(modal.getByText('Rendering preview', { exact: true })).toBeHidden();
    await amount.scrollIntoViewIfNeeded();
    await modal.getByLabel('Package fee').scrollIntoViewIfNeeded();
    await page.screenshot({
        path: 'proof/arp-agreement-fees-aed.png',
        maskColor: '#d1d5db',
        mask: ['IBAN', 'BIC/SWIFT', 'Account number', 'Routing code'].map(label => modal.getByLabel(label, { exact: true })),
    });
    const arpDownload = page.waitForEvent('download');
    await modal.getByRole('button', { name: 'Download PDF', exact: true }).click();
    const arpText = (await pdfParse(readFileSync(await (await arpDownload).path()))).text;
    assert.match(arpText, /AED\s+4,321\.00/);
    console.log('Verified NZD for Standard Offshore and AED for the ARP fee editor, preview and downloaded PDF.');

    step = 'Affiliate Partner editor and PDF';
    await page.goto(origin + '/admin/agents/' + data.agentId);
    await page.getByRole('button', { name: 'Generate Affiliate Partner Agreement', exact: true }).click();
    await page.locator('select').filter({ has: page.locator('option[value=affiliate-ph]') }).selectOption('affiliate-ph');
    const customName = 'Affiliate Preview QA Updated';
    await page.getByPlaceholder('e.g. 15 January 2027').fill('27 January 2027');
    const nameInput = page.getByText('Affiliate Partner full name', { exact: true }).locator('..').locator('input');
    await nameInput.fill(customName);
    const affiliatePreview = page.frameLocator('iframe[title="Agreement preview"]');
    await expect(affiliatePreview.locator('body')).toContainText(customName);
    await expect(affiliatePreview.locator('body')).toContainText('27 January 2027');
    const button = page.getByRole('button', { name: 'Download PDF', exact: true });
    await expect(button).toBeVisible();
    await page.screenshot({ path: 'proof/affiliate-partner-download-pdf.png' });
    const affiliateDownload = page.waitForEvent('download');
    await button.click();
    const downloaded = await affiliateDownload;
    assert.equal(downloaded.suggestedFilename(), 'affiliate-ph-preview.pdf');
    const affiliateText = (await pdfParse(readFileSync(await downloaded.path()))).text;
    assert.match(affiliateText, /Affiliate Partner Agreement PH/);
    assert.ok(affiliateText.replace(/\s+/g, ' ').includes(customName));
    assert.ok(affiliateText.replace(/\s+/g, ' ').includes('27 January 2027'), 'The edited effective date is missing from the downloaded PDF.');
    assert.equal(fixture('inspect').agreements, 0);
    console.log('Verified Affiliate Partner template and unsaved edits in downloaded PDF, with zero saved agreements.');
} catch (error) {
    throw new Error('Staging check failed at ' + step, { cause: error });
} finally {
    try { await browser?.close(); } finally { fixture('cleanup'); }
}
