import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
assert.equal(new URL(fixture.privateUrl).origin, fixture.origin);
const browser = await chromium.launch({ channel: 'chromium' });
const view = { baseURL: fixture.origin, viewport: { width: 1360, height: 980 } };
const profile = `/portal/immigration/cases/${fixture.caseId}/profile?tab=documents`;

try {
    const staff = await browser.newContext(view);
    const page = await staff.newPage();
    await page.goto('/login');
    await page.locator('#email').fill(fixture.staffEmail);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');
    await page.goto(profile);
    await page.getByRole('button', { name: 'Request VIF', exact: true }).click();
    let dialog = page.getByRole('dialog');
    await expect(dialog.getByText(/without a portal account/)).toBeVisible();
    await dialog.screenshot({ path: 'proof/01-request-vif.png' });
    await dialog.getByRole('button', { name: 'Cancel' }).click();

    const guest = await browser.newContext(view);
    const form = await guest.newPage();
    const response = await form.goto(fixture.privateUrl);
    assert.equal(response.status(), 200);
    assert.match(response.headers()['cache-control'], /no-store/);
    await expect(form.getByRole('heading', { name: 'Visa Information Form', exact: true })).toBeVisible();
    await form.screenshot({ path: 'proof/02-private-form.png' });
    await form.getByRole('button', { name: 'Submit assessment', exact: true }).click();
    await expect(form.getByText('Your Visa Information Form has been submitted for adviser review.')).toBeVisible();
    await form.screenshot({ path: 'proof/03-submitted-without-login.png' });

    await page.getByRole('button', { name: 'Link submitted VIF', exact: true }).click();
    dialog = page.getByRole('dialog');
    await dialog.getByLabel('Assessment reference').fill(fixture.reference);
    await dialog.getByRole('button', { name: 'Review VIF' }).click();
    await expect(dialog.getByRole('alert')).toBeVisible();
    await dialog.getByLabel('Applicant and visa application').selectOption({ label: 'Alex QA Example · QA Dependent Student Visa' });
    await dialog.getByRole('button', { name: 'Review VIF' }).click();
    await expect(dialog.getByText('Link to Alex QA Example · QA Dependent Student Visa')).toBeVisible();
    await dialog.screenshot({ path: 'proof/04-review-applicant-and-visa.png' });
    await dialog.getByRole('button', { name: 'Confirm and link' }).click();
    await expect(dialog).toHaveCount(0);
    await expect(page.getByText(/Alex QA Example.*QA Dependent Student Visa/).first()).toBeVisible();
    await expect(page.getByText(/Riley QA Example.*QA Student Visa/).first()).toBeVisible();
    await page.getByText(/Alex QA Example.*QA Dependent Student Visa/).first().scrollIntoViewIfNeeded();
    await page.screenshot({ path: 'proof/05-linked-case-documents.png' });
    assert.equal((await staff.request.get(`/portal/immigration/intakes/student/${fixture.sourceId}/preview`)).status(), 200);
    console.log('The captured request opened as a guest, submitted without a portal account, and appeared in Documents. The wrong family member was rejected and the existing submission linked to the selected applicant and visa.');
} finally {
    await browser.close();
}
