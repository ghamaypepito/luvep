import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
if (fixture.origin !== 'https://staging.epathways.co.nz') throw new Error('Unexpected staging origin');
const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j3ioAAAAASUVORK5CYII=', 'base64');
const browser = await chromium.launch();
const page = await browser.newPage({ acceptDownloads: true });
const tenantPath = `/portal/accommodation/tenants/${fixture.tenantId}`;
const category = page.getByLabel('Document type', { exact: true });
const types = [
    { value: 'visa', label: 'Visa' },
    { value: 'move_in_condition_report', label: 'Move-In Condition Report' },
];
let step = 'sign in as Accommodation staff';

async function openDocuments() {
    const response = await page.goto(`${fixture.origin}${tenantPath}`);
    assert.equal(response.status(), 200);
    await page.getByRole('button', { name: 'Documents', exact: true }).click();
    await expect(category).toBeVisible();
}

async function verifyDownload(name, label) {
    const row = page.getByRole('listitem').filter({ has: page.getByText(name, { exact: true }) });
    await expect(row).toHaveCount(1);
    await expect(row).toContainText(label);
    const [download] = await Promise.all([
        page.waitForEvent('download'),
        row.getByRole('link', { name: 'Download' }).click(),
    ]);
    assert.equal(download.suggestedFilename(), name);
    assert.deepEqual(await readFile(await download.path()), png);
}

try {
    await page.goto(`${fixture.origin}/login`);
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(`${fixture.origin}/portal/accommodation/**`);

    step = 'check the dropdown order on the synthetic tenant';
    await openDocuments();
    assert.deepEqual(await category.locator('option').allTextContents(), [
        'Passport / ID', 'Visa', 'Tenancy agreement', 'Inspection report', 'Move-In Condition Report', 'Other',
    ]);

    for (const type of types) {
        step = `save and download ${type.label} through direct upload`;
        const name = `direct-${type.value}.png`;
        await category.selectOption(type.value);
        await page.locator('#tenant-doc-file').setInputFiles({ name, mimeType: 'image/png', buffer: png });
        await page.getByRole('button', { name: 'Upload document', exact: true }).click();
        await expect(page.getByText(name, { exact: true })).toBeVisible();
        await openDocuments();
        await verifyDownload(name, type.label);
        console.log(`${type.label}: direct upload saved, displayed the category and downloaded the original bytes.`);

        step = `save and download ${type.label} through Media Drive`;
        const mediaName = `media-${type.value}.png`;
        await category.selectOption(type.value);
        await page.getByRole('button', { name: 'Media Drive / Upload', exact: true }).click();
        const dialog = page.getByRole('dialog', { name: 'Attach files' });
        await dialog.getByRole('button', { name: 'Upload', exact: true }).click();
        await dialog.locator('input[type=file]').setInputFiles({ name: mediaName, mimeType: 'image/png', buffer: png });
        await dialog.getByRole('button', { name: 'Use selected files', exact: true }).click();
        await expect(dialog).toBeHidden();
        await expect(page.getByText(mediaName, { exact: true })).toBeVisible();
        await openDocuments();
        await verifyDownload(mediaName, type.label);
        console.log(`${type.label}: Media Drive attachment saved, displayed the category and downloaded the original bytes.`);
    }
} catch (error) {
    console.error(`Staging browser test stopped while trying to ${step} (${error.name}).`);
    process.exitCode = 1;
} finally {
    await browser.close();
}
