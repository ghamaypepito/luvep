import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync } from 'node:fs';
import pdfParse from 'pdf-parse/lib/pdf-parse.js';
import { chromium, expect } from '@playwright/test';

const run = process.env.QA_RUN;
assert.match(run, /^\d+-\d+$/);
const origin = 'https://staging.epathways.co.nz';
const source = readFileSync('.github/staging-tests/klkt2m.php');
const hash = createHash('sha256').update(readFileSync('app/Services/AffiliateAgreementTemplates.php')).digest('hex');
const template = 'affiliate-corporate';
const company = 'Harbour Education QA Ltd';
const defaultTerms = readFileSync('resources/views/agreements/affiliate/corporate-commission-and-payment.txt', 'utf8').trim();
const editedClause = '7.1 For this staging test, commission is reviewed monthly and agreed in writing.';
const editedTerms = defaultTerms.replace(/^7\.1 .*$/m, editedClause);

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
    const context = await browser.newContext({ viewport: { width: 1520, height: 980 } });
    const page = await context.newPage();
    const preview = page.frameLocator('iframe[title="Agreement preview"]');
    const select = page.getByLabel('Agreement template');
    const editor = page.getByLabel('Section 7 terms');
    const defaultClause = defaultTerms.split(/\r?\n/)[0];

    step = 'staging sign-in';
    await page.goto(origin + '/login');
    await page.getByLabel('Your Email').fill(data.adminEmail);
    await page.locator('input[type=password]').fill(data.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');

    step = 'corporate defaults and identity';
    await page.goto(origin + '/admin/agents/' + data.agentId);
    await page.getByRole('button', { name: 'Generate Affiliate Partner Agreement', exact: true }).click();
    await select.selectOption(template);
    await expect(page.getByLabel('Company legal name')).toHaveValue(company);
    await expect(page.getByLabel('Citizenship', { exact: true })).toHaveCount(0);
    await expect(page.getByLabel('Passport number', { exact: true })).toHaveCount(0);
    await expect(editor).toHaveValue(defaultTerms);
    await expect(preview.locator('body')).toContainText(defaultClause);
    await expect(preview.locator('body')).toContainText('50% of Consultation Fee per enrolled student');
    await page.getByLabel('Effective date').fill('15 January 2027');
    await page.getByLabel('Country of registration').fill('United Arab Emirates');
    await page.getByLabel('Trade Licence Number').fill('QA-CORP-001');
    await page.getByLabel('Registered office address').fill('15 Example Street, Dubai');
    await page.getByLabel('Authorised representative name').fill('Jordan Taylor');
    await page.getByLabel('Authorised representative designation').fill('Managing Director');
    await expect(preview.getByText('15 Example Street, Dubai', { exact: false }).first()).toBeAttached();
    await preview.getByRole('heading', { name: 'Affiliate Partner Agreement - Corporate' }).evaluate(el => el.ownerDocument.defaultView.scrollTo(0, 0));
    await page.getByLabel('Effective date').evaluate(el => el.closest('div.overflow-y-auto')?.scrollTo(0, 0));
    await page.getByLabel('Effective date').scrollIntoViewIfNeeded();
    await page.screenshot({ path: 'proof/corporate-details.png' });

    step = 'editable Section 7 and Schedule A preview';
    await editor.fill(editedTerms);
    await page.getByLabel('Australia students').fill('QA Schedule A written terms');
    await expect(preview.locator('body')).toContainText(editedClause);
    await expect(preview.locator('body')).toContainText('7.9 Commission amounts are stated and paid');
    await expect(preview.locator('body')).toContainText('QA Schedule A written terms');
    await expect(preview.locator('body')).not.toContainText(defaultClause);
    await expect(preview.locator('body')).toContainText('For the Affiliate Partner (' + company + ')');
    await expect(preview.locator('body')).toContainText('Jordan Taylor');
    await editor.evaluate(el => { el.scrollTop = 0; });
    await editor.scrollIntoViewIfNeeded();
    await preview.getByRole('heading', { name: '7. Commission and Payment', exact: true }).evaluate(el => el.scrollIntoView({ block: 'start' }));
    await page.screenshot({ path: 'proof/corporate-editable-section-7.png' });

    step = 'download the edited preview PDF';
    const download = page.waitForEvent('download');
    await page.getByRole('button', { name: 'Download PDF', exact: true }).click();
    const downloaded = await download;
    assert.equal(downloaded.suggestedFilename(), 'affiliate-corporate-preview.pdf');
    const pdfText = (await pdfParse(readFileSync(await downloaded.path()))).text.replace(/\s+/g, ' ');
    for (const expected of [company, 'QA-CORP-001', editedClause, '7.9 Commission amounts', 'Jordan Taylor', 'QA Schedule A written terms']) {
        assert.ok(pdfText.includes(expected), 'PDF missing ' + expected);
    }
    assert.equal(fixture('inspect').count, 0);

    step = 'save, reopen and issue the synthetic draft';
    await page.getByRole('button', { name: 'Save draft', exact: true }).click();
    const editDraft = page.getByRole('button', { name: 'Edit draft', exact: true });
    await expect(editDraft).toBeVisible();
    const draft = fixture('inspect');
    assert.equal(draft.count, 1);
    assert.equal(draft.template, template);
    assert.equal(draft.draft, true);
    await editDraft.click();
    await expect(select).toHaveValue(template);
    await expect(editor).toHaveValue(editedTerms);
    await expect(page.getByLabel('Australia students')).toHaveValue('QA Schedule A written terms');
    await page.getByRole('button', { name: 'Generate PDF', exact: true }).click();
    await expect(page.getByRole('button', { name: 'New version', exact: true })).toBeVisible();
    assert.deepEqual(fixture('inspect'), { ...draft, draft: false });

    step = 'reuse the same template for a second company';
    await page.goto(origin + '/admin/agents/' + data.otherId);
    await page.getByRole('button', { name: 'Generate Affiliate Partner Agreement', exact: true }).click();
    await select.selectOption(template);
    await expect(page.getByLabel('Company legal name')).toHaveValue('Kauri Education QA Ltd');
    await expect(editor).toHaveValue(defaultTerms);
    await expect(preview.locator('body')).toContainText('Kauri Education QA Ltd');
    await expect(preview.locator('body')).not.toContainText(company);
    await select.selectOption('affiliate-ph');
    await expect(preview.getByRole('heading', { name: 'Affiliate Partner Agreement PH', exact: true })).toBeVisible();
    await expect(page.getByLabel('Citizenship', { exact: true })).toBeVisible();

    console.log('Verified the Corporate template with two synthetic companies, DOCX defaults, live Section 7 edits, PDF download, draft persistence, and issue. Checked the PH template too.');
} catch (error) {
    throw new Error('Staging check failed at ' + step, { cause: error });
} finally {
    try { await browser?.close(); } finally { fixture('cleanup'); }
}
