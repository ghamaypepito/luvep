import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const url = `${fixture.origin}/portal/education/leads/${fixture.leadId}?nav=students`;
const browser = await chromium.launch();
const page = await browser.newPage({ timezoneId: 'Pacific/Auckland', locale: 'en-NZ', viewport: { width: 1500, height: 1050 } });
page.setDefaultTimeout(14000);
const profile = page.getByRole('region', { name: 'School enrolment', exact: true });
const identity = page.getByRole('heading', { name: 'Taylor Student', exact: true });
const stage = page.locator('button[title="Change Education stage"]');
const screenshotPath = name => `proof/TKT-AR2G0N-${name}.png`;

async function captureHeader(name) {
    await identity.scrollIntoViewIfNeeded();
    const headerBox = await identity.boundingBox();
    const profileBox = await profile.boundingBox();
    const left = Math.max(0, Math.floor(profileBox.x) - 8);
    const top = Math.max(0, Math.floor(headerBox.y) - 22);
    await page.screenshot({
        path: screenshotPath(name),
        clip: { x: left, y: top, width: Math.ceil(profileBox.width) + 16,
            height: Math.ceil(profileBox.y + profileBox.height) - top + 12 },
        animations: 'disabled',
    });
}

let step = 'sign in to staging';
try {
    await page.goto(fixture.origin + '/login');
    await expect(page).toHaveURL(fixture.origin + '/login');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(fixture.origin + '/portal/education/**');
    await page.goto(url);
    await expect(page).toHaveURL(url);
    step = 'verify linked school, programme and dates on the profile';
    await expect(identity).toBeVisible();
    await expect(profile).toContainText(fixture.schools[0]);
    await expect(profile).toContainText(fixture.programs[0]);
    await expect(profile).toContainText('2 Dec 2025');
    await expect(profile).toContainText('2 Nov 2026');
    await expect(stage).toHaveText('School Enrolment');
    const [nameBox, stageBox] = await Promise.all([identity.boundingBox(), stage.boundingBox()]);
    assert.ok(stageBox.y >= nameBox.y + nameBox.height);
    await captureHeader('01-linked-profile');

    step = 'capture and submit the enrolment editor';
    await profile.getByRole('button', { name: 'Edit enrolment', exact: true }).click();
    const form = profile.getByRole('form', { name: 'Edit enrolment', exact: true });
    await expect(form.getByLabel('Intake', { exact: true })).toHaveValue('2025-12-02');
    await expect(form.getByLabel('Start date', { exact: true })).toHaveValue('2025-12-02');
    await expect(form.getByLabel('End date', { exact: true })).toHaveValue('2026-11-02');
    await form.getByRole('combobox', { name: 'School', exact: true }).selectOption(String(fixture.schoolIds[1]));
    await form.getByRole('combobox', { name: 'Programme', exact: true }).selectOption(String(fixture.programIds[1]));
    await form.getByLabel('Intake', { exact: true }).fill('2025-12-03');
    await form.getByLabel('Start date', { exact: true }).fill('2025-12-04');
    await form.getByLabel('End date', { exact: true }).fill('2026-11-04');
    await profile.screenshot({ path: screenshotPath('02-edit-enrolment'), animations: 'disabled' });
    await form.getByRole('button', { name: 'Save enrolment', exact: true }).click();
    await expect(form).toBeHidden();
    await page.reload();
    await expect(profile).toContainText(fixture.schools[1]);
    await expect(profile).toContainText(fixture.programs[1]);
    for (const value of ['3 Dec 2025', '4 Dec 2025', '4 Nov 2026']) {
        await expect(profile).toContainText(value);
    }
    await expect(stage).toHaveText('School Enrolment');

    step = 'verify and change the Education stage from under the name';
    await stage.click();
    const list = page.getByRole('listbox');
    await expect(list.getByRole('option', { name: 'School Enrolment', exact: true })).toHaveAttribute('aria-selected', 'true');
    await captureHeader('03-education-stage-dropdown');
    await list.getByRole('option', { name: 'Started Course', exact: true }).click();
    await expect(stage).toHaveText('Started Course');
    await page.reload();
    await expect(stage).toHaveText('Started Course');
    await expect(profile).toContainText(fixture.programs[1]);
    await captureHeader('04-saved-updates');
    step = 'edit and reload the referee through the existing student profile';
    const informationTab = page.getByRole('button', { name: /^Profile information/ });
    const personal = page.getByRole('heading', { name: '1. Personal Information' }).locator('../..');
    await informationTab.click();
    await expect(personal.getByText('Original test referee', { exact: true })).toBeVisible();
    await personal.getByRole('button', { name: 'Edit', exact: true }).click();
    const referral = personal.getByPlaceholder('Who referred them');
    await expect(referral).toHaveValue('Original test referee');
    await referral.fill('Updated test referee');
    await personal.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(personal.getByText('Updated test referee', { exact: true })).toBeVisible();
    await page.reload();
    await expect(profile).toContainText(fixture.programs[1]);
    await expect(stage).toHaveText('Started Course');
    await informationTab.click();
    const savedReferral = personal.getByText('Updated test referee', { exact: true });
    await expect(savedReferral).toBeVisible();
    await savedReferral.locator('..').screenshot({ path: screenshotPath('05-saved-referee'), animations: 'disabled' });
    console.log('Referee updated from Profile information and retained after reload.');
    console.log('Staging Education profile passed: linked enrolment shown at the top, changes retained after reload, and Education stage updated independently.');
} catch (error) {
    console.error(`Staging profile check failed at ${step}: ${error.name}`);
    if (step !== 'sign in to staging') {
        console.error(error.message.split('\n').filter(line => /waiting for|locator\(|getByRole|getByLabel|Expected|Received|Timeout|Assertion/.test(line)).slice(0, 12).join('\n'));
    }
    process.exitCode = 1;
} finally {
    await browser.close();
}
