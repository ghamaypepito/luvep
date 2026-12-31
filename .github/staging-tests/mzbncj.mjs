import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const workspace = fixture.origin + '/portal/immigration/employers';
const browser = await chromium.launch({ channel: 'chromium' });
try {
    const page = await browser.newPage({ viewport: { width: 1500, height: 970 }, timezoneId: 'Pacific/Auckland' });
    page.setDefaultTimeout(18000);
    await page.goto(fixture.origin + '/login');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');

    const sendRequests = [];
    await page.route('**/employers/composer/*/*/send', route => {
        sendRequests.push(route.request().url());
        return route.abort();
    });
    await page.route('**/admin/leads/*/**/send', route => {
        sendRequests.push(route.request().url());
        return route.abort();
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
        await composer.getByRole('textbox', { name: 'Employer' }).fill(fixture.company);
        await composer.getByRole('button', { name: new RegExp(fixture.company + '.*Job Check · ' + fixture.role) }).click();
        const amount = composer.getByLabel(field, { exact: true });
        await amount.fill('425.75');
        const documents = composer.getByRole('group', { name: 'Documents to include' });
        if (kind === 'engagement') {
            await composer.getByLabel('Signing adviser').selectOption(String(fixture.adviser));
            const agreement = documents.getByRole('checkbox', { name: 'Include Written Agreement (required)' });
            const invoice = documents.getByRole('checkbox', { name: 'Include Invoice' });
            await expect(agreement).toBeChecked();
            await expect(agreement).toBeDisabled();
            await expect(invoice).toBeChecked();
            await invoice.uncheck();
            await expect(documents.getByRole('button', { name: 'Preview Invoice', exact: true })).toBeDisabled();
            await invoice.check();
            await expect(documents.getByRole('button', { name: 'Preview Invoice', exact: true })).toBeEnabled();
        } else {
            await expect(documents).toHaveCount(0);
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
        await composer.screenshot({ path: 'proof/TKT-MZBNCJ-' + kind + '-preview.png', animations: 'disabled' });

        await composer.getByRole('button', { name: 'Save as Draft', exact: true }).click();
        await expect(composer.getByText('Draft saved.', { exact: true })).toBeVisible();
        await composer.getByRole('button', { name: 'Close', exact: true }).click();
        await page.reload();
        const draft = page.getByRole('listitem').filter({ hasText: fixture.company + ' · ' + fixture.role });
        await draft.getByRole('button', { name: 'Open draft', exact: true }).click();
        await expect(composer.getByLabel(field, { exact: true })).toHaveValue('425.75');
        if (kind === 'engagement') await expect(documents.getByRole('checkbox', { name: 'Include Invoice' })).toBeChecked();
        await composer.getByRole('button', { name: 'Verify & Email', exact: true }).click();
        await expect(composer.getByRole('heading', { name: 'Review email' })).toBeVisible();
        await expect(composer.getByText(fixture.recipient, { exact: false })).toBeVisible();
        const labels = kind === 'engagement' ? ['Letter of Engagement', 'Invoice'] : ['Invoice'];
        const attachments = composer.getByRole('heading', { name: 'PDF attachments', includeHidden: true }).locator('..').getByRole('listitem');
        await expect(attachments).toHaveText(labels);
        await expect(composer.getByRole('button', { name: 'Send email' })).toBeEnabled();
        await expect(page).toHaveURL(register);
        const body = composer.frameLocator('iframe[title="Employer email preview"]');
        await expect(body.getByText('Hello ' + fixture.company + ',', { exact: true })).toBeVisible();
        for (const label of labels) {
            await composer.getByRole('button', { name: 'Preview email attachment: ' + label, exact: true }).click();
            const attachment = composer.getByRole('region', { name: label + ' attachment preview', exact: true });
            await expect(attachment.getByRole('img', { name: /^Page 1 of / })).toBeVisible();
            await expect(attachment.getByText('Loading PDF…', { exact: true })).toBeHidden();
            const pdfUrl = await attachment.getByRole('link', { name: 'Download PDF' }).getAttribute('href');
            const download = await page.request.get(new URL(pdfUrl, fixture.origin).href);
            assert.equal(download.status(), 200);
            assert.match(download.headers()['content-disposition'], /^attachment/);
            assert.equal((await download.body()).subarray(0, 5).toString(), '%PDF-');
        }
        await composer.screenshot({ path: 'proof/TKT-MZBNCJ-' + kind + '-review.png', animations: 'disabled' });
        console.log(action + ' stayed on its register, reopened its saved draft, and showed the expected email message and PDF previews.');
    }

    const casePath = '/admin/leads/' + fixture.caseId;
    const csrf = (await page.context().cookies(fixture.origin)).find(cookie => cookie.name === 'XSRF-TOKEN');
    assert.ok(csrf);
    const prepared = await page.request.post(fixture.origin + casePath + '/engagement/prepare', {
        data: { engagement_type: 'immigration_advice', signer_id: fixture.adviser, types: ['written_agreement', 'invoice'], include_gst: true },
        headers: { Accept: 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(csrf.value) },
    });
    assert.equal(prepared.status(), 200, 'Preflight Case engagement document pack');
    const pack = await prepared.json();
    for (const type of ['written_agreement', 'invoice']) {
        const document = pack.documents.find(row => row.type === type);
        assert.ok(document?.preview_url, 'Case pack contains ' + type);
        const pdf = await page.request.get(new URL(document.preview_url, fixture.origin).href);
        assert.equal(pdf.status(), 200);
        assert.equal((await pdf.body()).subarray(0, 5).toString(), '%PDF-');
    }
    await page.goto(fixture.origin + '/portal/immigration/cases/invoice');
    await page.getByRole('button', { name: 'New', exact: true }).click();
    await page.getByPlaceholder('Search a case…', { exact: true }).fill(fixture.caseRef);
    await page.getByRole('button', { name: new RegExp(fixture.identifier) }).click();
    await page.getByRole('button', { name: 'Generate invoice', exact: true }).click();
    await expect(page.frameLocator('iframe[title="Invoice preview"]').locator('tr.total')).toContainText('TOTAL NZD');
    const [saved] = await Promise.all([
        page.waitForResponse(response => response.url().endsWith(casePath + '/invoice/generate') && response.request().method() === 'POST'),
        page.getByRole('button', { name: 'Save as Draft', exact: true }).click(),
    ]);
    assert.equal(saved.status(), 200, 'Case invoice draft saves');
    await page.getByRole('button', { name: 'Verify & Email', exact: true }).click();
    const caseReview = page.getByRole('dialog', { name: 'Verify & Email', exact: true });
    await expect(caseReview.getByText(fixture.caseEmail, { exact: true })).toBeVisible();
    const casePdfUrl = await caseReview.locator('iframe[title="Invoice PDF to email"]').getAttribute('src');
    const casePdf = await page.request.get(new URL(casePdfUrl, fixture.origin).href);
    assert.equal(casePdf.status(), 200);
    assert.equal((await casePdf.body()).subarray(0, 5).toString(), '%PDF-');
    await expect(caseReview.getByRole('button', { name: 'Confirm & Email', exact: true })).toBeVisible();
    await caseReview.screenshot({ path: 'proof/TKT-MZBNCJ-case-invoice-review.png', animations: 'disabled' });
    console.log('Case comparison generated the agreement and invoice pack, then saved and opened a separate Case invoice email review.');
    assert.deepEqual(sendRequests, []);
} finally {
    await browser.close();
}
