import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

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
const page = await browser.newPage({ viewport: { width: 1440, height: 1080 } });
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
    data.hash = createHash('sha256').update(await pdf.body()).digest('hex');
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
    step = 'save draft';
    await save();
    noEmail('Save as Draft', 1);
    await button('Close').click();
    step = 'reopen and edit';
    await page.reload();
    await row().getByRole('button', { name: 'Open draft' }).click();
    await expect(page.getByPlaceholder('0.00', { exact: true }).first()).toHaveValue('25');
    await page.getByPlaceholder('Description', { exact: true }).first().fill('STAGING QA revised service');
    await page.getByPlaceholder('0.00', { exact: true }).first().fill('42');
    await expect(button('Verify & Email')).toBeDisabled();
    noEmail('Reopen and edit', 1);
    assert.match(await generate(), /STAGING QA revised service/);
    await save();
    noEmail('Save edited draft', 1);

    step = 'preview and cancel';
    const cancelled = await review();
    await button('Cancel').click();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    noEmail('Verify & Email then Cancel', 1);

    step = 'confirm once';
    const finalReview = await review();
    assert.equal(finalReview.hash, cancelled.hash);
    await expect(button('Confirm & Email')).toBeEnabled({ timeout: 15000 });
    const confirm = page.waitForResponse(response => new URL(response.url()).pathname.endsWith('/send'));
    await button('Confirm & Email').click();
    const sent = await confirm;
    assert.equal(sent.status(), 200);
    await expect(page.getByRole('dialog')).toHaveCount(0);
    const issued = audit();
    assert.equal(issued.drafts, 0);
    assert.equal(issued.issued, 1);
    assert.equal(issued.receivables, 1);
    assert.equal(issued.emails, 1);
    assert.equal(Number(issued.total), 42);
    const issuedPdf = await page.request.get(origin + '/admin/documents/' + issued.documentId + '/download');
    assert.equal(issuedPdf.status(), 200);
    assert.equal(createHash('sha256').update(await issuedPdf.body()).digest('hex'), finalReview.hash);
    assert.deepEqual(issued.recipients, [fixture.recipient]);

    step = 'duplicate confirmation';
    const original = sent.request();
    const headers = await original.allHeaders();
    const duplicate = await page.request.post(original.url(), {
        data: original.postDataJSON(),
        headers: { 'X-XSRF-TOKEN': headers['x-xsrf-token'], Accept: 'application/json' },
    });
    assert.equal(duplicate.status(), 422);
    assert.match(JSON.stringify(await duplicate.json()), /already been emailed/);
    console.log('PASS: Explicit confirmation issued the exact reviewed PDF and the repeated confirmation was rejected.');

    step = 'wait for staging mail worker';
    for (let i = 0; i < 30; i += 1) {
        const delivery = audit();
        assert.equal(delivery.emails, 1);
        if (delivery.statuses[0] === 'sent') {
            console.log('PASS: Staging recorded one email sent for ' + fixture.number);
            console.log('REVIEW_PDF_SHA256=' + finalReview.hash);
            break;
        }
        assert.notEqual(delivery.statuses[0], 'failed');
        if (i === 29) throw new Error('Staging mail worker did not report delivery in time.');
        await new Promise(resolve => setTimeout(resolve, 4000));
    }
} catch (error) {
    console.error('Invoice verification failed at step: ' + step);
    throw error;
} finally {
    await browser.close();
}
