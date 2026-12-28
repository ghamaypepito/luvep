import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
if (fixture.origin !== 'https://staging.epathways.co.nz') throw new Error('Expected staging');
const browser = await chromium.launch();
try {
    const page = await browser.newPage({ viewport: { width: 1540, height: 1080 } });
    page.setDefaultTimeout(12000);
    page.setDefaultNavigationTimeout(30000);
    await page.goto(fixture.origin + '/login');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');
    console.log('Signed in to staging with the disposable staff account.');

    async function openDocuments(caseId) {
        await page.goto(fixture.origin + '/portal/immigration/cases/' + caseId + '/profile?tab=documents');
        await expect(page.getByText('Document checklist', { exact: true })).toBeVisible();
        await page.getByText('Identity', { exact: true }).click();
    }
    const fullPassport = () => page.getByRole('row').filter({ hasText: 'Passport (PDF)' });
    await openDocuments(fixture.cases.new);
    await expect(fullPassport()).toContainText('Passport.pdf');
    await expect(fullPassport()).toContainText('Submitted');
    const bio = page.getByRole('row').filter({ hasText: 'Passport biographical page' });
    await expect(bio).toContainText('Not submitted');
    await page.getByText('Other (no checklist match)', { exact: true }).click();
    const other = page.getByRole('row').filter({ has: page.getByText('Other supporting documents.pdf', { exact: true }) });
    await expect(other).toHaveCount(1);
    await page.screenshot({ path: 'proof/new-conversion.png', fullPage: true });
    console.log('Verified the new conversion and captured the checklist.');
    await other.getByTitle('More', { exact: true }).click();
    await page.getByRole('button', { name: 'Assign to checklist', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'Assign to checklist' });
    await expect(dialog).toBeVisible();
    await expect(dialog.getByLabel('Checklist item')).toContainText('Academic transcript');
    await page.screenshot({ path: 'proof/assign-to-checklist.png' });
    console.log('Captured the staff assignment dialog.');
    await dialog.getByLabel('Checklist item').selectOption('transcript');
    await dialog.getByRole('button', { name: 'Assign document', exact: true }).click();
    await expect(dialog).toHaveCount(0);
    await page.getByText('Education', { exact: true }).click();
    const transcript = page.getByRole('row').filter({ hasText: 'Academic transcript' });
    await expect(transcript).toContainText('Other supporting documents.pdf');
    await page.screenshot({ path: 'proof/assigned-document.png', fullPage: true });

    await openDocuments(fixture.cases.historical);
    await expect(fullPassport()).toContainText('Legacy Passport.pdf');
    await expect(fullPassport()).toContainText('Approved');
    await page.screenshot({ path: 'proof/historical-repair.png', fullPage: true });
    console.log('Captured the repaired historical checklist.');

    await page.goto(fixture.origin + '/portal/immigration/assessments');
    await page.getByPlaceholder('Search by name, email, phone, intake ID…').fill(fixture.code + '-Conflict');
    const conflict = page.getByText('The linked applicant details conflict with this assessment.', { exact: false });
    await expect(conflict).toBeVisible();
    await conflict.locator('..').screenshot({ path: 'proof/applicant-conflict.png' });
} finally {
    await browser.close();
}
