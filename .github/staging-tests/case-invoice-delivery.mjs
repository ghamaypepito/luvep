import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFile, mkdir } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

await mkdir('proof', { recursive: true });
const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
const origin = 'https://staging.epathways.co.nz';
assert.equal(fixture.origin, origin);
const audit = () => JSON.parse(execFileSync('bash', [process.argv[3], 'audit'], { encoding: 'utf8', timeout: 20000 }));
const noEmail = (step, drafts) => {
    const state = audit();
    assert.equal(state.migrated, true);
    assert.equal(state.drafts, drafts, step);
    assert.equal(state.emails, 0, step);
    assert.equal(state.issued, 0, step);
    assert.equal(state.receivables, 0, step);
    console.log('PASS: ' + step + ' left zero emails, issued invoices, and receivables.');
};

const browser = await chromium.launch({ headless: false });
const page = await browser.newPage({ viewport: { width: 1350, height: 825 } });
const button = (name) => page.getByRole('button', { name, exact: true });
const base = '/admin/leads/' + fixture.leadId + '/invoice';
const responseTo = (path) => page.waitForResponse(response => new URL(response.url()).pathname === path);
const row = () => page.getByText(fixture.number + ' · ' + fixture.name, { exact: true }).locator('xpath=ancestor::li[1]');
const generate = async () => {
    const pending = responseTo(base + '/preview');
    await button('Generate invoice').click();
    const response = await pending;
    assert.equal(response.status(), 200);
    return response.text();
};
const save = async () => {
    await expect(button('Save as Draft')).toBeEnabled();
    const pending = responseTo(base + '/generate');
    await button('Save as Draft').click();
    const response = await pending;
    assert.equal(response.status(), 200);
    await expect(button('Verify & Email')).toBeEnabled();
};
const review = async () => {
    const pending = page.waitForResponse(response => new URL(response.url()).pathname.endsWith('/review'));
    await button('Verify & Email').click();
    const response = await pending;
    assert.equal(response.status(), 200);
    const data = await response.json();
    await expect(page.getByRole('dialog')).toBeVisible();
    await expect(page.getByRole('dialog').getByText(fixture.recipient, { exact: true })).toBeVisible();
    assert.equal(data.number, fixture.number);
    const pdf = await page.request.get(data.pdf_url);
    assert.equal(pdf.status(), 200);
    assert.equal(pdf.headers()['content-type'], 'application/pdf');
    return data;
};

let step = 'sign in';
try {
    await page.goto(origin + '/login');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await button('Login').click();
    await page.waitForURL(origin + '/portal/immigration/**');
    step = 'open invoice builder';
    const workspace = origin + '/portal/immigration/cases/invoice';
    assert.equal((await page.goto(workspace)).status(), 200);
    await button('New').click();
    await page.getByPlaceholder('Search a case…').fill(fixture.name);
    await page.getByRole('button', { name: new RegExp(fixture.name) }).click();
    await page.getByPlaceholder('INV-0117').fill(fixture.number);
    await page.getByPlaceholder('Description', { exact: true }).first().fill('STAGING QA initial service');
    await page.getByPlaceholder('0.00', { exact: true }).first().fill('25');

    step = 'generate';
    assert.match(await generate(), /STAGING QA initial service/);
    noEmail('Generate invoice', 0);
    await expect(button('Save as Draft')).toBeEnabled();
    const modal = page.getByRole('heading', { name: 'New invoice', exact: true }).locator('xpath=../..');
    const preview = page.frameLocator('iframe[title="Invoice preview"]');
    await expect(preview.getByText('TAX INVOICE', { exact: true })).toBeVisible();
    await modal.screenshot({
        path: 'proof/TKT-NTGWXN-01-New-Invoice-buttons.png',
        animations: 'disabled', mask: [preview.locator('.pay'), preview.locator('.tear')], maskColor: '#e5e7eb',
    });
    step = 'save draft';
    await save();
    noEmail('Save as Draft', 1);
    step = 'capture Verify & Email review';
    await review();
    await expect(button('Confirm & Email')).toBeEnabled({ timeout: 15000 });
    const dialog = page.getByRole('dialog', { name: 'Verify & Email' });
    const box = await dialog.boundingBox();
    assert.ok(box);
    // Use the PDF viewer controls to keep payment details below the visible area.
    await page.mouse.click(box.x + 32, box.y + 133);
    for (let i = 0; i < 5; i += 1) {
        await page.mouse.click(box.x + 425, box.y + 133);
    }
    await page.mouse.move(box.x + 10, box.y + 20);
    await dialog.screenshot({ path: 'proof/TKT-NTGWXN-02-Verify-and-Email-review.png', animations: 'disabled' });
    await button('Cancel').click();
    await expect(dialog).toHaveCount(0);
    noEmail('Capture review and cancel', 1);
    console.log('Captured both screenshots using test-only details.');
} catch (error) {
    console.error('Invoice screenshot capture failed at step: ' + step);
    throw error;
} finally {
    await browser.close();
}
