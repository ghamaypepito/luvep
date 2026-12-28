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
    await expect(page.locator('tr.total td').last()).toHaveText('3,700.00');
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
    const pdf = join(process.env.RUNNER_TEMP, 'w9j5j7-invoice.pdf');
    writeFileSync(pdf, await downloaded.body(), { mode: 0o600 });
    const contents = execFileSync('pdftotext', ['-layout', pdf, '-'], { encoding: 'utf8' });
    assert.match(contents, /Includes GST \(15%\)\s+270\.00/);
    assert.match(contents, /TOTAL NZD\s+3,700\.00/);
    assert.match(contents, /2,070\.00/);
    assert.match(contents, /1,630\.00/);
    execFileSync('pdftoppm', ['-png', '-scale-to', '1500', '-f', '1', '-l', '1', '-singlefile', pdf, 'proof/02-downloaded-invoice-pdf']);
    console.log('Verified the generated download matches the preview and the no-GST preview omits the disclosure.');
} finally {
    await browser.close();
}
