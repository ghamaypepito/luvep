import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
const origin = 'https://staging.epathways.co.nz';
assert.equal(fixture.origin, origin);
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1440, height: 1080 } });
const sampleLabels = {
    smc_resident_declaration: 'Resident Visa Declaration (INZ 1242)',
    smc_applicant_photo: 'Applicant photo',
    smc_applicant_police: 'Applicant police certificates',
    smc_partner_photo: 'Partner photo',
    smc_partner_passport: 'Partner passport or certificate of identity',
    smc_partner_police: 'Partner police certificates',
};

try {
    await page.goto(origin + '/login');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(origin + '/portal/immigration/**');

    const intake = '/admin/immigration/resident-intakes/' + fixture.intakeId;
    assert.equal((await page.goto(origin + intake)).status(), 200);
    const heading = page.getByRole('heading', { name: 'Documents', exact: true });
    const card = heading.locator('xpath=../..');
    await expect(heading).toBeVisible();
    for (const [key, label] of Object.entries(sampleLabels)) {
        const link = card.getByRole('link', { name: 'View', exact: true })
            .and(card.locator('a[href="' + intake + '/documents/' + key + '/0"]'));
        const item = link.locator('xpath=ancestor::li[2]');
        await expect(item.getByText(label, { exact: true })).toBeVisible();
    }
    await expect(card.getByText('Other supporting documents', { exact: true }).locator('xpath=ancestor::li[1]').getByRole('link')).toHaveCount(0);
    // The document card lives in a sticky sidebar. Give it enough viewport
    // height to show both applicant and partner designations in one capture.
    await page.setViewportSize({ width: 1440, height: 2000 });
    await card.scrollIntoViewIfNeeded();
    await expect(card.getByText('Partner police certificates', { exact: true })).toBeInViewport();
    await card.screenshot({ path: 'proof/TKT-WIXWDK-staging-intake-review.png', animations: 'disabled' });
    await page.setViewportSize({ width: 1440, height: 1080 });
    const photo = await page.request.get(origin + intake + '/documents/smc_partner_photo/0');
    const pdf = await page.request.get(origin + intake + '/documents/smc_resident_declaration/0');
    assert.equal(photo.status(), 200);
    assert.equal(photo.headers()['content-type'], 'image/jpeg');
    assert.equal(pdf.status(), 200);
    assert.equal(pdf.headers()['content-type'], 'application/pdf');
    console.log('PASS: Intake Review labels all six files in the correct categories and serves the JPEG and PDF correctly.');

    const profile = '/portal/immigration/cases/' + fixture.leadId + '/profile?tab=documents';
    assert.equal((await page.goto(origin + profile)).status(), 200);
    const charts = ['SMC supporting documents — Applicant', 'SMC supporting documents — Partner'];
    for (const title of charts) {
        const group = page.getByText(title, { exact: true });
        await expect(group).toBeVisible();
        await group.click();
    }
    const groupLabel = page.getByText(charts[0], { exact: true });
    const table = groupLabel.locator('xpath=ancestor::table[1]');
    const rows = await table.locator('tbody > tr').allTextContents();
    const start = rows.findIndex(row => row.includes(charts[0]));
    const separator = rows.findIndex(row => row.includes(charts[1]));
    assert.ok(start >= 0 && separator >= 0 && start !== separator);
    for (const label of Object.values(sampleLabels).slice(0, 3)) {
        assert.ok(rows.slice(start + 1, start + 4).some(row => row.includes(label)));
    }
    for (const label of Object.values(sampleLabels).slice(3)) {
        assert.ok(rows.slice(separator + 1, separator + 4).some(row => row.includes(label)));
    }
    await table.screenshot({ path: 'proof/TKT-WIXWDK-staging-case-documents.png', animations: 'disabled' });
    console.log('PASS: Case Documents shows all three applicant files and all three partner files in their respective sections.');
} finally {
    await browser.close();
}
