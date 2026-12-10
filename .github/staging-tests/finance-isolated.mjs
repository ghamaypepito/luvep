import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';
import assert from 'node:assert/strict';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
const url = 'http://127.0.0.1:19083';
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1600, height: 1100 } });
const errors = [];
page.on('pageerror', e => errors.push(e.name));
const exact = true;
const button = name => page.getByRole('button', { name, exact });
const form = name => page.getByRole('form', { name, exact });
const row = name => page.getByRole('row').filter({ hasText: name });
let step = 'login to isolated candidate';
try {
    await page.goto(url + '/login');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await button('Login').click();
    await page.waitForURL(url => !url.pathname.startsWith('/login'));

    step = 'Weekly Property Summary order, edit, archive and restore';
    await page.goto(url + '/portal/accommodation/finance/weekly-property-summary?week=' + fixture.previous);
    await expect(page.getByRole('heading', { name: 'Weekly Property Summary', exact }).last()).toBeVisible();
    const labels = await page.locator('tbody tr').allTextContents();
    const order = ['89C Archibald Road', '7/122 Archibald Road', '59B Wintere Road'].map(s => labels.findIndex(l => l.includes(s)));
    assert.ok(order[0] >= 0 && order[0] < order[1] && order[1] < order[2], JSON.stringify(order));
    await button('Add property').click();
    const add = form('Add property');
    await add.getByLabel('Existing property', { exact }).selectOption(String(fixture.extra));
    await add.getByRole('button', { name: 'Add property', exact }).click();
    await expect(row('Unlisted QA Property')).toBeVisible();
    const archibald = row('7/122 Archibald Road');
    await archibald.getByRole('button', { name: /^Edit / }).click();
    await form('Edit display name').getByLabel('Display name', { exact }).fill('Isolated QA Property');
    await form('Edit display name').getByRole('button', { name: 'Save display name', exact }).click();
    const edited = row('Isolated QA Property');
    await expect(edited).toBeVisible();
    await edited.getByRole('button', { name: /^Archive / }).click();
    await button('Confirm archive').click();
    await expect(edited).toHaveCount(0);
    await page.getByRole('link', { name: 'Archived properties', exact }).click();
    await expect(edited).toBeVisible();
    await expect(edited.getByLabel('Revenue for Isolated QA Property')).toHaveValue('187.52');
    await edited.getByRole('button', { name: /^Restore / }).click();
    await button('Restore property').click();
    await expect(edited).toHaveCount(0);
    await page.getByRole('link', { name: 'Active properties', exact }).click();
    await expect(edited).toBeVisible();

    step = 'Rent & Utilities effective week and archive history';
    await page.goto(url + '/portal/accommodation/rent-utilities?start=' + fixture.previous + '&weeks=3');
    const tenantName = 'Finance QA Tenant';
    const oldRow = row(tenantName);
    await expect(oldRow).toBeVisible();
    await expect(oldRow).toContainText(/177\.25/);
    await oldRow.getByRole('button', { name: 'Edit', exact }).click();
    const editor = form('Edit finance entry');
    await editor.getByLabel(/Effective week for a rate change/).fill(fixture.next);
    await editor.getByLabel('Weekly rent', { exact }).fill('460');
    await editor.getByLabel('Weekly utilities', { exact }).fill('60');
    await button('Save changes').click();
    await expect(editor).toHaveCount(0);
    await expect(oldRow).toContainText(/520(?:\.00)?/);
    await expect(oldRow).toContainText(/177\.25/);
    await oldRow.getByRole('button', { name: 'Archive', exact }).click();
    await button('Confirm archive').click();
    await expect(oldRow).toHaveCount(0);
    await button('View archived entries').click();
    await expect(oldRow).toContainText(/177\.25/);
    assert.deepEqual(errors, []);
    console.log('PASS: Pre-migration property and payment records survived, property order/edit/archive/restore passed, and the future rate preserved historical payment on archive.');
} catch (error) {
    console.error(step + ': ' + String(error.message).replaceAll(fixture.password, '[redacted]'));
    process.exitCode = 1;
} finally {
    await browser.close();
}
