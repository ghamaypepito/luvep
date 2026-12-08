import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const profile = fixture.origin + '/portal/education/leads/' + fixture.leadId + '?nav=students';
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1500, height: 950 }, timezoneId: 'Asia/Manila' });
page.setDefaultTimeout(16000);
const dialog = page.getByRole('dialog', { name: 'Add pathway' });
const trigger = page.getByRole('button', { name: 'Add pathway', exact: true });
const shot = (name) => dialog.screenshot({ path: 'proof/TKT-5F9XBP-' + name + '.png', animations: 'disabled' });
let step = 'sign in';
try {
    await page.goto(fixture.origin + '/login');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(fixture.origin + '/portal/education/**');
    await page.goto(profile);
    await expect(page).toHaveURL(profile);
    await expect(page.getByRole('heading', { name: 'Taylor Pathway Test', exact: true })).toBeVisible();

    step = 'select Emma in the English pathway form';
    await trigger.click();
    await dialog.getByLabel('Pathway', { exact: true }).selectOption('english');
    const adviser = dialog.getByLabel('Assigned adviser');
    assert.deepEqual(await adviser.locator('option').allTextContents(), ['Leave unassigned', 'Paula', 'Frank', 'DIY', 'Emma']);
    await adviser.selectOption('Emma');
    await expect(adviser).toHaveValue('Emma');
    await shot('01-emma-selected');
    await dialog.getByRole('button', { name: 'Add English pathway', exact: true }).click();
    await expect(dialog).toBeHidden();

    step = 'refresh and read the saved English assignment';
    await page.reload();
    await trigger.click();
    await dialog.getByLabel('Pathway', { exact: true }).selectOption('english');
    await expect(dialog.getByText('This client already has an active English pathway.', { exact: true })).toBeVisible();
    await expect(dialog.getByText('PTE Review', { exact: true })).toBeVisible();
    const saved = dialog.locator('dl > div').filter({ hasText: 'Assigned adviser' });
    await expect(saved.locator('dd')).toHaveText('Emma');
    await shot('02-emma-saved-after-refresh');
    console.log('Education staff selected Emma in Add pathway and confirmed the saved assignment after refresh.');
} catch (error) {
    console.error('Browser verification failed during ' + step + ': ' + error.name);
    if (step !== 'sign in') console.error(error.message);
    process.exitCode = 1;
} finally {
    await browser.close();
}