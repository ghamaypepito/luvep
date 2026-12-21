import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const run = process.env.QA_RUN;
assert.match(run, /^\d+-\d+$/);
const origin = 'https://staging.epathways.co.nz';
const source = readFileSync('.github/staging-tests/tbwfxi.php');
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
    browser = await chromium.launch();
    const context = await browser.newContext({ viewport: { width: 1520, height: 970 } });
    const page = await context.newPage();
    step = 'staging sign-in';
    await page.goto(origin + '/login');
    await page.getByLabel('Your Email').fill(data.adminEmail);
    await page.locator('input[type=password]').fill(data.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');

    for (const [name, type] of [['proposal', 'proposal_offshore_arp'], ['agreement', 'consultancy_offshore_arp']]) {
        step = name + ' editor';
        await page.goto(origin + '/admin/leads/proposals-agreements');
        if (name === 'agreement') await page.getByRole('button', { name: /^Agreements/ }).click();
        await page.getByRole('button', { name: 'New document', exact: true }).click();
        const modal = page.getByRole('heading', { name: 'New proposal or agreement' }).locator('../../../..');
        await modal.getByPlaceholder('Search name, email or LP ID…').fill(data.leadName);
        await modal.getByRole('button', { name: new RegExp(data.leadName) }).click();
        const category = modal.locator('select').filter({ has: page.locator('option[value=offshore]') });
        await category.selectOption('offshore');
        const documentType = modal.locator('select').filter({ has: page.locator('option[value="' + type + '"]') });
        await documentType.selectOption({ label: 'Standard Offshore ARP' });
        await expect(modal.getByLabel('Account currency')).toHaveValue('AED');
        await expect(modal.getByLabel('IBAN')).not.toHaveValue('');
        for (const bank of ['ANZ', 'BPI', 'RCBC', 'Other']) {
            await expect(modal.getByRole('button', { name: bank, exact: true })).toHaveCount(0);
        }
        await expect(modal.getByText(/add ARP’s representative/i)).toHaveCount(0);
        await modal.getByLabel('Routing code').fill('808610099');
        if (name === 'proposal') {
            await modal.getByPlaceholder('Search title, school, location or level…').fill(data.programName);
            await modal.getByRole('button', { name: new RegExp(data.programName) }).click();
            await modal.getByRole('button', { name: 'Preview proposal', exact: true }).click();
        } else {
            await modal.getByLabel('Package fee').fill('0');
        }
        step = name + ' preview';
        const iframe = modal.locator('iframe[title="Document preview"]');
        const preview = page.frameLocator('iframe[title="Document preview"]');
        await expect(preview.getByText('Alan Palma', { exact: true })).toHaveCount(1);
        await expect(preview.getByText('808610099', { exact: true })).toHaveCount(1);
        await expect(preview.locator('img[src*="arp-offshore-logo.png"]')).toHaveCount(1);
        await expect(preview.locator('body')).not.toContainText(/ePathways|ARP QA Staff/);
        const previewURL = await iframe.getAttribute('src');
        const document = await context.newPage();
        await document.goto(new URL(previewURL, origin).href);
        await document.locator('img[src*="arp-offshore-logo.png"]').evaluate(img => img.decode());
        await document.screenshot({ path: 'proof/arp-' + name + '-preview.png', fullPage: true });
        await document.close();
        await page.screenshot({ path: 'proof/arp-' + name + '-editor.png' });

        step = name + ' PDF';
        const downloaded = page.waitForEvent('download');
        await modal.getByRole('button', { name: 'Download PDF', exact: true }).click();
        const text = execFileSync('pdftotext', [await (await downloaded).path(), '-'], { encoding: 'utf8' });
        for (const expected of ['ARP Smart Migration Consultancy LLC', 'Alan Palma', '808610099', 'AED']) {
            assert.ok(text.replace(/\s+/g, ' ').includes(expected), name + ' PDF is missing ' + expected);
        }
        assert.doesNotMatch(text, /ePathways|ARP QA Staff/i);
        console.log('Verified ARP ' + name + ' editor, preview, and PDF with linked Alan Palma and an edited ARP routing code.');
    }
} catch (error) {
    throw new Error('Staging check failed at ' + step, { cause: error });
} finally {
    try { await browser?.close(); } finally { fixture('cleanup'); }
}
