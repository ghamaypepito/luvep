import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const f = JSON.parse(await readFile(process.argv[2], 'utf8'));
assert.equal(f.origin, 'https://staging.epathways.co.nz');
const browser = await chromium.launch();
const path = id => '/portal/immigration/cases/' + id + '/profile?tab=documents';
const shot = (locator, name) => locator.screenshot({ path: 'proof/TKT-LDUBSL-' + name + '.png', animations: 'disabled' });
const props = async page => JSON.parse(await page.locator('[data-page]').getAttribute('data-page')).props;
let step = 'client sign in';

async function signIn(email, password, landing) {
    const page = await browser.newPage({ viewport: { width: 1510, height: 1040 }, timezoneId: 'Pacific/Auckland' });
    page.setDefaultTimeout(18000);
    await page.goto(f.origin + '/login');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(f.origin + landing);
    return page;
}

try {
    const routing = await signIn(f.routeEmail, f.password, '/portal/lead/**');
    step = 'verify the residence case card opens the Family form';
    await routing.goto(f.origin + '/portal/lead/forms');
    const card = routing.getByRole('link', { name: /Partner of a New Zealander Resident Visa.*Take assessment/i });
    await expect(card).toHaveAttribute('href', '/family-interest');
    await shot(card, '01-family-form-routing');
    await card.click();
    await expect(routing).toHaveURL(f.origin + '/family-interest');
    await expect(routing.getByText('Work visa category', { exact: true })).toHaveCount(0);
    await routing.close();

    step = 'staff sign in';
    const staff = await signIn(f.staffEmail, f.staffPassword, '/portal/**');
    step = 'verify Work assessment and saved Family draft stay out of the completed preview';
    await staff.goto(f.origin + path(f.routeId));
    assert.equal((await props(staff)).vif, null);
    await staff.goto(f.origin + path(f.caseId));
    assert.equal((await props(staff)).vif, null);

    step = 'client sign in';
    const client = await signIn(f.clientEmail, f.password, '/portal/lead/**');
    await client.goto(f.origin + '/portal/lead/visa-assessment');
    const living = client.getByText('Currently Living Together', { exact: true }).locator('..').getByRole('combobox');
    await living.selectOption('Yes');
    step = 'save a Family draft and verify staff preview stays unavailable';
    await client.getByRole('button', { name: 'Save changes', exact: true }).first().click();
    await expect(client.getByText('Assessment saved', { exact: true })).toBeVisible();
    await client.reload();
    await expect(living).toHaveValue('Yes');
    await staff.reload();
    assert.equal((await props(staff)).vif, null);

    step = 'submit the case-linked Family assessment';
    await client.getByRole('button', { name: 'Submit assessment', exact: true }).click();
    await expect(client.getByText('Assessment submitted for adviser review', { exact: true })).toBeVisible();
    assert.equal((await props(client)).vif.approved, false);
    await client.close();

    step = 'open the actual staff preview from Documents';
    await staff.reload();
    const staffCase = await props(staff);
    assert.equal(staffCase.vif.type, 'family');
    const storedVif = staffCase.documents.find(document => document.source_variant === 'vif');
    assert.equal(storedVif?.status, 'Checked');
    const pdf = await staff.request.get(f.origin + '/admin/documents/' + storedVif.id + '/download');
    assert.equal(pdf.status(), 200);
    assert.equal((await pdf.body()).subarray(0, 4).toString(), '%PDF');
    const preview = staff.getByRole('button', { name: 'Preview VIF', exact: true });
    const expand = staff.getByRole('row').filter({ hasText: /Immigration Team/i }).locator('[title="Expand section"]');
    if (await expand.count()) await expand.click();
    await expect(preview).toBeVisible();
    await shot(preview.locator('xpath=ancestor::tr[1]'), '02-staff-documents-vif');
    await preview.click();
    const heading = staff.getByText(/Visa assessment.*Family/i).first();
    await expect(heading).toBeVisible();
    await shot(heading.locator('..'), '03-family-vif-preview');
    console.log('Verified correct Family routing, Work assessment filtering, draft save, final submission, and staff preview.');
} catch (error) {
    console.error('Staging VIF verification failed during ' + step + ': ' + error.name);
    if (!step.endsWith('sign in')) console.error(error.message);
    process.exitCode = 1;
} finally {
    await browser.close();
}
