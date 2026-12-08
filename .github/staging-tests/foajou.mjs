import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const browser = await chromium.launch();
const visa = 'Partner of a Worker Work Visa';
const screenshot = (locator, name) => locator.screenshot({
    path: 'proof/TKT-FOAJOU-' + name + '.png', animations: 'disabled',
});
let step = 'client sign in';

async function signIn(email, password, portalPattern) {
    const page = await browser.newPage({ viewport: { width: 1510, height: 1040 }, timezoneId: 'Pacific/Auckland' });
    page.setDefaultTimeout(18000);
    await page.goto(fixture.origin + '/login');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(portalPattern);
    return page;
}

try {
    const client = await signIn(fixture.email, fixture.password, fixture.origin + '/portal/lead/**');
    step = 'start from the matching Forms card';
    await client.goto(fixture.origin + '/portal/lead/forms');
    const card = client.getByRole('button', { name: /Partner of a Worker Work Visa.*Take assessment/i });
    await expect(card).toBeVisible();
    await screenshot(card, '01-forms-card');
    await card.click();
    await expect(client).toHaveURL(fixture.origin + '/portal/lead/visa-assessment');

    step = 'save and reopen the partnership answer';
    const section = client.locator('section').filter({ has: client.getByRole('heading', { name: 'Visa Details', exact: true }) });
    await expect(section.getByText(visa, { exact: false })).toBeVisible();
    await expect(client.getByText(/Which work visa is this information for|Work visa category/)).toHaveCount(0);
    const answer = section.getByText('Currently Living Together', { exact: true })
        .locator('..').getByRole('combobox');
    await answer.selectOption('Yes');
    const saved = client.waitForResponse(response =>
        response.request().method() === 'POST' && new URL(response.url()).pathname === '/portal/lead/visa-assessment',
    );
    await client.getByRole('button', { name: 'Save changes', exact: true }).first().click();
    assert.equal((await saved).status() < 400, true);
    await expect(client.getByText('Assessment saved', { exact: true })).toBeVisible();
    await client.reload();
    await expect(answer).toHaveValue('Yes');
    const savedPage = JSON.parse(await client.locator('[data-page]').getAttribute('data-page'));
    assert.equal(savedPage.props.vif.generated, true);
    await screenshot(section, '02-saved-partnership-assessment');
    await client.close();

    step = 'staff sign in';
    const staff = await signIn(fixture.staffEmail, fixture.staffPassword, fixture.origin + '/portal/**');
    step = 'confirm the original case sees the saved answer';
    const caseUrl = fixture.origin + '/portal/immigration/cases/' + fixture.caseId + '/profile?tab=documents';
    await staff.goto(caseUrl);
    const payload = JSON.parse(await staff.locator('[data-page]').getAttribute('data-page'));
    assert.equal(payload.props.intake.type, 'family');
    assert.equal(payload.props.intake.data.partner_living_together, 'Yes');
    assert.equal(payload.props.lead.inz_visa_type, visa);

    const staffData = await staff.request.get(
        fixture.origin + '/portal/immigration/intakes/family/' + payload.props.intake.data.id + '/data',
        { headers: { Accept: 'application/json' } },
    );
    assert.equal(staffData.status(), 200);
    const assessment = await staffData.json();
    const fields = assessment.sections.flatMap(section => section.fields);
    assert.equal(fields.find(field => field.key === 'partner_living_together')?.value, 'Yes');
    assert.equal(fields.find(field => field.key === 'visa_type')?.value, visa);
    const caseName = staff.getByRole('heading', { name: fixture.name, exact: true }).first();
    await expect(caseName).toBeVisible();
    const caseHeader = caseName.locator('xpath=ancestor::div[contains(@class,"rounded")][1]');
    if (await caseHeader.count()) await screenshot(caseHeader, '03-linked-immigration-case');
    console.log('Verified the Forms card, the reopened answer, and the same answer on the original case and in the staff assessment data.');
} catch (error) {
    console.error('Staging verification failed during ' + step + ': ' + error.name);
    if (!step.endsWith('sign in')) console.error(error.message);
    process.exitCode = 1;
} finally {
    await browser.close();
}
