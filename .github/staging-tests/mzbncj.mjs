import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const workspace = fixture.origin + '/portal/immigration/employers';
const browser = await chromium.launch();
try {
    const page = await browser.newPage({ viewport: { width: 1500, height: 970 }, timezoneId: 'Pacific/Auckland' });
    page.setDefaultTimeout(18000);
    await page.goto(fixture.origin + '/login');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(fixture.origin + '/portal/immigration/**');

    const sendRequests = [];
    page.on('request', request => {
        if (request.method() === 'POST' && request.url().includes('/employers/composer/') && request.url().endsWith('/send')) {
            sendRequests.push(request.url());
        }
    });
    function pdfResponse(kind) {
        return page.waitForResponse(response => response.url().endsWith('/composer/' + kind + '/' + fixture.jobId + '/preview'));
    }
    for (const [kind, action, title, generate, field] of [
        ['engagement', 'New engagement', 'New engagement documents', 'Generate', 'Professional fee (NZD)'],
        ['invoice', 'New invoice', 'New invoice', 'Generate invoice', 'Unit price (NZD)'],
    ]) {
        const register = workspace + '/documents/' + kind;
        await page.goto(register);
        const employerMenu = page.getByRole('button', { name: 'Employer', exact: true }).locator('..');
        await expect(employerMenu.locator('a')).toHaveText(['List of Employers', 'Engagement', 'Invoice', 'INZ Forms']);
        await page.getByRole('button', { name: action, exact: true }).click();
        const composer = page.getByRole('dialog', { name: title, exact: true });
        await expect(composer).toBeVisible();
        await expect(page).toHaveURL(register);
        await composer.getByRole('textbox', { name: 'Employer and Job Check' }).fill(fixture.company);
        await composer.getByRole('button', { name: new RegExp(fixture.company) }).click();
        const amount = composer.getByLabel(field, { exact: true });
        await amount.fill('425.75');
        if (kind === 'engagement') {
            await composer.getByLabel('Signing adviser').selectOption(String(fixture.adviser));
            await composer.getByLabel('Include invoice with the Letter of Engagement').uncheck();
        } else {
            await composer.getByLabel('Description 1', { exact: true }).fill('Synthetic Job Check professional fee');
            await composer.getByLabel('Quantity', { exact: true }).fill('2');
        }

        const generated = pdfResponse(kind);
        await composer.getByRole('button', { name: generate, exact: true }).click();
        const response = await generated;
        assert.ok(response.ok(), 'PDF response status ' + response.status());
        assert.equal(response.headers()['content-type'], 'application/pdf');
        assert.equal((await response.body()).subarray(0, 5).toString(), '%PDF-');
        const preview = composer.getByRole('region', { name: kind === 'engagement' ? 'Agreement PDF preview' : 'Invoice PDF preview' });
        const canvas = preview.getByRole('img', { name: /^Page 1 of / });
        await expect(canvas).toBeVisible();
        await expect(preview.getByText('Loading PDF…', { exact: true })).toBeHidden();
        await expect.poll(() => canvas.evaluate(element => {
            const { data } = element.getContext('2d').getImageData(0, 0, element.width, element.height);
            for (let index = 0; index < data.length; index += 16) {
                if (data[index + 3] === 255 && data[index] < 100 && data[index + 1] < 100 && data[index + 2] < 100) return true;
            }
            return false;
        })).toBe(true);


        await composer.getByRole('button', { name: 'Save as Draft', exact: true }).click();
        await expect(composer.getByText('Draft saved.', { exact: true })).toBeVisible();
        await composer.getByRole('button', { name: 'Close', exact: true }).click();
        await page.reload();
        const draft = page.getByRole('listitem').filter({ hasText: fixture.company + ' · ' + fixture.role });
        await draft.getByRole('button', { name: 'Open draft', exact: true }).click();
        await expect(composer.getByLabel(field, { exact: true })).toHaveValue('425.75');
        await composer.getByRole('button', { name: 'Verify & Email', exact: true }).click();
        await expect(composer.getByRole('heading', { name: 'Review email' })).toBeVisible();
        const reviewText = await composer.getByRole('region', { name: 'Email review' }).innerText();
        if (!reviewText.split('\n').some(line => line.trim() === 'To ' + fixture.recipient)) {
            throw new Error('Staging email review did not match the approved test address.');
        }
        const attachments = composer.getByRole('heading', { name: 'PDF attachments' }).locator('..').getByRole('listitem');
        await expect(attachments).toHaveText([kind === 'engagement' ? 'Letter of Engagement' : 'Invoice']);
        await expect(composer.getByRole('button', { name: 'Send email' })).toBeEnabled();
        await expect(page).toHaveURL(register);
        const sending = page.waitForResponse(response => response.url().endsWith('/composer/' + kind + '/' + fixture.jobId + '/send'));
        await composer.getByRole('button', { name: 'Send email', exact: true }).click();
        const sent = await sending;
        if (!sent.ok()) throw new Error(kind + ' send returned HTTP ' + sent.status() + '.');
        await expect(page.getByRole('status').filter({ hasText: 'Documents emailed to the employer.' })).toBeVisible();
        console.log(action + ' rendered its PDF, reopened the saved draft, and the staging provider accepted its separate email.');
    }
    assert.equal(sendRequests.length, 2);
} finally {
    await browser.close();
}
