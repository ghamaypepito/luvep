import assert from 'node:assert/strict';
import { mkdir, readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1440, height: 960 } });
const directory = '/portal/immigration/employers';
const expectedStages = [
    'For Assessment', 'Endorsed', 'Engagement & Invoice Sent', 'Engagement Signed', 'Invoice Paid',
    'Request to Lodge', 'Job Check Lodged', 'Request for Information', 'Approved Job Check', 'Declined Job Check', 'Withdrawn',
];
const stageSelect = () => page.locator('label').filter({
    has: page.getByText('Employer stage', { exact: true }),
}).locator('select');
let step = 'sign in as temporary Immigration manager';
try {
    await page.goto(fixture.origin + '/login');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(fixture.origin + '/portal/immigration/**');

    step = 'verify the new employer defaults and stage order';
    const filtered = `${fixture.origin}${directory}?search=${encodeURIComponent(fixture.identifier)}`;
    assert.equal((await page.goto(filtered)).status(), 200);
    await page.getByText('Add employer', { exact: true }).filter({ visible: true }).first().click();
    const newStage = stageSelect();
    await expect(newStage).toHaveValue('for_assessment');
    const stages = await newStage.locator('option').allTextContents();
    assert.deepEqual(stages.slice(1), expectedStages);
    console.log('PASS: all 11 Employer List stages appear in the approved order and new employers default to For Assessment.');

    step = 'save an employer stage and verify its Job Check remains separate';
    const profile = `${fixture.origin}${directory}/${fixture.employerId}`;
    assert.equal((await page.goto(profile)).status(), 200);
    await page.getByText('Edit employer', { exact: true }).click();
    await stageSelect().selectOption('endorsed');
    const saving = page.waitForResponse(response => response.request().method() === 'PATCH'
        && new URL(response.url()).pathname === `/portal/immigration/employer-job-checks/employers/${fixture.employerId}`);
    await page.getByRole('button', { name: 'Save employer', exact: true }).click();
    assert.ok([302, 303].includes((await saving).status()));
    const overview = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Employer overview' }) });
    await expect(overview.locator('dd').filter({ hasText: /^Endorsed$/ })).toBeVisible();
    await expect(page.getByText(/Intake and onboarding/)).toBeVisible();
    await mkdir('proof', { recursive: true });

    assert.equal((await page.goto(filtered)).status(), 200);
    const row = page.getByRole('row').filter({ hasText: fixture.legalName });
    await expect(row.getByText('Endorsed', { exact: true })).toBeVisible();
    step = 'verify the directory headers and both sort directions';
    assert.equal(new URL(page.url()).pathname, directory);
    const table = page.getByRole('table').filter({ has: row });
    await expect(table.getByRole('columnheader')).toHaveText(['Employer', 'Stage', 'Refer', 'Updated', 'Actions']);
    const names = ['Staging QA Bakery', fixture.legalName, 'Staging QA Workshop'];
    const links = table.locator('tbody').getByRole('link');
    const header = label => table.getByRole('columnheader', { name: label, exact: true });
    await expect(links).toHaveText(names);

    async function sort(label, status, expected) {
        step = 'sort ' + label + ' ' + status;
        await header(label).getByRole('button', { name: label, exact: true }).click();
        await expect(header(label)).toHaveAttribute('aria-sort', status);
        await expect(links).toHaveText(expected);
    }

    await sort('Employer', 'descending', [...names].reverse());
    await sort('Employer', 'ascending', names);
    await sort('Stage', 'ascending', [names[1], names[2], names[0]]);
    await page.screenshot({ path: 'proof/TKT-TGMBWL-employer-stage-ascending.png', animations: 'disabled' });
    await sort('Stage', 'descending', [names[0], names[2], names[1]]);
    await page.screenshot({ path: 'proof/TKT-TGMBWL-employer-stage-descending.png', animations: 'disabled' });
    await sort('Updated', 'ascending', [names[2], names[0], names[1]]);
    await sort('Updated', 'descending', [names[1], names[0], names[2]]);
    await row.getByRole('button', { name: 'Actions for ' + fixture.legalName, exact: true }).click();
    await expect(page.getByRole('menu').getByRole('link', { name: 'Open documents', exact: true })).toBeVisible();
    console.log('PASS: Employer, workflow Stage, and Updated sort in both directions. Docs is absent and Open documents stays in the menu.');
} catch (error) {
    const location = error.stack?.match(/employer-directory-sorting-proof\.mjs:\d+:\d+/)?.[0];
    console.error(`FAIL: ${step}${location ? ` at ${location}` : ''}`);
    process.exitCode = 1;
} finally {
    await browser.close();
}
