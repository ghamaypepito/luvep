import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const root = fixture.origin + '/portal/accommodation';
const dashboardUrl = root + '/dashboard';
const tenantUrl = root + '/tenants/' + fixture.tenantId;
const pdf = Buffer.from(fixture.pdf, 'base64');
const previousPdf = Buffer.from(fixture.previousPdf, 'base64');
assert.notDeepEqual(previousPdf, pdf);
const browser = await chromium.launch();
const staff = await browser.newPage({ viewport: { width: 1536, height: 1060 } });
const guest = await browser.newPage({ viewport: { width: 1350, height: 900 } });
const renewalCard = staff.getByRole('link', { name: /^Tenant Renewals/ });
const detailActions = staff.getByRole('heading', { name: 'Available actions', exact: true }).locator('..');
const checkIn = detailActions.getByRole('button', { name: 'Check in about your tenancy', exact: true });
const requestForm = detailActions.getByRole('button', { name: 'Thank you for choosing to renew', exact: true });
const sendAgreement = detailActions.getByRole('button', { name: 'Your new agreement is ready to sign', exact: true });
const handover = detailActions.getByRole('button', { name: 'Confirm move-out and send handover checklist', exact: true });
const serverErrors = [];
for (const page of [staff, guest]) {
    page.on('pageerror', error => serverErrors.push(error.name));
    page.on('response', response => {
        if (response.url().startsWith(fixture.origin + '/') && response.status() >= 500) serverErrors.push(response.status());
    });
}
const complete = staff.getByRole('button', { name: 'Save signed agreement and complete renewal', exact: true });
const captureMail = async (mode) => {
    assert.ok(['invite', 'agreement'].includes(mode));
    const script = await readFile('.github/staging-tests/agdxhr-renewal.php');
    const { STAGING_SSH_USER, STAGING_SSH_HOST, RENEWAL_QA_RUN, RENEWAL_QA_HASH } = process.env;
    assert.match(RENEWAL_QA_RUN, /^\d+-\d+$/);
    assert.match(RENEWAL_QA_HASH, /^[a-f0-9]{64}$/);
    const result = execFileSync('ssh', [
        '-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=15', `${STAGING_SSH_USER}@${STAGING_SSH_HOST}`,
        `cd /var/www/epathways-staging && RENEWAL_QA_MODE=${mode} RENEWAL_QA_RUN=${RENEWAL_QA_RUN} RENEWAL_QA_HASH=${RENEWAL_QA_HASH} php`,
    ], { input: script, encoding: 'utf8', timeout: 30000, stdio: ['pipe', 'pipe', 'pipe'] });
    return JSON.parse(result);
};
const field = (text, control = 'input') => guest.locator('label').filter({ hasText: text }).locator('..').locator(control);
const file = (name) => ({ name, mimeType: 'application/pdf', buffer: pdf });
let step = 'sign in using the staging QA account';

