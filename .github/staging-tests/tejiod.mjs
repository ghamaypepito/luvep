import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
if (fixture.origin !== 'https://staging.epathways.co.nz') throw new Error('Expected staging');
const browser = await chromium.launch();
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
    page.setDefaultTimeout(15000);
    await page.goto(fixture.origin + '/family-interest');
    await page.getByText('Documents', { exact: true }).first().locator('..').getByRole('button').click();
    const uploads = page.getByRole('region', { name: 'Supporting document uploads' });
    await expect(uploads).toContainText('Whose document is this?');
    const owner = uploads.getByRole('combobox').nth(0);
    const type = uploads.getByRole('combobox').nth(1);
    const input = uploads.locator('input[type=file]');
    await expect(input).toBeDisabled();
    for (const [role, kind] of [['applicant', 'passport_pdf'], ['applicant', 'passport_bio_page'], ['sponsor', 'passport_pdf']]) {
        await owner.selectOption(role);
        await type.selectOption(kind);
        await input.setInputFiles({ name: 'Passport.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4 QA') });
    }
    await expect(uploads.getByRole('listitem')).toHaveCount(3);
    await uploads.screenshot({ path: 'proof/01-applicant-upload.png' });
    console.log('Captured labeled uploads with identical filenames.');

    await page.goto(fixture.origin + '/login');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');

    async function openDocuments(caseId) {
        await page.goto(fixture.origin + '/portal/immigration/cases/' + caseId + '/profile?tab=documents');
        await expect(page.getByText('Document checklist', { exact: true })).toBeVisible();
        await page.getByText('Identity', { exact: true }).click();
        await page.getByText('Other (no checklist match)', { exact: true }).click();
    }
    const row = label => page.getByRole('row').filter({ has: page.getByText(label, { exact: true }) });
    await openDocuments(fixture.cases.typed);
    await page.getByText(/^Sponsor documents$/i).click();
    for (const label of ['Passport (PDF)', 'Passport biographical page', 'Sponsor passport']) {
        await expect(row(label)).toContainText('Submitted');
        await expect(row(label)).toContainText('View');
    }
    await expect(page.getByText(/Child or other family member - /).first()).toBeVisible();
    await page.screenshot({ path: 'proof/02-converted-checklist.png', fullPage: true });
    console.log('Captured separate applicant and sponsor checklist rows.');

    await openDocuments(fixture.cases.legacy);
    await expect(row('Passport (PDF)')).toContainText('Not submitted');
    await expect(page.getByText('Passport.pdf', { exact: true }).first()).toBeVisible();
    await page.screenshot({ path: 'proof/03-legacy-staff-review.png', fullPage: true });
    console.log('Captured ambiguous legacy passports under Other after the repair command.');
} finally {
    await browser.close();
}

