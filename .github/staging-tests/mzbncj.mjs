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
    const unexpectedWrites = [];
    page.on('request', req => {
        if (req.method() !== 'GET' && req.url().startsWith(fixture.origin + '/portal/immigration/employer-job-checks/')) {
            unexpectedWrites.push(req.method());
        }
    });
    for (const [document, action, preview, filename] of [
        ['engagement', 'New engagement', 'Preview agreement', '01-new-engagement'],
        ['invoice', 'New invoice', 'Preview invoice', '02-new-invoice'],
    ]) {
        await page.goto(workspace + '/documents/' + document);
        await page.getByRole('link', { name: action, exact: true }).click();
        await expect(page).toHaveURL(workspace + '/job-checks?document=' + document);
        await expect(page.getByText(/Choose an employer and Job Check/)).toBeVisible();
        await page.getByRole('searchbox', { name: 'Search by employer or role' }).fill(fixture.company);
        await page.getByRole('button', { name: 'Search', exact: true }).click();
        await expect.poll(() => new URL(page.url()).searchParams.get('search')).toBe(fixture.company);
        const match = page.getByRole('row').filter({ hasText: fixture.company });
        await match.getByRole('link', { name: fixture.role, exact: true }).click();
        await expect(page).toHaveURL(workspace + '/job-checks/' + fixture.jobId + '?document=' + document);
        await expect(page.getByRole('heading', { name: action, exact: true })).toBeVisible();
        await expect(page.getByText(fixture.company + ' · ' + fixture.role, { exact: true })).toBeVisible();
        await expect(page.getByRole('heading', { name: 'Engagement and invoice fee draft' })).toBeVisible();
        await expect(page.getByRole('button', { name: 'Issue to Employer Portal' })).toBeDisabled();
        await page.getByLabel('Signing adviser').selectOption(String(fixture.adviser));
        const link = page.getByRole('link', { name: preview, exact: true });
        await expect(link).toBeVisible();
        const url = new URL(await link.getAttribute('href'), fixture.origin);
        assert.ok(url.pathname.endsWith('/' + fixture.jobId + '/engagement/preview/' + (document === 'invoice' ? 'invoice' : 'agreement')));
        const pdf = await page.request.get(url.href);
        assert.ok(pdf.ok());
        assert.equal(pdf.headers()['content-type'], 'application/pdf');
        assert.equal((await pdf.body()).subarray(0, 5).toString(), '%PDF-');
        await page.getByRole('heading', { name: 'Engagement documents', exact: true }).click();
        await page.screenshot({ path: 'proof/TKT-MZBNCJ-' + filename + '.png', animations: 'disabled' });
        console.log(action + ' selected the synthetic Job Check and returned the correct PDF preview.');
    }
    assert.deepEqual(unexpectedWrites, []);
} finally {
    await browser.close();
}
