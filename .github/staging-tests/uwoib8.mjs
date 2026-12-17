import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const run = process.env.QA_RUN;
assert.match(run, /^\d+-\d+$/);
const origin = 'https://staging.epathways.co.nz';
const source = readFileSync('.github/staging-tests/uwoib8.php');
const hash = file => createHash('sha256').update(readFileSync(file)).digest('hex');
const serviceHash = hash('app/Services/AgentAgreementService.php');
const viewHash = hash('resources/views/agreements/affiliate-agreement.blade.php');

function fixture(mode) {
    const command = 'cd /var/www/epathways-staging && QA_MODE=' + mode + ' QA_RUN=' + run + ' QA_HASH=' + serviceHash + ' QA_VIEW_HASH=' + viewHash + ' php';
    for (let retry = 0; ; retry++) {
        try {
            return JSON.parse(execFileSync('ssh', [
                '-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=15',
                process.env.STAGING_SSH_USER + '@' + process.env.STAGING_SSH_HOST, command,
            ], { input: source, encoding: 'utf8', stdio: ['pipe', 'pipe', 'inherit'] }));
        } catch (error) {
            if (error.status !== 255 || retry === 2) throw new Error('Staging fixture failed in ' + mode);
        }
    }
}

const cases = [
    { key: 'affiliate-ph', label: 'Affiliate Partner Agreement PH', section: 'Student commissions (PhP)' },
    { key: 'affiliate-india', label: 'Affiliate Partner Agreement India', section: 'Student visa fee share (NZD)' },
    { key: 'interim-ph', label: 'Interim Affiliate Agreement PH', section: 'Student commissions (PhP)' },
    { key: 'interim-india', label: 'Interim Affiliate Agreement India', section: 'Student visa fee share (NZD)' },
];
let browser;
let step = 'setup';
try {
    const account = fixture('setup');
    assert.equal(account.origin, origin);
    mkdirSync('proof', { recursive: true });
    browser = await chromium.launch();
    const page = await browser.newPage({ viewport: { width: 1512, height: 1440 } });
    await page.goto(origin + '/login');
    await page.getByLabel('Your Email').fill(account.email);
    await page.locator('input[type=password]').fill(account.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');
    await page.goto(origin + '/admin/agents/' + account.id);
    await expect(page.getByRole('heading', { name: 'Example Affiliate Partner', exact: true })).toBeVisible();

    const picker = page.getByLabel('Agreement template');
    const frame = page.frameLocator('iframe[title="Agreement preview"]');
    for (const [index, option] of cases.entries()) {
        step = option.key + ' selector and preview';
        await page.getByRole('button', { name: index === 0 ? 'Generate Affiliate Partner Agreement' : 'New version', exact: true }).click();
        await expect(picker.locator('option')).toHaveText(cases.map(({ label }) => label));
        await picker.selectOption(option.key);
        await expect(frame.getByRole('heading', { name: option.label, exact: true })).toBeVisible();
        await expect(page.getByText(option.section, { exact: true })).toBeVisible();
        const india = option.key.endsWith('india');
        await expect(page.getByText(india ? 'Student commissions (PhP)' : 'Student visa fee share (NZD)', { exact: true })).toHaveCount(0);
        await page.getByLabel('Effective date', { exact: true }).fill('20 January 2027');
        await page.getByLabel('Passport number', { exact: true }).fill('QA-TEST-ONLY');
        await page.getByLabel('Address', { exact: true }).fill('Example City, ' + (india ? 'India' : 'Philippines'));
        if (india) {
            for (const [field, amounts] of [['Total fee', ['4,100', '3,100']], ['ePways share', ['2,400', '1,750']], ['Affiliate Partner share', ['1,700', '1,350']]]) {
                const inputs = page.getByLabel(field, { exact: true });
                await inputs.nth(0).fill('NZD ' + amounts[0]);
                await inputs.nth(1).fill('NZD ' + amounts[1]);
            }
        } else {
            await page.getByLabel('New Zealand – 1 to 5 students', { exact: true }).fill('PhP 11,000');
            await page.getByLabel('New Zealand – 6 or more students', { exact: true }).fill('PhP 21,000');
            await page.getByLabel('Australia students', { exact: true }).fill('As agreed in writing');
        }
        const verifyPreview = async () => {
            await expect(frame.getByRole('heading', { name: option.label, exact: true })).toBeVisible();
            await expect(frame.getByText(india ? 'NZD 1,700' : 'PhP 11,000', { exact: true })).toBeVisible();
            await expect(frame.getByText(/20 January 2027/)).toBeVisible();
            await expect.poll(() => frame.getByAltText('ePways').evaluate(img => img.naturalWidth)).toBeGreaterThan(0);
        };
        await verifyPreview();
        const screenshot = 'proof/' + (index + 1) + '-' + option.key;
        await page.screenshot({ path: screenshot + '.png' });
        step = option.key + ' draft persistence';
        await page.getByRole('button', { name: 'Save draft', exact: true }).click();
        await page.getByRole('button', { name: 'Edit draft', exact: true }).click();
        await expect(picker).toHaveValue(option.key);
        await expect(page.getByLabel('Passport number', { exact: true })).toHaveValue('QA-TEST-ONLY');
        await verifyPreview();

        step = option.key + ' PDF generation';
        await page.getByRole('button', { name: 'Generate PDF', exact: true }).click();
        await expect(page.getByRole('button', { name: 'New version', exact: true })).toBeVisible();
        const path = await page.getByRole('link', { name: 'Download', exact: true }).first().getAttribute('href');
        const response = await page.request.get(origin + path);
        assert.equal(response.status(), 200);
        const bytes = await response.body();
        assert.equal(bytes.subarray(0, 4).toString(), '%PDF');
        const pdfText = execFileSync('pdftotext', ['-', '-'], { input: bytes, encoding: 'utf8' }).replace(/\s+/g, ' ');
        assert.ok(pdfText.includes(option.label) && pdfText.includes(india ? 'NZD 1,700' : 'PhP 11,000'));
        assert.ok(pdfText.includes('20 January 2027') && pdfText.includes('Example Affiliate Partner'));
        const pages = execFileSync('pdfinfo', ['-'], { input: bytes, encoding: 'utf8' }).match(/^Pages:\s+(\d+)/m)?.[1];
        if (option.key.startsWith('interim-')) assert.equal(pages, '1');
        if (option.key === 'affiliate-ph') assert.equal(pdfText.split('PhP 21,000').length - 1, 2);
        console.log(option.label + ': selector, saved draft and generated PDF passed (' + pages + ' pages).');
    }
    step = 'four retained versions';
    assert.deepEqual(fixture('check'), cases.map(({ key }) => key));
} catch (error) {
    console.error('Staging check failed in ' + step + ': ' + error.name);
    console.error(String(error.message).split('\n').filter(line => /Expected:|Received:|strict mode|not found|retrieving/.test(line)).slice(0,5).join('\n'));
    process.exitCode = 1;
} finally {
    await browser?.close();
    try {
        fixture('cleanup');
    } catch {
        console.error('Staging QA cleanup failed.');
        process.exitCode = 1;
    }
}
