import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const base = 'https://staging.epathways.co.nz';
const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
assert.equal(fixture.origin, base);
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1480, height: 1080 } });
const errors = [];
page.on('pageerror', error => errors.push(error.name));
const source = await browser.newPage();
await source.setContent('<p>Synthetic applicant document for CI verification</p>');
const buffer = await source.pdf();
await source.close();

const field = (scope, label, element = 'input') => scope.locator('label').filter({ hasText: label }).first().locator('..').locator(element);
const uploadMain = async (id, name) => {
    await page.locator('#' + id).setInputFiles({ name, mimeType: 'application/pdf', buffer });
};
const uploadOccupant = async (id, name) => {
    const response = page.waitForResponse(r => r.url() === base + '/apply/pre-tenancy/occupant-document' && r.request().method() === 'POST');
    await page.locator('#' + id).setInputFiles({ name, mimeType: 'application/pdf', buffer });
    const result = await response;
    assert.equal(result.status(), 200, 'The live form upload endpoint must accept the file');
    await expect(page.getByText(name, { exact: true })).toBeVisible();
};

async function fillMain(name, email) {
    await page.goto(base + '/apply/pre-tenancy');
    const contact = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Tenant 1 — Your details' }) });
    await field(contact, 'Full Legal Name').fill(name);
    await field(contact, 'Passport / Driver Licence Number').fill('SYNTHETIC-001');
    await field(contact, /^Age/).fill('28');
    await field(contact, 'Mobile Number').fill('0210000000');
    await field(contact, 'Email Address').fill(email);
    await field(contact, 'Current Address').fill('1 Synthetic Street');
    await field(page, 'Account name').fill('Synthetic Account Holder');
    await field(page, 'Account number').fill('00-0000-0000000-00');
    await field(page, 'Property Address', 'select').selectOption(fixture.property);
    await field(page, 'Move-in Date').fill('2027-01-10');
    await page.getByLabel('6 months', { exact: true }).check();
    await page.getByLabel('One Single room with shared toilet and bathroom', { exact: true }).check();
    await page.getByLabel('Savings', { exact: true }).check();
    await field(page, 'Full name of referee').fill('Synthetic Referee');
    await field(page, "Referee's phone number").fill('0210000001');
    await field(page, "Referee's email address").fill('referee-p7ajcn@example.test');
}

