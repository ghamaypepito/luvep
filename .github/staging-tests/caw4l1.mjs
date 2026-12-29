import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://luvep.com');
const browser = await chromium.launch();
try {
    const page = await browser.newPage({ baseURL: fixture.origin, viewport: { width: 1360, height: 1080 } });
    page.setDefaultTimeout(20000);
    await page.goto('/login');
    await page.locator('#email').fill(fixture.staffEmail);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');
    const listUrl = '/portal/immigration/cases/engagement?q=' + encodeURIComponent(fixture.caseReference);
    await page.goto(listUrl);
    const data = await page.locator('[data-page]').getAttribute('data-page', { timeout: 5000 });
    const state = JSON.parse(data);
    const match = state.props.generated?.find(entry => entry.case_id === fixture.caseId);
    assert.equal(state.component, 'portal/immigration/Engagement');
    assert.ok(match?.revisable_invoice_id, 'Synthetic sent invoice was not exposed for revision: ' + JSON.stringify({
        match: !!match, draft: match?.is_draft, invoice: match?.has_invoice,
    }));
    const row = page.getByRole('row').filter({ hasText: match.case_name });
    const button = row.getByRole('button', { name: 'Revise invoice', exact: true });
    await button.click();
    const modal = page.getByRole('dialog', { name: 'Revise invoice', exact: true });
    const fee = modal.getByRole('group', { name: 'Line 1' }).getByLabel('Unit price');
    await expect(fee).toHaveValue('2070');
    await fee.fill('2300');
    await modal.getByRole('button', { name: 'Generate invoice', exact: true }).click();
    await expect(modal.getByText('NZD 3,930.00', { exact: true })).toBeVisible();
    await expect(modal.getByRole('img', { name: /^Page 1 of/ })).toBeVisible();
    await modal.screenshot({ path: 'proof/01-generate-revised-invoice.png' });
    const [save] = await Promise.all([
        page.waitForResponse(res => res.url().endsWith('/engagement/save') && res.request().method() === 'POST'),
        modal.getByRole('button', { name: 'Save as Draft', exact: true }).click(),
    ]);
    assert.equal(save.status(), 200, (await save.json().catch(() => ({}))).message);
    await expect(modal.getByText('Draft saved. Ready to review the email.')).toBeVisible({ timeout: 15000 });
    await modal.getByRole('button', { name: 'Close', exact: true }).click();
    await page.reload();
    await button.click();
    await expect(fee).toHaveValue('2300');
    await expect(modal.getByRole('heading', { name: /^Saved draft INV-/ })).toBeVisible();
    await expect(modal.getByRole('img', { name: /^Page 1 of/ })).toBeVisible();
    await modal.screenshot({ path: 'proof/02-reopened-revision-draft.png' });
    const [response] = await Promise.all([
        page.waitForResponse(res => res.url().endsWith('/engagement/review')),
        modal.getByRole('button', { name: 'Verify & Email', exact: true }).click(),
    ]);
    assert.equal(response.status(), 200);
    const review = await response.json();
    assert.deepEqual(review.to, [fixture.clientEmail]);
    assert.deepEqual(review.documents.map(file => file.type), ['invoice']);
    const reviewModal = page.getByRole('dialog', { name: 'Verify & Email', exact: true });
    await expect(reviewModal.getByRole('heading', { name: 'Attachments (1)' })).toBeVisible();
    await reviewModal.getByRole('checkbox').check();
    await expect(reviewModal.getByRole('img', { name: /^Page 1 of/ })).toBeVisible();
    await reviewModal.screenshot({ path: 'proof/03-verify-invoice-only-email.png' });
    const download = await page.request.get(review.documents[0].preview_url + '?download=1');
    assert.equal(download.status(), 200);
    const pdf = join(process.env.RUNNER_TEMP, 'revised-invoice.pdf');
    writeFileSync(pdf, await download.body(), { mode: 0o600 });
    const contents = execFileSync('pdftotext', ['-layout', pdf, '-'], { encoding: 'utf8' });
    assert.ok(contents.includes('Replaces invoice ' + fixture.invoiceNumber));
    assert.match(contents, /Includes GST \(15%\)\s+300\.00\s+TOTAL NZD\s+3,930\.00/);
    execFileSync('pdftoppm', ['-png', '-scale-to', '1450', '-f', '1', '-l', '1', '-singlefile', pdf, 'proof/04-revised-invoice-pdf']);
    assert.match(review.token, /^[a-f0-9-]{36}$/);
    console.log(execFileSync(process.argv[3], ['send', review.token], { encoding: 'utf8' }).trim());
    await page.goto(listUrl);
    await row.getByText('Invoice history', { exact: true }).click();
    await expect(row.getByText(fixture.invoiceNumber + ' · Superseded', { exact: true })).toBeVisible();
    await expect(row.getByText(/INV-\d+ · Current/)).toBeVisible();
    await expect(row.getByText('Signed', { exact: true })).toBeVisible();
    await row.screenshot({ path: 'proof/05-current-and-superseded-invoices.png' });

    await page.goto('/portal/immigration/cases/invoice');
    const invoiceState = JSON.parse(await page.locator('[data-page]').getAttribute('data-page', { timeout: 5000 }));
    const invoiceRow = invoiceState.props.generated?.find(entry => entry.invoices.some(invoice => invoice.number === fixture.paidInvoice));
    console.log('Immigration invoice test state: ' + JSON.stringify({
        component: invoiceState.component,
        canVoid: invoiceState.props.canVoidCaseInvoices,
        financeWorkspace: invoiceState.props.financeWorkspace,
        matches: invoiceRow?.invoices.map(invoice => ({ number: invoice.number, issued: invoice.issued, superseded: invoice.superseded })),
        rowCount: invoiceState.props.generated?.length,
    }));
    assert.ok(invoiceRow, 'The disposable invoice is missing from Immigration.');
    const removalRow = page.getByRole('row').filter({ has: page.getByText(fixture.paidInvoice, { exact: true }) });
    const protectedInvoice = removalRow.getByRole('button', { name: 'Remove ' + fixture.paidInvoice, exact: true });
    await expect(protectedInvoice).toBeVisible();
    const paid = invoiceRow.invoices.find(invoice => invoice.number === fixture.paidInvoice);
    const unpaid = invoiceRow.invoices.find(invoice => invoice.number === fixture.unpaidInvoice);
    const removalPath = '/admin/leads/' + invoiceRow.case_id + '/invoice/documents/';
    const csrf = (await page.context().cookies(fixture.origin)).find(cookie => cookie.name === 'XSRF-TOKEN');
    assert.ok(csrf);
    const refused = await page.request.delete(removalPath + paid.id, {
        data: { invoice_number: paid.number },
        headers: { Accept: 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(csrf.value) },
        maxRedirects: 0,
    });
    const refusal = await refused.json().catch(() => ({}));
    assert.equal(refused.status(), 422, refusal.message || 'Expected the paid invoice to be protected');
    assert.match(refusal.errors?.invoice?.[0] ?? '', /payment evidence or invoice history/);
    const unpaidInvoice = removalRow.getByRole('button', { name: 'Remove ' + fixture.unpaidInvoice, exact: true });
    page.once('dialog', dialog => dialog.accept());
    const [removed] = await Promise.all([
        page.waitForResponse(result => result.url().endsWith(removalPath + unpaid.id) && result.request().method() === 'DELETE'),
        unpaidInvoice.click(),
    ]);
    assert.ok([200, 302, 303].includes(removed.status()), 'Unexpected removal response ' + removed.status());
    await expect(unpaidInvoice).toHaveCount(0, { timeout: 20000 });
    await expect(protectedInvoice).toBeVisible();
    await removalRow.screenshot({ path: 'proof/06-unpaid-invoice-removed-from-immigration.png' });

    const receivables = '/portal/finance/receivables?q=' + encodeURIComponent(fixture.unpaidInvoice);
    await page.goto(receivables);
    await expect(page.getByRole('heading', { name: 'Accounts Receivable', exact: true })).toBeVisible();
    await expect(page.getByRole('row').filter({ hasText: fixture.unpaidInvoice })).toHaveCount(0);
    await page.goto(receivables + '&status=void');
    const voided = page.getByRole('row').filter({ hasText: fixture.unpaidInvoice });
    await expect(voided.getByText(/^void$/i)).toBeVisible();
    await voided.screenshot({ path: 'proof/07-linked-receivable-in-finance-void-history.png' });
    await page.goto('/portal/finance/receivables?q=' + encodeURIComponent(fixture.paidInvoice));
    const retained = page.getByRole('row').filter({ hasText: fixture.paidInvoice });
    await expect(retained.getByText(/^partial$/i)).toBeVisible();
    console.log('Verified removal affected only the chosen invoice and its linked Finance entry. The invoice with a payment remained active.');
    console.log(execFileSync(process.argv[3], ['verify-void'], { encoding: 'utf8' }).trim());
} finally {
    await browser.close();
}
