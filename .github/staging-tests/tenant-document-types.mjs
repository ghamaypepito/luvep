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
    await page.getByRole('heading', { name: 'Tenant documents', exact: true }).locator('../..').screenshot({ path: 'proof/TKT-NZ4LUV-tenant-documents.png' });

    step = 'organize synthetic documents in a Media Drive subfolder';
    const roots = await page.request.get(fixture.origin + '/media-drive/api/folders', { params: { client_type: 'tenant', client_id: fixture.tenantId } });
    assert.equal(roots.status(), 200);
    const folders = (await roots.json()).folders.data;
    assert.equal(folders.length, 1);
    await page.goto(fixture.origin + '/portal/accommodation/media-drive?folder=' + folders[0].id);
    await page.getByRole('button', { name: 'New folder', exact: true }).click();
    await page.getByLabel('Folder name', { exact: true }).fill('Staging QA Documents');
    await page.getByRole('button', { name: 'Create folder', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Staging QA Documents' })).toBeVisible();
    await page.getByRole('button', { name: 'Upload files', exact: true }).click();
    const upload = page.getByRole('dialog', { name: 'Upload to Staging QA Documents' });
    await upload.getByLabel('Choose files to upload').setInputFiles(['QA Family Member 1.png', 'QA Family Member 2.png'].map(name => ({ name, mimeType: 'image/png', buffer: png })));
    await expect(upload.getByText(/Uploaded$/)).toHaveCount(2);
    await upload.getByRole('button', { name: 'Done', exact: true }).click();
    await page.getByRole('button', { name: 'Back to All files', exact: true }).click();
    for (const type of types) {
        await page.getByRole('checkbox', { name: 'Select media-' + type.value + '.png', exact: true }).check();
    }
    await page.getByRole('button', { name: 'Move selected', exact: true }).click();
    const move = page.getByRole('dialog', { name: 'Move selected files' });
    const destination = move.getByLabel('Destination folder');
    const option = destination.locator('option').filter({ hasText: 'Staging QA Documents' });
    await expect(option).toHaveCount(1);
    await destination.selectOption(await option.getAttribute('value'));
    await move.getByRole('button', { name: 'Move files', exact: true }).click();
    await expect(page.getByText('2 files moved.', { exact: true })).toBeVisible();
    const folder = page.getByRole('button', { name: /Staging QA Documents.*4 documents/ });
    await expect(folder).toBeVisible();
    await folder.locator('xpath=ancestor::section[1]').screenshot({ path: 'proof/TKT-P5VZ3T-subfolder-count.png' });
    await folder.click();
    await expect(page.getByRole('heading', { name: 'Staging QA Documents' })).toBeVisible();
    await expect(page.getByText('Private to your team', { exact: true })).toBeVisible();
    for (const name of [...types.map(type => 'media-' + type.value + '.png'), 'QA Family Member 1.png', 'QA Family Member 2.png']) {
        const [download] = await Promise.all([page.waitForEvent('download'), page.getByRole('link', { name: 'Download ' + name, exact: true }).click()]);
        assert.deepEqual(await readFile(await download.path()), png);
    }
    await page.getByRole('region', { name: 'Media Drive library' }).screenshot({ path: 'proof/TKT-P5VZ3T-subfolder-files.png' });
    console.log('PASS: two direct subfolder uploads, two moved files, private folder and four successful downloads.');
} catch (error) {
    console.error(`Staging browser test stopped while trying to ${step} (${error.name}).`);
    process.exitCode = 1;
} finally {
    await browser.close();
}