const submit = () => page.getByRole('button', { name: 'Submit form', exact: true }).click();
let step = 'submit a single New Zealand citizen with ID only';
try {
    await fillMain('Synthetic Single Applicant', fixture.single);
    await page.locator('#applicant-visa-type').selectOption('New Zealand citizen');
    await expect(page.locator('#visa')).toHaveCount(0);
    await uploadMain('valid_id', 'single-id.pdf');
    await page.locator('section').filter({ has: page.getByRole('heading', { name: 'Tenant 1 — Your details' }) })
        .screenshot({ path: 'proof/01-tenant-1-citizen-id-only.png', animations: 'disabled' });
    await submit();
    await expect(page.getByRole('heading', { name: 'Thank you!' })).toBeVisible();
    console.log('Single-applicant submission passed.');

    step = 'upload for added tenants and submit with a missing document';
    await fillMain('Synthetic Multiple Applicant', fixture.multi);
    await uploadMain('valid_id', 'main-id.pdf');
    await uploadMain('visa', 'main-visa.pdf');
    await page.getByLabel('Yes', { exact: true }).first().check();
    await page.getByRole('button', { name: 'Add another subtenant' }).click();
    await page.getByRole('button', { name: 'Add another subtenant' }).click();
    const tenant = n => page.getByRole('heading', { name: 'Tenant ' + n, exact: true }).locator('../..');
    await field(tenant(2), 'Full Name').fill('Synthetic Adult Subtenant');
    await field(tenant(3), 'Full Name').fill('Synthetic Minor Subtenant');
    await field(tenant(4), 'Full Name').fill('Synthetic Citizen Subtenant');
    await expect(field(tenant(2), 'Date of Birth')).toHaveValue('');
    await expect(field(tenant(3), 'Date of Birth')).toHaveValue('');
    await uploadOccupant('occupant-0-visa', 'adult-visa.pdf');
    await uploadOccupant('occupant-1-valid-id', 'minor-id.pdf');
    await uploadOccupant('occupant-1-visa', 'minor-visa.pdf');
    await page.locator('#occupant-2-visa-type').selectOption('New Zealand citizen');
    await expect(page.locator('#occupant-2-visa')).toHaveCount(0);
    await uploadOccupant('occupant-2-valid-id', 'citizen-id.pdf');
    await submit();
    await expect(page.getByText(/Tenant 2 valid ID.*required/i)).toBeVisible();

    step = 'submit the completed multi-tenant application';
    await uploadOccupant('occupant-0-valid-id', 'adult-id.pdf');
    await expect(field(tenant(2), 'Date of Birth')).toHaveValue('');
    await expect(field(tenant(3), 'Date of Birth')).toHaveValue('');
    await page.locator('section').filter({ has: page.getByRole('heading', { name: 'Other Subtenants' }) })
        .screenshot({ path: 'proof/02-separate-subtenant-uploads.png', animations: 'disabled' });
    await field(tenant(2), 'Date of Birth').fill('1998-08-04');
    await field(tenant(3), 'Date of Birth').fill('2014-10-08');
    await submit();
    await expect(page.getByRole('heading', { name: 'Thank you!' })).toBeVisible();
    console.log('Multi-applicant submission passed after the missing-tenant check.');

    step = 'sign in to the isolated staff portal';
    await page.goto(base + '/login');
    await page.getByLabel('Your Email').fill(fixture.email);
    await page.locator('input[type=password]').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');
    await page.goto(base + '/portal/accommodation/forms/pre-tenancy');
    await page.getByRole('row', { name: /Synthetic Multiple Applicant/ }).getByRole('link', { name: 'View' }).click();

    step = 'check each staff document group and its private download';
    const panels = [
        [page.getByText('Tenant 1 — Applicant', { exact: true }).locator('..'), [['Valid ID', 'main-id.pdf'], ['Visa', 'main-visa.pdf']]],
        [page.getByText('Tenant 2', { exact: true }).locator('../..'), [['Valid ID', 'adult-id.pdf'], ['Visa', 'adult-visa.pdf']]],
        [page.getByText('Tenant 3', { exact: true }).locator('../..'), [['Valid ID', 'minor-id.pdf'], ['Visa', 'minor-visa.pdf']]],
        [page.getByText('Tenant 4', { exact: true }).locator('../..'), [['Valid ID', 'citizen-id.pdf']]],
    ];
    for (const [panel, files] of panels) {
        await expect(panel.getByRole('button', { name: 'Visa', exact: true })).toHaveCount(files.length - 1);
        for (const [label, name] of files) {
            await expect(panel.getByRole('button', { name: label, exact: true })).toBeVisible();
            const path = await panel.getByRole('link', { name: 'Download ' + label, exact: true }).getAttribute('href');
            const download = await page.request.get(new URL(path, base).href);
            assert.equal(download.status(), 200);
            assert.ok(download.headers()['content-disposition'].includes(name));
            const inline = await page.request.get(new URL(path + (path.includes('?') ? '&' : '?') + 'inline=1', base).href);
            assert.equal(inline.status(), 200);
            assert.ok(inline.headers()['content-disposition'].startsWith('inline'));
        }
    }
    await page.setViewportSize({ width: 1480, height: 1700 });
    await expect(panels[0][0].getByRole('button', { name: 'Valid ID', exact: true })).toBeInViewport({ ratio: 1 });
    await expect(panels[3][0].getByRole('button', { name: 'Valid ID', exact: true })).toBeInViewport({ ratio: 1 });
    await page.screenshot({ path: 'proof/03-staff-record-by-tenant.png', animations: 'disabled' });
    console.log('Seven tenant-scoped staff previews and downloads passed.');

    step = 'verify existing downloads and guest access denial';
    const legacyUrl = new URL('/portal/accommodation/forms/pre-tenancy/' + fixture.legacyId + '/valid_id/download', base).href;
    const legacy = await page.request.get(legacyUrl);
    assert.equal(legacy.status(), 200);
    assert.ok(legacy.headers()['content-disposition'].includes('legacy-id.pdf'));
    const guest = await browser.newContext();
    const unauthorized = await guest.request.get(legacyUrl, { maxRedirects: 0 });
    assert.ok([302, 401, 403].includes(unauthorized.status()));
    await guest.close();
    assert.deepEqual(errors, []);
    console.log('The legacy main-applicant URL still works for staff and denies guest access.');
} catch (error) {
    console.error('Browser verification failed during ' + step + ' (' + error.name + ').');
    console.error(error.message.replaceAll(fixture.password, '[redacted]'));
    process.exitCode = 1;
} finally {
    await browser.close();
}
