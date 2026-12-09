import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const workspace = fixture.origin + '/portal/immigration/employers';
const register = workspace + '/documents/engagement';
const sendPath = workspace + '/composer/engagement/' + fixture.jobId + '/send';
const browser = await chromium.launch();
try {
    const page = await browser.newPage({ viewport: { width: 1500, height: 970 }, timezoneId: 'Pacific/Auckland' });
    page.setDefaultTimeout(18000);
    let sends = 0;
    await page.route('**/employers/composer/*/*/send', route => {
        if (route.request().method() !== 'POST' || route.request().url() !== sendPath || sends) return route.abort();
        sends += 1;
        return route.continue();
    });
    await page.goto(fixture.origin + '/login');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(fixture.origin + '/portal/immigration/**');
    await page.goto(register);
    await page.getByRole('button', { name: 'New engagement', exact: true }).click();
    const composer = page.getByRole('dialog', { name: 'New engagement documents', exact: true });
    await composer.getByRole('textbox', { name: 'Employer', exact: true }).fill(fixture.company);
    await composer.getByRole('button', { name: new RegExp(fixture.company + '.*Job Check · ' + fixture.role) }).click();
    await composer.getByLabel('Signing adviser').selectOption(String(fixture.adviser));
    await composer.getByLabel('Professional fee (NZD)', { exact: true }).fill('425.75');

    const documents = composer.getByRole('group', { name: 'Documents to include' });
    await expect(documents.getByRole('checkbox', { name: 'Include Written Agreement (required)' })).toBeChecked();
    await expect(documents.getByRole('checkbox', { name: 'Include Invoice' })).toBeChecked();
    for (const [button, title] of [['Preview Written Agreement', 'Agreement PDF preview'], ['Preview Invoice', 'Invoice PDF preview']]) {
        const generated = page.waitForResponse(response => response.url() === workspace + '/composer/engagement/' + fixture.jobId + '/preview');
        await documents.getByRole('button', { name: button, exact: true }).click();
        const response = await generated;
        assert.ok(response.ok());
        assert.equal(response.headers()['content-type'], 'application/pdf');
        assert.equal((await response.body()).subarray(0, 5).toString(), '%PDF-');
        await expect(composer.getByRole('region', { name: title }).getByRole('img', { name: /^Page 1 of / })).toBeVisible();
    }
    await composer.getByRole('button', { name: 'Save as Draft', exact: true }).click();
    await expect(composer.getByText('Draft saved.', { exact: true })).toBeVisible();
    await composer.getByRole('button', { name: 'Verify & Email', exact: true }).click();
    await expect(composer.getByRole('heading', { name: 'Review email' })).toBeVisible();
    const reviewText = await composer.getByRole('region', { name: 'Email review' }).innerText();
    if (!reviewText.split('\n').some(line => line.trim() === 'To ' + fixture.recipient)) {
        throw new Error('Staging email review did not match the approved test address.');
    }
    const attachments = composer.getByRole('heading', { name: 'PDF attachments' }).locator('..').getByRole('listitem');
    await expect(attachments).toHaveText(['Letter of Engagement', 'Invoice']);
    assert.equal(sends, 0);
    const sending = page.waitForResponse(response => response.url() === sendPath && response.request().method() === 'POST');
    await composer.getByRole('button', { name: 'Send email', exact: true }).click();
    const sent = await sending;
    if (!sent.ok()) throw new Error('Combined engagement send returned HTTP ' + sent.status() + '.');
    await expect(page.getByRole('status').filter({ hasText: 'Documents emailed to the employer.' })).toBeVisible();
    assert.equal(sends, 1);
    console.log('Staging accepted one engagement email with both selected PDF attachments.');
} finally {
    await browser.close();
}
