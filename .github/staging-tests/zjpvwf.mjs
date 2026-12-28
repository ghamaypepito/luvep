import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const browser = await chromium.launch();
try {
    const page = await browser.newPage({ baseURL: fixture.origin, viewport: { width: 1024, height: 1240 } });
    page.setDefaultTimeout(15000);
    await page.goto('/login');
    await page.locator('#email').fill(fixture.staffEmail);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');
    const base = '/admin/leads/' + fixture.caseId;
    const preview = base + '/generate/engage_invoice/preview?engagement_type=immigration_advice';
    await page.goto(preview + '&include_gst=1');
    await expect(page.locator('tr.included-gst')).toContainText('Includes GST (15%)');
    await expect(page.locator('tr.included-gst td').last()).toHaveText('270.00');
    await expect(page.locator('tr.total')).toContainText('TOTAL NZD');
    await expect(page.locator('tr.included-gst + tr.total td').last()).toHaveText('3,700.00');
    await expect(page.locator('table.items')).toContainText('2,070.00');
    await expect(page.locator('table.items')).toContainText('1,630.00');
    await page.locator('body').screenshot({ path: 'proof/01-invoice-preview-gst.png' });
    console.log('Verified the invoice preview shows NZD 270.00 included GST and a NZD 3,700.00 total.');

    await page.goto(preview + '&include_gst=0');
    await expect(page.locator('tr.included-gst')).toHaveCount(0);
    await expect(page.locator('tr.total td').last()).toHaveText('3,430.00');

    const csrf = (await page.context().cookies(fixture.origin)).find(cookie => cookie.name === 'XSRF-TOKEN');
    assert.ok(csrf, 'Expected a CSRF cookie after staff sign-in');
    const prepared = await page.request.post(base + '/engagement/prepare', {
        data: { engagement_type: 'immigration_advice', signer_id: fixture.adviserId, types: ['written_agreement', 'invoice'], include_gst: true },
        headers: { Accept: 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(csrf.value) },
    });
    assert.equal(prepared.status(), 200, 'Prepare the synthetic engagement without sending it');
    const pack = await prepared.json();
    assert.equal(pack.total, 3700);
    const invoice = pack.documents.find(document => document.type === 'invoice');
    assert.ok(invoice);
    const downloaded = await page.request.get(invoice.preview_url + '?download=1');
    assert.equal(downloaded.status(), 200);
    assert.match(downloaded.headers()['content-disposition'], /^attachment/);
    const pdf = join(process.env.RUNNER_TEMP, 'zjpvwf-invoice.pdf');
    writeFileSync(pdf, await downloaded.body(), { mode: 0o600 });
    const contents = execFileSync('pdftotext', ['-layout', pdf, '-'], { encoding: 'utf8' });
    assert.match(contents, /Includes GST \(15%\)\s+270\.00\s+TOTAL NZD\s+3,700\.00/);
    assert.match(contents, /TOTAL NZD\s+3,700\.00/);
    assert.match(contents, /2,070\.00/);
    assert.match(contents, /1,630\.00/);
    assert.match(contents, /PAYMENT ADVICE/);
    assert.match(execFileSync('pdfinfo', [pdf], { encoding: 'utf8' }), /^Pages:\s+1$/m);
    execFileSync('pdftoppm', ['-png', '-scale-to', '1500', '-f', '1', '-l', '1', '-singlefile', pdf, 'proof/02-downloaded-invoice-pdf']);
    console.log('Verified the generated download matches the preview and the no-GST preview omits the disclosure.');

    await page.goto(preview.replace(base, '/admin/leads/' + fixture.familyId) + '&include_gst=1');
    await expect(page.locator('.applicant-head')).toHaveCount(2);
    await expect(page.locator('tr.included-gst td').last()).toHaveText('540.00');
    await expect(page.locator('tr.included-gst + tr.total td').last()).toHaveText('7,400.00');
    console.log('Verified placement and totals in the grouped family invoice preview.');

    await page.setViewportSize({ width: 1500, height: 1240 });
    for (const [workspace, route] of [['case', '/portal/immigration/cases/invoice'], ['finance', '/portal/finance/invoice']]) {
        await page.goto(route);
        await page.getByRole('button', { name: 'New', exact: true }).click();
        await page.getByPlaceholder('Search a case…', { exact: true }).fill(fixture.caseReference);
        await page.getByRole('button', { name: /Invoice QA Example/ }).click();
        await page.locator('select').filter({ has: page.locator('option[value="incl"]') }).selectOption('incl');
        const gstFlags = page.getByRole('checkbox', { name: 'Amount already includes GST', exact: true });
        await expect(gstFlags).toHaveCount(2);
        await expect(gstFlags.nth(0)).toBeChecked();
        await expect(gstFlags.nth(1)).not.toBeChecked();
        await page.getByPlaceholder('INV-0117', { exact: true }).fill('QA-' + workspace[0] + '-' + fixture.code.slice(-12));
        await page.getByRole('button', { name: 'Generate invoice', exact: true }).click();
        const frame = page.frameLocator('iframe[title="Invoice preview"]');
        await expect(frame.locator('tr.included-gst td').last()).toHaveText('270.00');
        await expect(frame.locator('tr.included-gst + tr.total td').last()).toHaveText('3,700.00');
        await expect(page.getByRole('button', { name: 'Save as Draft', exact: true })).toBeEnabled();
        await page.screenshot({ path: 'proof/03-' + workspace + '-invoice-preview.png' });
        console.log('Verified ' + workspace + ' workspace shows NZD 270.00 GST included and NZD 3,700.00 total.');

        const [savedDraft] = await Promise.all([
            page.waitForResponse(response => response.url().endsWith(base + '/invoice/generate') && response.request().method() === 'POST'),
            page.getByRole('button', { name: 'Save as Draft', exact: true }).click(),
        ]);
        assert.equal(savedDraft.status(), 200);
        const draft = await savedDraft.json();
        assert.equal(draft.options.items[0].includes_gst, true);
        assert.equal(draft.options.items[1].includes_gst, false);
        const review = await page.request.get(base + '/invoice/drafts/' + draft.draft_key + '/review?revision=' + draft.revision, {
            headers: { Accept: 'application/json' },
        });
        assert.equal(review.status(), 200);
        const draftPdf = await page.request.get((await review.json()).pdf_url);
        assert.equal(draftPdf.status(), 200);
        const savedPdf = join(process.env.RUNNER_TEMP, 'zjpvwf-' + workspace + '-invoice.pdf');
        writeFileSync(savedPdf, await draftPdf.body(), { mode: 0o600 });
        const savedText = execFileSync('pdftotext', ['-layout', savedPdf, '-'], { encoding: 'utf8' });
        assert.match(savedText, /Includes GST \(15%\)\s+270\.00\s+TOTAL NZD\s+3,700\.00/);
        assert.match(savedText, /TOTAL NZD\s+3,700\.00/);
        assert.match(savedText, /PAYMENT ADVICE/);
        assert.match(execFileSync('pdfinfo', [savedPdf], { encoding: 'utf8' }), /^Pages:\s+1$/m);
        execFileSync('pdftoppm', ['-png', '-scale-to', '1500', '-f', '1', '-l', '1', '-singlefile', savedPdf, 'proof/04-' + workspace + '-invoice-pdf']);
        console.log('Verified ' + workspace + ' draft PDF shows NZD 270.00 included GST and a NZD 3,700.00 total, without sending email.');
    }
} finally {
    await browser.close();
}
