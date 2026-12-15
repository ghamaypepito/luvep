import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const origin = 'https://staging.epathways.co.nz';
assert.equal(fixture.origin, origin);
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1600, height: 2000 }, timezoneId: 'Pacific/Auckland', locale: 'en-NZ' });
const errors = [];
page.on('pageerror', (error) => errors.push(error.name));
page.on('response', (response) => {
    if (response.url().startsWith(origin + '/portal/immigration/') && response.status() >= 500) errors.push(response.status());
});
const datePanel = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Visa decision dates', exact: true }) });
const approval = datePanel.getByLabel('Approval Date', { exact: true });
const expiry = datePanel.getByLabel('Expiry Date', { exact: true });
const decline = datePanel.getByLabel('Declined Date', { exact: true });
const save = datePanel.getByRole('button', { name: 'Save visa dates' });
let step = 'sign in with the staging Immigration Manager';

async function openCase(label) {
    await page.goto(origin + '/portal/immigration/cases/' + fixture.caseIds[label] + '/profile?tab=personal');
    await expect(page.getByRole('heading', { name: 'Personal details', exact: true })).toBeVisible();
}

async function saveDates() {
    await save.click();
    await expect(datePanel.getByRole('status')).toHaveText('Visa dates saved');
}

async function captureCase(label, stage, fileName) {
    const heading = page.getByRole('heading', { name: label + ' Staging Example', exact: true });
    await heading.evaluate((heading) => {
        for (let element = heading.parentElement; element; element = element.parentElement) {
            element.scrollTop = 0;
        }
    });
    const header = page.locator('section').filter({ has: heading });
    await expect(header.getByText(stage, { exact: true })).toBeInViewport();
    await expect(datePanel).toBeInViewport();
    await page.screenshot({ path: 'proof/' + fileName, animations: 'disabled' });
}

try {
    await page.goto(origin + '/login');
    await page.getByLabel('Your Email').fill(fixture.email);
    await page.locator('input[type=password]').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL((url) => url.pathname !== '/login');

    step = 'check that an in-progress case has no decision-date fields';
    await openCase('Lodged');
    await expect(datePanel).toHaveCount(0);

    step = 'validate, save and reload approval and expiry dates';
    await openCase('Approved');
    await expect(decline).toHaveCount(0);
    await expect(approval).toHaveValue('');
    await approval.fill(fixture.approval);
    await expiry.fill('2026-12-07');
    await save.click();
    await expect(datePanel.getByRole('alert')).toHaveText('The expiry date must be on or after the approval date.');
    await expiry.fill(fixture.expiry);
    await saveDates();
    await page.reload();
    await expect(approval).toHaveValue(fixture.approval);
    await expect(expiry).toHaveValue(fixture.expiry);
    step = 'capture the approval stage badge and date fields together';
    await captureCase('Approved', 'Approved Visa', '01-approved-visa.png');

    step = 'save and reload the decline date';
    await openCase('Declined');
    await expect(approval).toHaveCount(0);
    await expect(expiry).toHaveCount(0);
    await expect(decline).toHaveValue('');
    await decline.fill(fixture.decline);
    await saveDates();
    await page.reload();
    await expect(decline).toHaveValue(fixture.decline);
    step = 'capture the decline stage badge and date field together';
    await captureCase('Declined', 'Decline Visa', '02-declined-visa.png');
    assert.deepEqual(errors, []);
    console.log('Verified stage-specific fields, invalid expiry, saved dates after reload, and the undecided stage.');
} catch (error) {
    console.error('Staging visa date check failed when attempting to ' + step + '.');
    console.error(error.name);
    if (step.startsWith('capture')) console.error(error.message);
    process.exitCode = 1;
} finally {
    await browser.close();
}
