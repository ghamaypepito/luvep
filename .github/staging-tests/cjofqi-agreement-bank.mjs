import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const origin = 'https://staging.epathways.co.nz';
assert.equal(fixture.origin, origin);
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1600, height: 1080 }, locale: 'en-NZ' });
const errors = [];
page.on('pageerror', (error) => errors.push(error.name));
const path = '/portal/accommodation/forms/agreements';
const preview = page.frameLocator('iframe[title="Agreement preview"]');

const templates = [
    ['Whole-Property House', 'Whole Property Tenancy Agreement', '01-whole-property-full-screen.png'],
    ['Transient Flatmate — Short-Term', 'Transient Flatmate Agreement — Short-Term', '02-transient-flatmate-full-screen.png'],
    ['Standard Flatmate — Long-Term', 'Standard Long-Term Payment Structure', '03-standard-flatmate-full-screen.png'],
];

let step = 'sign into the staging Accommodation portal';
try {
    await page.goto(origin + '/login');
    await page.getByLabel('Your Email').fill(fixture.email);
    await page.locator('input[type=password]').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL((url) => url.pathname !== '/login');
    step = 'open Agreements and select the synthetic application';
    const response = await page.goto(origin + path);
    assert.equal(response?.status(), 200);
    await page.getByRole('button', { name: 'Select a client…' }).click();
    await page.getByPlaceholder('Search clients…').fill(fixture.applicantEmail);
    step = 'find the synthetic application in the client picker';
    await page.getByRole('button', { name: new RegExp(fixture.applicant) }).click();

    for (const [type, marker, screenshot] of templates) {
        step = 'verify ' + type;
        await page.getByRole('button', { name: type, exact: true }).click();
        await expect(preview.getByText(marker, { exact: type !== 'Standard Flatmate — Long-Term' }).first()).toBeVisible({ timeout: 20_000 });

        step = 'check the first and second tenant tables in ' + type;
        const primaryTitle = preview.getByText('Sub-Tenant 1 Details', { exact: true });
        const primary = primaryTitle.locator('..');
        const secondary = preview.getByText('Sub-Tenant 2 Details', { exact: true }).locator('..');
        await expect(primary.getByText('Bank Details', { exact: true })).toBeVisible();
        await expect(primary.getByRole('row', { name: 'Account name ' + fixture.holder, exact: true })).toBeVisible();
        await expect(primary.getByRole('row', { name: 'Account number ' + fixture.number, exact: true })).toBeVisible();
        await expect(secondary.getByText('Relationship to Sub-Tenant 1', { exact: true })).toBeVisible();
        await expect(secondary.getByText('Bank Details', { exact: true })).toHaveCount(0);
        await expect(secondary.getByText(fixture.number, { exact: true })).toHaveCount(0);

        // Scroll the document inside the preview while retaining the surrounding portal.
        await preview.locator('.doc-title').evaluate((title) => {
            const frameWindow = title.ownerDocument.defaultView;
            const top = title.getBoundingClientRect().top + frameWindow.scrollY;
            frameWindow.scrollTo(0, Math.max(0, top - 12));
        });
        const builder = page.locator('#agreement-builder');
        await builder.evaluate((element) => {
            for (let parent = element.parentElement; parent; parent = parent.parentElement) {
                parent.scrollTop = 0;
            }
        });
        const viewportBottom = await builder.evaluate((element) => Math.ceil(element.getBoundingClientRect().bottom - 1));
        await page.setViewportSize({ width: 1600, height: viewportBottom });
        const accountNumber = primary.getByText(fixture.number, { exact: true });
        await expect(accountNumber).toBeInViewport({ ratio: 1 });
        await expect(primaryTitle).toBeInViewport({ ratio: 1 });
        await expect(page.getByRole('button', { name: type, exact: true })).toBeInViewport({ ratio: 1 });
        await page.screenshot({ path: 'proof/' + screenshot, animations: 'disabled', timeout: 20_000 });
        console.log(type + ' passed: exact bank values under Sub-Tenant 1 only.');
    }
    assert.deepEqual(errors, []);
} catch (error) {
    console.error('Staging browser check failed while attempting to ' + step + ' (' + error.name + ').');
    process.exitCode = 1;
} finally {
    await browser.close();
}
