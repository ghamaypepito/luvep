import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
if (fixture.origin !== 'https://staging.epathways.co.nz') throw new Error('Unexpected test origin');

const browser = await chromium.launch();
const options = { viewport: { width: 1500, height: 950 } };
const education = await browser.newPage(options);
const immigration = await browser.newPage(options);
const educationPath = `/portal/education/leads/${fixture.leadId}?nav=students`;
let step = 'open staging';

async function login(page, role, portal) {
    await page.goto(`${fixture.origin}/login`);
    await page.locator('#email').fill(fixture.actors[role].email);
    await page.locator('#password').fill(fixture.actors[role].password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(`${fixture.origin}/portal/${portal}/**`);
}

async function openEducationProfile() {
    const response = await education.goto(`${fixture.origin}${educationPath}`);
    if (response.status() !== 200 || !education.url().endsWith(educationPath)) throw new Error('Education profile unavailable');
}

async function setEducationStage(picker, stage) {
    await picker.click();
    await education.getByRole('option', { name: stage, exact: true }).click();
}

function immigrationBadge() {
    return education.getByText('Immigration', { exact: true }).locator('..');
}

async function openCaseRow() {
    const path = '/portal/immigration/cases';
    const response = await immigration.goto(`${fixture.origin}${path}`);
    if (response.status() !== 200 || !immigration.url().endsWith(path)) throw new Error('Immigration cases unavailable');
    await immigration.getByPlaceholder(/Search by name, lead ID/).fill(fixture.reference);
    const row = immigration.getByRole('row').filter({ hasText: fixture.reference });
    await expect(row).toHaveCount(1);
    return row;
}

async function setImmigrationStage(row, previous, next) {
    await row.getByRole('button', { name: previous, exact: true }).click();
    await immigration.getByRole('listbox').getByRole('button', { name: next, exact: true }).click();
    await expect(row.getByRole('button', { name: next, exact: true })).toBeVisible();
}

try {
    step = 'sign in with the two temporary staff accounts';
    await login(education, 'education', 'education');
    await login(immigration, 'immigration_manager', 'immigration');

    step = 'open the Education profile and verify the endorsement';
    await openEducationProfile();
    if (fixture.performHandoff) {
        const initialStage = education.getByTitle('Click to change stage', { exact: true });
        await expect(initialStage).toContainText('School Enrolment');
        await setEducationStage(initialStage, 'Endorsed to Immigration');
        console.log('Education endorsed the test student through Lead Overview.');
    } else {
        console.log('Started from an endorsed fixture because the staging handoff email is enabled.');
    }
    const educationPicker = education.getByTitle('Change Education stage', { exact: true });
    await expect(educationPicker).toContainText('Endorsed to Immigration');
    await expect(immigrationBadge()).toContainText('No stage set');

    step = 'update the Immigration stage from the Cases list';
    await setImmigrationStage(await openCaseRow(), 'Set stage', 'For Assessment');
    await openEducationProfile();
    await expect(educationPicker).toContainText('Endorsed to Immigration');
    await expect(immigrationBadge()).toContainText('For Assessment');
    console.log('Immigration set For Assessment. Education still showed Endorsed to Immigration.');

    step = 'update Education after endorsement and confirm the Immigration case is unchanged';
    await setEducationStage(educationPicker, 'Started Course');
    await expect(educationPicker).toContainText('Started Course');
    await expect(immigrationBadge()).toContainText('For Assessment');
    const caseRow = await openCaseRow();
    await expect(caseRow.getByRole('button', { name: 'For Assessment', exact: true })).toBeVisible();
    console.log('Education set Started Course. The Immigration Cases list still showed For Assessment.');

    step = 'advance Immigration again and verify Education was preserved after reload';
    await setImmigrationStage(caseRow, 'For Assessment', 'Endorsed');
    await openEducationProfile();
    await expect(educationPicker).toContainText('Started Course');
    await expect(immigrationBadge()).toContainText('Endorsed');
    console.log('Immigration advanced to Endorsed. Education still showed Started Course after reloading.');
} catch (error) {
    console.error(`Staging browser test stopped while trying to ${step} (${error.name}).`);
    process.exitCode = 1;
} finally {
    await browser.close();
}
