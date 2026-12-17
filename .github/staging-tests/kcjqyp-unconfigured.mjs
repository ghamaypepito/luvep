import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync } from 'node:fs';
import { setTimeout as delay } from 'node:timers/promises';
import { chromium, expect } from '@playwright/test';

const run = process.env.QA_RUN;
assert.match(run, /^\d+-\d+$/);
const origin = 'https://staging.epathways.co.nz';
const fixtureSource = readFileSync('.github/staging-tests/kcjqyp-unconfigured.php');
const hash = createHash('sha256').update(readFileSync('app/Services/Immigration/InvoiceGenerator.php')).digest('hex');

const uiHash = createHash('sha256').update(readFileSync('resources/js/pages/portal/immigration/Engagement.jsx')).digest('hex');

function fixture(mode) {
    const remote = 'cd /var/www/epathways-staging && QA_MODE=' + mode + ' QA_RUN=' + run + ' QA_HASH=' + hash + ' QA_UI_HASH=' + uiHash + ' php';
    for (let retries = 0; ; retries++) {
        try {
            return JSON.parse(execFileSync('ssh', [
                '-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=18',
                process.env.STAGING_SSH_USER + '@' + process.env.STAGING_SSH_HOST, remote,
            ], { input: fixtureSource, encoding: 'utf8', stdio: ['pipe', 'pipe', 'inherit'] }));
        } catch (error) {
            if (error.status !== 255 || retries === 2) throw new Error('Staging fixture failed in ' + mode);
        }
    }
}

function inspectPdf(bytes, caseName, total) {
    assert.equal(bytes.subarray(0, 4).toString(), '%PDF');
    const contents = execFileSync('pdftotext', ['-layout', '-', '-'], { input: bytes, encoding: 'utf8' });
    const text = contents.replace(/\s+/g, ' ').toLowerCase();
    const applicantWords = caseName.toLowerCase().split(' ');
    assert.ok(applicantWords.every(word => text.includes(word)), 'PDF did not contain the synthetic applicant name.');
    assert.ok(text.includes('consulting and service fee'), 'PDF did not contain the consulting description.');
    assert.ok(text.includes('disbursement - inz'), 'PDF did not contain the INZ disbursement description.');
    assert.match(contents, total);
}

let browser;
let step = 'create staging fixtures';
let setup;
try {
    for (let attempt = 1; ; attempt++) {
        try {
            fixture('ready');
            break;
        } catch (error) {
            if (attempt === 4) throw error;
            await delay(15000);
        }
    }
    setup = fixture('setup');
    mkdirSync('proof', { recursive: true });
    browser = await chromium.launch();
    const page = await browser.newPage({ viewport: { width: 1620, height: 1100 } });
    step = 'staff sign-in';
    await page.goto(origin + '/login');
    await page.getByLabel('Your Email').fill(setup.email);
    await page.locator('input[type=password]').fill(setup.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');

    for (const [index, applicant] of setup.cases.entries()) {
        const path = '/portal/immigration/cases/engagement?case=' + applicant.id;
        step = 'open ' + applicant.name + ' engagement';
        await page.goto(origin + path);
        await expect(page.getByText(applicant.name, { exact: true }).first()).toBeVisible();
        const signer = page.locator('select').filter({ has: page.getByRole('option', { name: /Staging QA Adviser/ }) }).first();
        await signer.selectOption(String(setup.adviser));
        await page.getByRole('button', { name: /^Invoice Auto$/i }).click();
        const frame = page.frameLocator('iframe[title="Document preview"]');
        const service = frame.getByRole('row').filter({ hasText: 'Consulting and Service Fee' });
        const disbursement = frame.getByRole('row').filter({ hasText: 'Disbursement - INZ' });
        const total = applicant.total;
        step = 'verify the ' + applicant.name + ' HTML preview';
        await expect(service).toContainText(applicant.visa);
        await expect(service.getByRole('cell').last()).toHaveText(applicant.fee);
        await expect(disbursement.getByRole('cell').last()).toHaveText(applicant.disbursement);
        await expect(page.getByText(/Some applicant fees are unconfigured/)).toHaveCount(applicant.unconfigured ? 1 : 0);
        await expect(frame.getByRole('row').filter({ hasText: 'TOTAL NZD' }).getByRole('cell').last()).toHaveText(total);
        const totalPattern = total === '0.00' ? /TOTAL NZD\s+0\.00/ : /TOTAL NZD\s+180\.00/;
        const proofName = ['unconfigured-transfer', 'unconfigured-visitor', 'explicit-zero', 'positive-fee'][index];
        if (applicant.unconfigured) {
            const invoiceSpinner = page.locator('div:has(> svg.animate-spin):has(+ iframe[title="Document preview"])');
            await expect(invoiceSpinner).toHaveCount(0);
            await page.screenshot({ path: 'proof/' + proofName + '-preview.png' });
        }

        step = 'generate and inspect the ' + applicant.name + ' PDF';
        const generated = page.waitForResponse(r => r.url().endsWith('/engagement/prepare') && r.request().method() === 'POST');
        await page.getByRole('button', { name: 'Generate', exact: true }).click();
        const generatedResponse = await generated;
        assert.equal(generatedResponse.status(), 200);
        const pack = await generatedResponse.json();
        const invoice = pack.documents.find(d => d.type === 'invoice');
        assert.ok(invoice);
        const pdf = await page.request.get(origin + invoice.preview_url);
        assert.equal(pdf.status(), 200);
        await expect(page.getByRole('img', { name: /^Page 1 of/ })).toBeVisible();
        await expect(page.getByText('Loading PDF…', { exact: true })).toHaveCount(0);
        await page.screenshot({ path: 'proof/' + proofName + '-pdf.png' });
        inspectPdf(await pdf.body(), applicant.name, totalPattern);

        if (index === 0) {
            step = 'save and verify the corrected draft without emailing';
            const saved = page.waitForResponse(r => r.url().endsWith('/engagement/save') && r.request().method() === 'POST');
            await page.getByRole('button', { name: 'Save as Draft', exact: true }).click();
            assert.equal((await saved).status(), 200);
            await page.goto(origin + path);
            await expect(page.getByRole('heading', { name: 'Manage draft — ' + applicant.name })).toBeVisible();
            await page.getByRole('button', { name: /^Invoice Auto$/i }).click();
            const download = page.getByRole('link', { name: 'Download PDF', exact: true });
            const savedPdf = await page.request.get(new URL(await download.getAttribute('href'), origin).href);
            assert.equal(savedPdf.status(), 200);
            inspectPdf(await savedPdf.body(), applicant.name, totalPattern);
        }
        console.log('PASS: ' + applicant.name + ' preview and PDF show both rows and NZD ' + total);
    }
} catch (error) {
    console.error('Staging verification failed in ' + step + ': ' + error.name);
    console.error(error.message.split('\n')[0]);
    console.error(error.message.split('\n').filter(line => /Expected:|Received:|Locator:|strict mode/.test(line)).slice(0,8).join('\n'));
    process.exitCode = 1;
} finally {
    await browser?.close();
    if (setup) {
        try {
            fixture('cleanup');
        } catch {
            console.error('Staging QA cleanup failed.');
            process.exitCode = 1;
        }
    }
}
