import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
if (fixture.origin !== 'https://luvep.com') throw new Error('Expected production');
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
    console.log('Signed in with the disposable production staff account.');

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
    await page.screenshot({ path: 'proof/live-new-conversion.png', fullPage: true });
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

    console.log('Verified the saved staff assignment without re-uploading.');
} finally {
    await browser.close();
}