try {
    await staff.goto(fixture.origin + '/login');
    await staff.locator('#email').fill(fixture.email);
    await staff.locator('#password').fill(fixture.password);
    await staff.getByRole('button', { name: 'Login', exact: true }).click();
    await staff.waitForURL(root + '/**');

    step = 'open Tenant Renewal Pipeline and verify the three step labels';
    await staff.goto(root + '/move-out?renewals=pipeline&search=' + encodeURIComponent(fixture.tenantName));
    const steps = ['Check in about your tenancy', 'Thank you for choosing to renew', 'Your new agreement is ready to sign'];
    await staff.goto(root + '/move-out/create?renewals=pipeline');
    await staff.getByLabel('Current tenant and agreement term').selectOption(String(fixture.tenantId));
    await staff.getByRole('button', { name: 'Start record', exact: true }).click();
    await staff.waitForURL(url => /\/move-out\/\d+$/.test(url.pathname) && url.searchParams.get('renewals') === 'pipeline');
    const moveOutUrl = staff.url().split('?')[0];
    const renewalUrl = moveOutUrl + '?renewals=pipeline';
    await expect(staff.getByRole('heading', { name: fixture.tenantName, exact: true })).toBeVisible();
    await expect(detailActions.getByRole('button')).toHaveText(steps);
    await expect(checkIn).toBeEnabled();
    await expect(sendAgreement).toBeDisabled();
    await expect(handover).toHaveCount(0);
    await staff.screenshot({ path: 'proof/01-renewal-available-actions.png', animations: 'disabled' });

    step = 'verify the separate Move-Out handover action';
    await staff.getByRole('link', { name: 'Open in Move-Out Pipeline', exact: true }).click();
    await expect(staff).toHaveURL(moveOutUrl);
    await handover.click();
    await expect(staff.getByLabel('Confirmed move-out date')).toBeVisible();
    await staff.screenshot({ path: 'proof/02-move-out-handover.png', animations: 'disabled' });

    await staff.goto(root + '/move-out?renewals=pipeline&search=' + encodeURIComponent(fixture.tenantName));
    for (const label of steps) await expect(staff.getByRole('heading', { name: label, exact: true })).toBeVisible();
    await staff.getByRole('link', { name: 'View move-out record for ' + fixture.tenantName, exact: true }).click();
    await expect(staff).toHaveURL(renewalUrl);
    await requestForm.click();
    await expect(staff.getByText('Email recipient ' + fixture.tenantEmail)).toBeVisible();

    step = 'capture handover, revised handover, check-in and renewal form emails without external delivery';
    const { formUrl } = await captureMail('invite');
    assert.match(formUrl, /^https:\/\/staging\.epathways\.co\.nz\/apply\/tenancy-renewal\/[A-Za-z0-9]{64}$/);
    await staff.reload();
    await expect(staff.getByText('Renewal requested and form sent', { exact: false })).toBeVisible();
    await expect(sendAgreement).toBeDisabled();
    await expect(complete).toHaveCount(0);

    step = 'submit the private form in a separate anonymous browser';
    await guest.goto(formUrl);
    await expect(guest.getByRole('heading', { name: 'Pre-Tenancy Form for Renewal' })).toBeVisible();
    await expect(field(/^Property Address/, 'select')).toHaveValue(fixture.propertyName);
    for (const [label, value] of [
        [/^Full Legal Name/, fixture.tenantName],
        [/^Passport \/ Driver Licence Number/, 'QA-ID'],
        [/^Age/, '32'],
        [/^Mobile Number/, '0200000000'],
        [/^Email Address/, fixture.tenantEmail],
        [/^Current Address/, fixture.propertyName],
        [/^Account name/, 'Staging QA'],
        [/^Account number/, 'TEST-ACCOUNT'],
        [/^Move-in Date/, fixture.newStart],
        [/^Full name of referee/, 'Test referee'],
        [/^Referee's phone number/, '0200000000'],
        [/^Referee's email address/, 'qa-referee@example.test'],
    ]) {
        await field(label).fill(value);
    }
    await guest.getByLabel('Citizenship or Visa Type').selectOption('New Zealand citizen');
    await guest.locator('#valid_id').setInputFiles(file('Synthetic ID fixture.pdf'));
    await guest.getByRole('radio', { name: '12 months', exact: true }).check();
    await guest.getByRole('radio', { name: 'One Single room with shared toilet and bathroom', exact: true }).check();
    await guest.getByRole('radio', { name: 'Savings', exact: true }).check();
    await guest.getByRole('button', { name: 'Submit form', exact: true }).click();
    await expect(guest.getByRole('heading', { name: 'Thank you!' })).toBeVisible();
    await guest.reload();
    await expect(guest.getByText('We’ve received your renewal form.', { exact: false })).toBeVisible();

    step = 'verify the pending record and the newly enabled agreement email';
    await staff.goto(dashboardUrl);
    await expect(renewalCard).toBeVisible();
    await staff.goto(root + '/move-out?renewals=pending&search=' + encodeURIComponent(fixture.tenantName));
    const row = staff.getByRole('row').filter({ hasText: fixture.tenantName });
    await expect(row).toContainText(fixture.propertyName);
    await expect(row).toContainText('Your new agreement is ready to sign');
    await row.getByRole('link', { name: /View move-out record/ }).click();
    await expect(staff).toHaveURL(moveOutUrl + '?renewals=pending');
    await expect(staff.getByRole('link', { name: 'View submitted renewal form' })).toBeVisible();
    await sendAgreement.click();
    await expect(staff.getByLabel('Agreement for signing (PDF)')).toBeVisible();
    await staff.getByLabel('Agreement for signing (PDF)').setInputFiles(file('Staging renewal for signing.pdf'));
    await staff.screenshot({ path: 'proof/03-renewal-agreement-email.png', animations: 'disabled' });

    step = 'capture the agreement PDF and verify the duplicate-send guard';
    assert.deepEqual(await captureMail('agreement'), { passed: true });
    await staff.reload();
    await expect(sendAgreement).toBeDisabled();
    await expect(staff.getByText('Renewal agreement sent for signature', { exact: false })).toBeVisible();
    await staff.getByRole('link', { name: 'Tenant record', exact: true }).click();
    await expect(staff).toHaveURL(tenantUrl);

    step = 'save the renewal term on the original tenant record';
    await staff.getByRole('button', { name: 'Renew', exact: true }).click();
    const modal = staff.getByRole('heading', { name: 'Renew tenancy', exact: true }).locator('../..');
    await modal.locator('input[type=date]').nth(0).fill(fixture.newStart);
    await modal.locator('input[type=date]').nth(1).fill(fixture.newEnd);
    await modal.getByRole('button', { name: 'Renew', exact: true }).click();
    await expect(modal).toHaveCount(0);

    step = 'open renewal completion and populate the synthetic signed PDF';
    await staff.goto(renewalUrl);
    await complete.click();
    await staff.getByLabel('Renewal agreement reference').fill('Staging QA renewal');
    await staff.getByLabel('Fully signed renewal agreement (PDF)').setInputFiles(file(fixture.renewalName));
    step = 'submit the signed PDF and check the filing response';
    const filingResponse = staff.waitForResponse(response => response.request().method() === 'POST' && response.url() === moveOutUrl + '/advance');
    await staff.getByRole('button', { name: 'Save', exact: true }).click();
    const response = await filingResponse;
    console.log('Renewal filing HTTP status:', response.status());
    assert.ok(response.status() < 400);
    step = 'verify the closed renewal and downloadable history file';
    try {
        await expect(staff.getByText('Renewal completed', { exact: false })).toBeVisible();
    } catch (error) {
        const alerts = await staff.getByRole('alert').allTextContents();
        if (alerts.some(message => message.includes('Use the existing Renew action'))) console.error('Filing validation: renewal term was not saved.');
        if (alerts.some(message => message.includes('Wait for the tenant'))) console.error('Filing validation: linked form was not found.');
        if (alerts.some(message => message.includes('could not be saved'))) console.error('Filing validation: PDF could not be stored.');
        throw error;
    }
    await expect(staff.getByRole('link', { name: fixture.renewalName })).toBeVisible();
    await expect(complete).toHaveCount(0);
    assert.equal((await guest.goto(formUrl)).status(), 404);

    step = 'verify and capture the two Tenancy Agreement documents';
    await staff.goto(tenantUrl);
    await staff.getByRole('button', { name: 'Documents', exact: true }).click();
    const docs = staff.getByRole('heading', { name: 'Tenant documents', exact: true }).locator('../..');
    for (const name of [fixture.previousName, fixture.renewalName]) {
        const line = docs.getByRole('listitem').filter({ hasText: name });
        await expect(line).toContainText('Tenancy agreement');
        const href = await line.getByRole('link', { name: 'Download' }).getAttribute('href');
        const response = await staff.request.get(new URL(href, fixture.origin).href);
        assert.equal(response.status(), 200);
        assert.deepEqual(await response.body(), name === fixture.previousName ? previousPdf : pdf);
    }
    await staff.locator('main').filter({ has: staff.getByRole('heading', { name: 'Tenant documents', exact: true }) }).first()
        .screenshot({ path: 'proof/TKT-AGDXHR-saved-agreements.png', animations: 'disabled' });

    step = 'verify the completed renewal is out of the pending list';
    await staff.goto(root + '/move-out?renewals=pending&search=' + encodeURIComponent(fixture.tenantName));
    await expect(staff.getByRole('row').filter({ hasText: fixture.tenantName })).toHaveCount(0);
    assert.deepEqual(serverErrors, []);
    console.log('PASS: staged renewal labels, separate handover, captured template wording and PDF, form submission, duplicate guard, signed filing, and browser error check.');
} catch (error) {
    console.error('Renewal staging verification failed at:', step, '-', error.name);
    if (error.matcherResult) {
        console.error('Browser assertion:', error.matcherResult.name || 'failed', 'actual:', typeof error.matcherResult.actual, 'expected:', typeof error.matcherResult.expected);
    }
    if (error.status) {
        console.error('Fixture command:', String(error.stderr).trim());
    }
    process.exitCode = 1;
} finally {
    await browser.close();
}
