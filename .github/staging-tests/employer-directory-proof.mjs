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
    step = 'capture the directory with exactly three synthetic employers';
    assert.equal(new URL(page.url()).pathname, directory);
    const summary = page.getByRole('region', { name: 'Employer stage distribution', exact: true });
    await expect(summary).toBeVisible();
    for (const priority of ['Urgent', 'High', 'Medium', 'Low', 'Done', 'No Priority']) {
        await expect(page.getByRole('button', { name: new RegExp('^' + priority + ' ' ) })).toBeVisible();
    }
    const table = page.getByRole('table').filter({ has: row });
    await expect(table.getByRole('row')).toHaveCount(4);
    const examples = [
        [fixture.legalName, 'Endorsed'],
        ['Staging QA Bakery', 'For Assessment'],
        ['Staging QA Workshop', 'Job Check Lodged'],
    ];
    for (const [name, stage] of examples) {
        const example = table.getByRole('row').filter({ hasText: name });
        await expect(example).toHaveCount(1);
        await expect(example.getByRole('cell', { name: stage, exact: true })).toBeVisible();
    }
    await page.screenshot({ path: 'proof/TKT-TGMBWL-list-of-employers.png', animations: 'disabled' });
    for (const label of ['Employer', 'Stage', 'Docs', 'Refer', 'Updated', 'Actions']) {
        await expect(table.getByRole('columnheader', { name: label, exact: true })).toBeVisible();
    }
    const trigger = name => page.getByRole('button', { name: 'Actions for ' + name, exact: true });
    const menu = page.getByRole('menu');
    await trigger(fixture.legalName).click();
    await expect(menu.getByRole('button', { name: 'Request portal access', exact: true })).toBeVisible();
    await expect(menu.getByRole('button', { name: 'Hand off employer', exact: true })).toBeVisible();
    await expect(menu.getByRole('link', { name: 'Open documents', exact: true })).toBeVisible();
    await expect.poll(async () => (await menu.boundingBox())?.x ?? 0).toBeGreaterThan(700);
    await page.screenshot({ path: 'proof/TKT-TGMBWL-employer-actions-request-portal.png', animations: 'disabled' });
    await page.keyboard.press('Escape');
    await trigger('Staging QA Workshop').click();
    await expect(menu.getByText('Portal access', { exact: true })).toBeVisible();
    await expect(menu.getByRole('button', { name: 'Request portal access', exact: true })).toHaveCount(0);
    await expect(menu.getByRole('button', { name: 'Claim / assign', exact: true })).toBeVisible();
    await expect.poll(async () => (await menu.boundingBox())?.x ?? 0).toBeGreaterThan(700);
    await page.screenshot({ path: 'proof/TKT-TGMBWL-employer-actions-portal-active.png', animations: 'disabled' });
    await page.keyboard.press('Escape');
    console.log('PASS: captured the staging Employer directory with three synthetic records and the six directory columns.');
} catch (error) {
    const location = error.stack?.match(/employer-directory-proof\.mjs:\d+:\d+/)?.[0];
    console.error(`FAIL: ${step}${location ? ` at ${location}` : ''}`);
    process.exitCode = 1;
} finally {
    await browser.close();
}
