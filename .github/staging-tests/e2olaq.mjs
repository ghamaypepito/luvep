import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync } from 'node:fs';
import pdfParse from 'pdf-parse/lib/pdf-parse.js';
import { chromium, expect } from '@playwright/test';

const run = process.env.QA_RUN;
assert.match(run, /^\d+-\d+$/);
const origin = 'https://staging.epathways.co.nz';
const source = readFileSync('.github/staging-tests/e2olaq.php');
const hash = createHash('sha256').update(readFileSync('app/Services/Immigration/CaseSubmittedAssessments.php')).digest('hex');

function fixture(mode) {
    const command = 'cd /var/www/epathways-staging && QA_MODE=' + mode + ' QA_RUN=' + run + ' QA_HASH=' + hash + ' php';
    for (let attempt = 1; ; attempt++) {
        try {
            const output = execFileSync('ssh', ['-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=20',
                process.env.VPS_USER + '@' + process.env.VPS_HOST, command],
            { input: source, encoding: 'utf8', stdio: ['pipe', 'pipe', 'inherit'] });
            return JSON.parse(output);
        } catch (error) {
            if (error.status !== 255 || attempt === 3) throw new Error('Staging fixture failed during ' + mode);
        }
    }
}

let browser;
let step = 'prepare fixtures';
try {
    const data = fixture('setup');
    mkdirSync('proof', { recursive: true });
    browser = await chromium.launch({ channel: 'chrome' });
    const page = await browser.newPage({ viewport: { width: 1450, height: 960 } });
    step = 'sign into staging';
    await page.goto(origin + '/login');
    await page.getByLabel('Your Email').fill(data.adminEmail);
    await page.locator('input[type=password]').fill(data.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');

    for (const [id, type, sourceId, name] of [
        [data.freeId, 'free', data.freeId, 'Free Assessment VIF QA Family'],
        [data.studentId, 'student', data.intakeId, 'Student Assessment VIF QA Family'],
    ]) {
        step = 'verify ' + type + ' checklist and download';
        await page.goto(origin + '/portal/immigration/cases/' + id + '/profile?tab=documents');
        const group = page.getByRole('row').filter({ hasText: /Information Form|Immigration Team/ })
            .filter({ has: page.getByRole('button', { name: /Show\/hide every item/ }) }).first();
        await group.getByText(/^(Information Form|Immigration Team)$/).click();
        const row = page.getByRole('row').filter({ hasText: 'Student Visa Information Form' });
        await expect(row.getByText(type === 'free' ? 'Not submitted' : 'Submitted via Visa Assessment', { exact: true })).toBeVisible();
        const preview = page.getByRole('button', { name: 'Preview VIF', exact: true });
        await expect(preview).toHaveCount(1);
        await page.getByRole('heading', { name: 'Document checklist', exact: true }).scrollIntoViewIfNeeded();
        await page.screenshot({ path: 'proof/' + type + '-vif-in-case-documents.png' });
        await page.getByTitle('Download options', { exact: true }).click();
        const link = page.getByRole('link', { name: 'Download PDF', exact: true });
        await expect(link).toHaveAttribute('href', '/portal/immigration/intakes/' + type + '/' + sourceId + '/pdf');
        const event = page.waitForEvent('download');
        await link.click();
        const pdf = await event;
        const parsed = await pdfParse(readFileSync(await pdf.path()));
        assert.ok(parsed.text.replace(/\s+/g, ' ').toLowerCase().includes(name.toLowerCase()), 'PDF belongs to the correct test applicant');
        await preview.click();
        await expect(page.getByRole('heading', { name, exact: true }).last()).toBeVisible();
        await page.reload();
        if (type === 'free') await expect(preview).toHaveCount(1);
    }
    step = 'exclude drafts';
    await page.goto(origin + '/portal/immigration/cases/' + data.draftId + '/profile?tab=documents');
    await expect(page.getByRole('heading', { name: 'Document checklist', exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Preview VIF', exact: true })).toHaveCount(0);
    console.log('Verified older Free Assessment, recent Student Assessment, both PDFs, separate applicants sharing an email, and draft exclusion.');
} catch (error) {
    throw new Error('Staging verification failed at ' + step, { cause: error });
} finally {
    try { await browser?.close(); } finally { fixture('cleanup'); }
}
