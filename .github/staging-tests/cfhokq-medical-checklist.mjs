import assert from 'node:assert/strict';
import { mkdirSync, readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const browser = await chromium.launch();
const catalogue = '/portal/immigration/visa-types';
const evidence = process.env.QA_EVIDENCE;
mkdirSync(evidence, { recursive: true });
const capture = (page, file) => page.screenshot({ path: evidence + '/' + file, animations: 'disabled', caret: 'hide' });
const checkHeading = (page) => expect(page.getByText('Health / Medical', { exact: true })).toBeVisible();
const go = async (page, path) => assert.equal((await page.goto(fixture.origin + path)).status(), 200, 'Unexpected response at ' + path);
const signIn = async (page, email) => {
    await go(page, '/login');
    await page.getByLabel('Your Email').fill(email);
    await page.locator('input[type=password]').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');
};

let step = 'manager sign-in and visa editor';
try {
    const staff = await browser.newPage({ viewport: { width: 1480, height: 1000 } });
    staff.setDefaultTimeout(10000);
    await signIn(staff, fixture.managerEmail);
    await go(staff, catalogue);
    const row = staff.getByRole('row').filter({ hasText: fixture.visaName });
    const edit = async () => {
        await row.getByRole('button', { name: 'Edit', exact: true }).click();
        await staff.getByRole('button', { name: /Visa checklist/ }).click();
    };
    await edit();
    await expect(staff.getByText('Existing passport', { exact: true })).toBeVisible();
    staff.once('dialog', dialog => dialog.accept('Health / Medical'));
    await staff.getByRole('button', { name: /New section/ }).click();
    const label = staff.getByRole('textbox', { name: 'Label the client sees' });
    await expect(label).toBeFocused();
    await label.fill('Medical certificate');
    await staff.getByPlaceholder('Clear colour scan of your current, valid passport.').fill('Upload the medical certificate requested by your adviser.');
    await expect(staff.getByRole('textbox', { name: 'Match key' })).toHaveValue('');

    step = 'save and reopen the catalogue checklist';
    const saved = staff.waitForResponse(response => response.url().endsWith(catalogue + '/' + fixture.visaId)
        && response.request().method() === 'POST');
    await staff.getByRole('button', { name: 'Save checklist' }).click();
    assert.ok((await saved).status() < 400);
    await expect(staff.getByRole('button', { name: 'Save checklist' })).toHaveCount(0);
    await staff.reload();
    await edit();
    await expect(staff.getByText('Existing passport', { exact: true })).toBeVisible();
    await expect(staff.getByRole('button', { name: /^Health \/ Medical 1 document/ })).toBeVisible();
    await staff.getByRole('button').filter({ has: staff.getByText('Medical certificate', { exact: true }) }).click();
    const matchKey = staff.getByRole('textbox', { name: 'Match key' });
    await expect(matchKey).toHaveValue('medical_certificate');
    await matchKey.scrollIntoViewIfNeeded();
    await capture(staff, '01-visa-checklist-editor.png');

    step = 'staff case Documents';
    await go(staff, '/portal/immigration/cases/' + fixture.leadId + '/profile');
    await staff.getByRole('button', { name: 'Documents', exact: true }).click();
    await checkHeading(staff);
    await staff.getByText('Health / Medical', { exact: true }).click();
    await staff.getByText('Identity', { exact: true }).click();
    await expect(staff.getByText('Medical certificate', { exact: true })).toBeVisible();
    await expect(staff.getByText('Existing passport', { exact: true })).toBeVisible();
    const staffMedicalRow = staff.getByRole('row').filter({ hasText: 'Medical certificate' });
    await expect(staffMedicalRow).toBeVisible();
    await staffMedicalRow.evaluate(row => row.scrollIntoView({ block: 'center' }));
    await capture(staff, '02-staff-case-documents.png');

    step = 'client Documents and upload control';
    const client = await browser.newPage({ viewport: { width: 1480, height: 1000 } });
    client.setDefaultTimeout(10000);
    await signIn(client, fixture.clientEmail);
    await go(client, '/portal/lead/requirements');
    await checkHeading(client);
    const medical = client.getByRole('row').filter({ hasText: 'Medical certificate' });
    const upload = medical.getByRole('button', { name: 'Upload', exact: true });
    await expect(upload).toBeEnabled();
    await upload.scrollIntoViewIfNeeded();
    await capture(client, '03-client-document-checklist.png');
    await upload.click();
    await expect(client.getByText('Upload · Medical certificate', { exact: true })).toBeVisible();
    await expect(client.locator('input[type=file]')).toBeAttached();
    await capture(client, '04-client-medical-upload.png');
    console.log('Staging passed: manager saved Health / Medical, existing passport stayed intact, case and client Documents show the new item, and its upload opens.');
} catch (error) {
    console.error('Staging check failed during ' + step + ' (' + error.name + ').');
    console.error(error.message.replaceAll(fixture.password, '[redacted]').slice(0, 1400));
    process.exitCode = 1;
} finally {
    await browser.close();
}
