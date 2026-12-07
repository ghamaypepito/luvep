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
const renewalCount = renewalCard.locator('.ai-metric-value');
const complete = staff.getByRole('button', { name: 'Save signed agreement and complete renewal', exact: true });
const hold = async () => {
    const script = await readFile('.github/staging-tests/nldljb-renewal.php');
    const { STAGING_SSH_USER, STAGING_SSH_HOST, RENEWAL_QA_RUN, RENEWAL_QA_HASH } = process.env;
    assert.match(RENEWAL_QA_RUN, /^\d+-\d+$/);
    assert.match(RENEWAL_QA_HASH, /^[a-f0-9]{64}$/);
    const result = execFileSync('ssh', [
        '-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=15', `${STAGING_SSH_USER}@${STAGING_SSH_HOST}`,
        `cd /var/www/epathways-staging && RENEWAL_QA_MODE=invite RENEWAL_QA_RUN=${RENEWAL_QA_RUN} RENEWAL_QA_HASH=${RENEWAL_QA_HASH} php`,
    ], { input: script, encoding: 'utf8', timeout: 30000, stdio: ['pipe', 'pipe', 'pipe'] });
    const { formUrl } = JSON.parse(result);
    assert.match(formUrl, /^https:\/\/staging\.epathways\.co\.nz\/apply\/tenancy-renewal\/[a-zA-Z0-9]{64}$/);

    return formUrl;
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

    step = 'check the initial Dashboard count and card position';
    await staff.goto(dashboardUrl);
    await expect(renewalCount).toHaveText(/^\d+$/);
    const baseline = Number(await renewalCount.innerText());
    const occupiedBox = await staff.getByRole('link', { name: /^Total Occupied Rooms/ }).boundingBox();
    const renewalBox = await renewalCard.boundingBox();
    assert.ok(Math.abs(occupiedBox.x - renewalBox.x) < 2 && renewalBox.y > occupiedBox.y);

    step = 'open Move-Out start and select the synthetic tenant';
    await staff.goto(root + '/move-out/create');
    await staff.getByLabel('Current tenant and agreement term').selectOption(String(fixture.tenantId));
    step = 'submit the new Move-Out record';
    await staff.getByRole('button', { name: 'Start record', exact: true }).click();
    await staff.waitForURL(/\/move-out\/\d+$/);
    const moveOutUrl = staff.url();
    step = 'verify the new Move-Out detail belongs to the test tenant';
    await expect(staff.getByRole('heading', { name: fixture.tenantName })).toBeVisible();
    step = 'verify the explicit renewal form action and its test recipient';
    await staff.getByRole('button', { name: 'Record renewal request and email tenancy form' }).click();
    await expect(staff.getByText('Email recipient ' + fixture.tenantEmail)).toBeVisible();

    step = 'record Renewal Requested through the real controller with mail held in memory';
    const formUrl = await hold();
    await staff.reload();
    await expect(staff.getByText('Renewal requested and form sent', { exact: false })).toBeVisible();
    await expect(complete).toHaveCount(0);
    await staff.goto(dashboardUrl);
    await expect(renewalCount).toHaveText(String(baseline));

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

    step = 'verify and capture the pending dashboard and synthetic list row';
    await staff.goto(dashboardUrl);
    await expect(renewalCount).toHaveText(String(baseline + 1));
    await staff.locator('.ai-summary').screenshot({ path: 'proof/TKT-NLDLJB-dashboard-pending.png', animations: 'disabled' });
    await renewalCard.click();
    const row = staff.getByRole('row').filter({ hasText: fixture.tenantName });
    await expect(row).toContainText(fixture.propertyName);
    await expect(row).toContainText('Pre-Tenancy Form submitted');
    await row.screenshot({ path: 'proof/TKT-NLDLJB-pending-tenant.png', animations: 'disabled' });
    await row.getByRole('link', { name: /View move-out record/ }).click();
    await expect(staff).toHaveURL(moveOutUrl);
    await expect(staff.getByRole('link', { name: 'View submitted renewal form' })).toBeVisible();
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
    await staff.goto(moveOutUrl);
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
        .screenshot({ path: 'proof/TKT-NLDLJB-saved-agreements.png', animations: 'disabled' });

    step = 'verify the completed renewal is out of the pending dashboard count';
    await staff.goto(dashboardUrl);
    await expect(renewalCount).toHaveText(String(baseline));
    await staff.locator('.ai-summary').screenshot({ path: 'proof/TKT-NLDLJB-dashboard-completed.png', animations: 'disabled' });
    await renewalCard.click();
    await expect(staff.getByRole('row').filter({ hasText: fixture.tenantName })).toHaveCount(0);
    console.log('PASS: staged Dashboard placement and count, linked anonymous form, saved term, signed PDF filing, old PDF download, and completed history.');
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
