import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
if (fixture.origin !== 'https://staging.epathways.co.nz') throw new Error('Expected staging');
const browser = await chromium.launch();
try {
    const page = await browser.newPage({ baseURL: fixture.origin, viewport: { width: 1500, height: 1100 } });
    page.setDefaultTimeout(15000);
    await page.goto(fixture.origin + '/login');
    await page.locator('#email').fill(fixture.staffEmail);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');
    await page.goto(fixture.origin + '/portal/immigration/cases/' + fixture.caseId + '/profile?tab=documents');
    await expect(page.getByText('Document checklist', { exact: true })).toBeVisible();
    for (const category of ['Identity', 'Education', 'Employment', 'Other (no checklist match)']) {
        await page.getByText(category, { exact: true }).click();
    }
    const row = label => page.getByRole('row').filter({ hasText: label });
    const menu = target => target.getByTitle('More', { exact: true }).click();
    const source = row('Passport (PDF)');
    const firstTarget = row('Academic transcript').filter({ hasNotText: 'Passport (PDF)' });
    await expect(source).toContainText('Academic transcript.pdf');
    await expect(source).toContainText('Approved');
    await expect(firstTarget).toContainText('Not submitted');
    await menu(source);
    const download = page.getByRole('link', { name: 'Download', exact: true });
    const assignButton = page.getByRole('button', { name: 'Assign to checklist', exact: true });
    await expect(assignButton).toBeVisible();
    await page.screenshot({ path: 'proof/01-identity-before.png', fullPage: true });
    const originalLink = await download.getAttribute('href');
    const originalFile = await page.request.get(originalLink);
    assert.equal(originalFile.status(), 200, 'The original attachment should download for the test admin');
    await assignButton.click();
    const dialog = page.getByRole('dialog', { name: 'Assign to checklist' });
    await dialog.getByLabel('Checklist item').selectOption('transcript');
    await dialog.screenshot({ path: 'proof/02-assign-to-education.png' });
    await dialog.getByRole('button', { name: 'Assign document', exact: true }).click();
    await expect(dialog).toBeHidden();
    await expect(source).toContainText('Not submitted');
    await expect(firstTarget).toContainText('Academic transcript.pdf');
    await expect(firstTarget).toContainText('Approved');
    await expect(firstTarget).toContainText('Immigration QA Reviewer');
    await expect(firstTarget).toContainText('Synthetic review note');
    await page.screenshot({ path: 'proof/03-education-after.png', fullPage: true });
    console.log('Verified that the approved upload moved from Identity to Education with its reviewer.');

    await menu(firstTarget);
    await expect(download).toHaveAttribute('href', originalLink);
    const [movedFile] = await Promise.all([page.waitForEvent('download'), download.click()]);
    assert.deepEqual(readFileSync(await movedFile.path()), await originalFile.body());
    await firstTarget.getByRole('button', { name: 'View', exact: true }).click();
    const preview = page.locator('iframe[title="Academic transcript.pdf"]');
    await expect(preview).toBeVisible();
    const inlineFile = await page.request.get(await preview.getAttribute('src'));
    assert.equal(inlineFile.status(), 200, 'The reassigned attachment should open inline');
    assert.deepEqual(await inlineFile.body(), await originalFile.body());
    await page.keyboard.press('Escape');

    async function move(from, destination) {
        await menu(from);
        await assignButton.click();
        await dialog.getByLabel('Checklist item').selectOption(destination);
        await dialog.getByRole('button', { name: 'Assign document', exact: true }).click();
        await expect(dialog).toBeHidden();
    }
    const pendingSource = row('Passport biographical page');
    await expect(pendingSource).toContainText('Under review');
    await move(pendingSource, 'education_certs');
    await expect(pendingSource).toContainText('Not submitted');
    await expect(row('Education certificates').filter({ hasNotText: 'Passport biographical page' })).toContainText('Under review');
    await move(row('CV.pdf'), 'cv');
    await expect(row('Updated CV')).toContainText('CV.pdf');
    await expect(row('Updated CV')).toContainText('Submitted');
    console.log('Verified identical download bytes, an under-review move, and assignment from Other.');
} finally {
    await browser.close();
}
