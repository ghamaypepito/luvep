import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const url = fixture.origin + '/portal/education/students?tab=english';
const browser = await chromium.launch();
const page = await browser.newPage({ timezoneId: 'Pacific/Auckland', locale: 'en-NZ', viewport: { width: 1680, height: 1050 } });
page.setDefaultTimeout(15000);
const table = page.getByRole('table').filter({ has: page.getByRole('columnheader', { name: 'Tutor', exact: true }) });
const row = table.getByRole('row').filter({
    has: page.locator('a[href="/portal/education/leads/' + fixture.leadId + '?nav=students"]'),
});
const form = page.getByRole('form', { name: 'English details' });
const sessions = form.getByRole('spinbutton');
const tutor = form.getByRole('combobox').nth(0);
const payment = form.getByRole('combobox').nth(1);
const save = form.getByRole('button', { name: 'Save English details' });
const screenshot = (locator, name) => locator.screenshot({ path: 'proof/TKT-R2VRT7-' + name + '.png', animations: 'disabled' });

async function findTestStudent() {
    await page.getByPlaceholder('Search name, school, intake…').fill(fixture.name);
    await expect(row).toBeVisible({ timeout: 15000 });
    await expect(table.locator('tbody tr')).toHaveCount(1);
}

let step = 'signing in';
try {
    await page.goto(fixture.origin + '/login');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(fixture.origin + '/portal/education/**');
    step = 'opening the English queue and filtering the test student';
    await page.goto(url);
    await findTestStudent();
    await expect(table.getByRole('columnheader', { name: 'Session #', exact: true })).toBeVisible();
    await expect(table.getByRole('columnheader', { name: 'Payment', exact: true })).toBeVisible();
    await expect(table.getByRole('columnheader', { name: 'Docs', exact: true })).toHaveCount(0);

    step = 'opening and saving the English details';
    await row.getByTitle('More actions').click();
    await page.getByRole('menu').getByText('Edit English details', { exact: true }).click();
    await expect(form).toBeVisible();
    await expect(sessions).toHaveValue('');
    await expect(tutor).toHaveValue('');
    await expect(payment).toHaveValue('');
    assert.deepEqual(await tutor.locator('option').allTextContents(), ['Not set', 'Paula', 'Frank', 'Frances', 'Emma']);
    assert.deepEqual(await payment.locator('option').allTextContents(), ['Not set', 'Review only', 'Review + exam']);
    await sessions.fill('6');
    await tutor.selectOption('Frances');
    await payment.selectOption('Review + exam');
    await save.click();
    await expect(row.getByRole('cell', { name: '6', exact: true })).toBeVisible();
    await expect(row.getByRole('cell', { name: 'Frances', exact: true })).toBeVisible();
    await expect(row.getByRole('cell', { name: 'Review + exam', exact: true })).toBeVisible();

    step = 'refreshing and reopening the English details';
    await page.reload();
    await findTestStudent();
    await expect(row.getByRole('cell', { name: '6', exact: true })).toBeVisible();
    await expect(row.getByRole('cell', { name: 'Frances', exact: true })).toBeVisible();
    await expect(row.getByRole('cell', { name: 'Review + exam', exact: true })).toBeVisible();
    await screenshot(table, '01-saved-english-student-row');
    await row.getByRole('button', { name: /^Edit sessions for / }).click();
    await expect(sessions).toHaveValue('6');
    await expect(tutor).toHaveValue('Frances');
    await expect(payment).toHaveValue('Review + exam');
    await expect(save).toBeDisabled();
    await screenshot(form, '02-reopened-english-details');
    await page.getByRole('button', { name: /^Educations+d+$/ }).click();
    await expect(page.getByRole('columnheader', { name: 'Docs', exact: true })).toBeVisible();
    await expect(page.getByRole('columnheader', { name: 'Session #', exact: true })).toHaveCount(0);
    console.log('English Session # edits persisted and Education retained Docs.');
} catch (error) {
    console.error('Staging check failed while ' + step + ': ' + error.name);
    if (step !== 'signing in') console.error(error.message);
    process.exitCode = 1;
} finally {
    await browser.close();
}
