import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
assert.ok(Number.isInteger(fixture.caseId));
const browser = await chromium.launch({ channel: 'chromium' });
try {
    const context = await browser.newContext({
        baseURL: fixture.origin, acceptDownloads: true,
        viewport: { width: 1360, height: 980 },
    });
    const page = await context.newPage();
    await page.goto('/login');
    await page.locator('#email').fill(fixture.staffEmail);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');
    await page.goto('/portal/immigration/cases/invoice');
    await expect(page.getByRole('heading', { name: 'Generated invoices', exact: true })).toBeVisible();
    const profileLink = 'a[href="/portal/immigration/cases/' + fixture.caseId + '/profile"]';
    const row = page.getByRole('row').filter({ has: page.locator(profileLink) });
    const actionButton = (number) => row.getByRole('button', { name: 'Actions for ' + number, exact: true });
    const selected = actionButton(fixture.unpaidInvoice);
    const sibling = actionButton(fixture.paidInvoice);
    const menu = page.getByRole('menu');
    const view = menu.getByRole('link', { name: 'View invoice', exact: true });
    const download = menu.getByRole('link', { name: 'Download invoice', exact: true });
    const remove = menu.getByRole('button', { name: 'Remove invoice', exact: true });
    // Hide unrelated rows in the browser so shared screenshots contain test records only.
    await page.addStyleTag({ content: 'tbody tr:not(:has(' + profileLink + ')) { display: none !important; }' });
    await expect(selected).toBeVisible();
    await expect(sibling).toBeVisible();
    await expect(view).toHaveCount(0);
    await expect(download).toHaveCount(0);
    await expect(remove).toHaveCount(0);

    await selected.click();
    await expect(view).toBeVisible();
    await expect(download).toBeVisible();
    await expect(remove).toBeVisible();
    await page.screenshot({ path: 'proof/01-three-dot-menu.png' });
    const viewUrl = new URL(await view.getAttribute('href'), fixture.origin).href;
    assert.equal(new URL(viewUrl).searchParams.get('inline'), '1');
    await expect(view).toHaveAttribute('target', '_blank');
    const [viewResponse, popup] = await Promise.all([
        context.waitForEvent('response', { predicate: response => response.url() === viewUrl }),
        page.waitForEvent('popup'),
        view.click(),
    ]);
    assert.equal(viewResponse.status(), 200);
    assert.match(viewResponse.headers()['content-type'], /^application\/pdf/i);
    assert.match(viewResponse.headers()['content-disposition'], /^inline/i);
    const viewedPdf = await context.request.get(viewUrl);
    const viewBytes = await viewedPdf.body();
    await popup.close();
    console.log('View invoice opened the selected invoice PDF in a new tab.');

    await selected.click();
    const [downloadedFile] = await Promise.all([page.waitForEvent('download'), download.click()]);
    const pdfPath = join(process.env.RUNNER_TEMP, 'pr-394-test-invoice.pdf');
    await downloadedFile.saveAs(pdfPath);
    assert.match(downloadedFile.suggestedFilename(), /\.pdf$/i);
    assert.deepEqual(readFileSync(pdfPath), viewBytes, 'View and Download must return the same invoice PDF.');
    const pdfText = execFileSync('pdftotext', ['-layout', pdfPath, '-'], { encoding: 'utf8' });
    assert.ok(pdfText.includes(fixture.unpaidInvoice), 'Downloaded PDF does not contain the selected invoice number.');
    execFileSync('pdftoppm', ['-png', '-scale-to', '1450', '-f', '1', '-l', '1', '-singlefile', pdfPath, 'proof/02-viewed-and-downloaded-invoice']);
    console.log('Download invoice saved the same PDF with the selected test invoice number.');

    await selected.click();
    page.once('dialog', async (dialog) => { assert.ok(dialog.message().includes(fixture.unpaidInvoice)); await dialog.dismiss(); });
    await remove.click();
    await expect(selected).toBeVisible();

    await sibling.click();
    page.once('dialog', dialog => dialog.accept());
    await remove.click();
    await expect(page.getByText('Finance must review ' + fixture.paidInvoice + ' because it has payment evidence or invoice history.', { exact: true })).toBeVisible();
    await expect(sibling).toBeVisible();

    await selected.click();
    page.once('dialog', dialog => dialog.accept());
    await remove.click();
    await expect(selected).toHaveCount(0);
    await expect(sibling).toBeVisible();
    await row.screenshot({ path: 'proof/03-after-removal.png' });

    const receivables = '/portal/finance/receivables?q=';
    const testReceivableUrl = receivables + encodeURIComponent(fixture.unpaidInvoice);
    await page.goto(testReceivableUrl);
    await expect(page.getByRole('row').filter({ hasText: fixture.unpaidInvoice })).toHaveCount(0);
    await page.goto(testReceivableUrl + '&status=void');
    const voidedRow = page.getByRole('row').filter({ hasText: fixture.unpaidInvoice });
    await expect(voidedRow.getByText(/^void$/i)).toBeVisible();
    await voidedRow.screenshot({ path: 'proof/04-linked-finance-void.png' });
    console.log('Remove voided only the selected unpaid invoice. Cancel and the payment-evidence guard preserved the other records.');
} finally {
    await browser.close();
}
