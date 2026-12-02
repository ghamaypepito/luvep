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

    step = 'verify the redesigned Recent Activity panel and full Education notes';
    const activities = education.getByRole('region', { name: 'Recent Activity', exact: true });
    await expect(activities).toBeVisible();
    const panel = await activities.boundingBox();
    const header = await educationPicker.boundingBox();
    if (!panel || !header || panel.y <= header.y || panel.y >= options.viewport.height) {
        throw new Error('Recent Activity is not below the header within the initial viewport');
    }
    const olderNote = activities.getByRole('listitem').filter({ hasText: fixture.olderNote.split('\n')[0] });
    await expect(olderNote).toContainText(fixture.olderNote);
    await expect(olderNote).toContainText('Staging QA education');
    await activities.getByRole('button', { name: 'Add note', exact: true }).click();
    await activities.getByRole('textbox', { name: 'Internal note' }).fill(fixture.newNote);
    await activities.getByRole('button', { name: 'Post', exact: true }).click();
    const newNote = activities.getByRole('listitem').filter({ hasText: fixture.newNote.split('\n')[0] });
    await expect(newNote).toContainText(fixture.newNote);
    if ((await newNote.boundingBox()).y >= (await olderNote.boundingBox()).y) throw new Error('New note is out of order');
    await immigration.goto(`${fixture.origin}/portal/immigration/leads/${fixture.leadId}`);
    const sharedNotes = immigration.getByRole('region', { name: 'Recent Activity', exact: true });
    await expect(sharedNotes.getByRole('listitem').filter({ hasText: fixture.newNote.split('\n')[0] })).toContainText(fixture.newNote);
    await expect(sharedNotes.getByRole('listitem').filter({ hasText: fixture.olderNote.split('\n')[0] })).toContainText('Staging QA education');
    await activities.screenshot({ path: 'proof/TKT-RLKO4E-recent-activity.png' });
    await sharedNotes.screenshot({ path: 'proof/TKT-RLKO4E-immigration-view.png' });
    await educationPicker.locator('../..').screenshot({ path: 'proof/TKT-73B5SE-independent-stages.png' });
    console.log('Recent Activity appeared near the top. Education and Immigration saw the full notes in order with the author.');

    step = 'log Day 1, Day 4 and Day 7 follow-ups from a separate new lead';
    await immigration.goto(`${fixture.origin}/portal/immigration/leads/${fixture.pipelineLeadId}`);
    const newLeadActivity = immigration.getByRole('region', { name: 'Recent Activity', exact: true });
    const toggle = immigration.getByText('Record new lead follow-up', { exact: true });
    const submit = immigration.getByRole('button', { name: 'Save activity', exact: true });
    const plans = [
        ['1', 'contacted', 'email', 'Initial contact'],
        ['4', 'follow_up', 'whatsapp', 'Follow-up made'],
        ['7', 'response', 'whatsapp', 'Response received'],
    ];
    for (const [day, activity, channel, label] of plans) {
        if (!await submit.isVisible()) await toggle.click();
        await immigration.locator('select[name="day"]').selectOption(day);
        await immigration.locator('select[name="activity"]').selectOption(activity);
        await immigration.locator('select[name="channel"]').selectOption(channel);
        await immigration.locator('textarea[name="details"]').fill(`Staging QA Day ${day} outcome.`);
        await submit.click();
        const entry = newLeadActivity.getByRole('listitem').filter({ hasText: `Immigration Day ${day}` });
        await expect(entry).toContainText(label);
        await expect(entry).toContainText(`Staging QA Day ${day} outcome.`);
        await expect(entry).toContainText('Staging QA immigration_manager');
    }
    await newLeadActivity.screenshot({ path: 'proof/TKT-QHWJGG-follow-up-activity.png' });
    console.log('All three follow-ups appeared in the same Recent Activity panel after saving.');

    step = 'verify the Immigration weekly report and date filter';
    await immigration.goto(`${fixture.origin}/portal/immigration/reports?preset=this_week`);
    const report = immigration.getByRole('region', { name: 'My new lead follow-ups', exact: true });
    for (const label of ['Distinct leads contacted', 'Follow-ups made', 'Responses received']) {
        await expect(report.getByText(label, { exact: true }).locator('..').locator('dd')).toHaveText('1');
    }
    for (const [day, , , label] of plans) {
        const row = report.getByRole('row').filter({ hasText: `Staging QA Day ${day} outcome.` });
        await expect(row).toContainText(label);
        await expect(row).toContainText('New Leads');
        await expect(row.getByRole('link')).toHaveAttribute('href', `/portal/immigration/leads/${fixture.pipelineLeadId}`);
    }
    await report.screenshot({ path: 'proof/TKT-QHWJGG-weekly-report.png' });
    await immigration.goto(`${fixture.origin}/portal/immigration/reports?preset=last_week`);
    await expect(report.getByText('No follow-up activity recorded for this period.')).toBeVisible();
    console.log('Weekly report showed one distinct lead, one follow-up and one response. Last week excluded all three entries.');
} catch (error) {
    console.error(`Staging browser test stopped while trying to ${step} (${error.name}).`);
    process.exitCode = 1;
} finally {
    await browser.close();
}
