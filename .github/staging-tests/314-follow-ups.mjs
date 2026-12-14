import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const origin = 'https://staging.epathways.co.nz';
assert.equal(fixture.origin, origin);
const profile = origin + '/portal/immigration/leads/' + fixture.leadId;
const reportUrl = origin + '/portal/immigration/reports?preset=custom&from=' + fixture.activityDate + '&to=' + fixture.activityDate;
const todayReport = origin + '/portal/immigration/reports?preset=today';
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1512, height: 1000 }, timezoneId: 'Pacific/Auckland' });
const observer = await browser.newPage({ viewport: { width: 1512, height: 1000 }, timezoneId: 'Pacific/Auckland' });
const notes = [
    ['Called the lead to introduce our services.', '1', 'contacted'],
    ['Called again with appointment options.', '4', 'follow_up'],
    ['The lead replied and chose a time.', '7', 'response'],
];
const report = (tab) => tab.getByRole('region', { name: 'My new lead follow-ups' });
const errors = [];
for (const tab of [page, observer]) {
    tab.on('pageerror', (error) => errors.push(error.name));
    tab.on('response', (response) => {
        if (response.url().startsWith(origin + '/portal/immigration/') && response.status() >= 500) errors.push(response.status());
    });
}
let step = 'sign in with the staging Immigration Manager';

async function signIn(tab, email, password) {
    await tab.goto(origin + '/login');
    await tab.getByLabel('Your Email').fill(email);
    await tab.locator('input[type=password]').fill(password);
    await tab.getByRole('button', { name: 'Login', exact: true }).click();
    await tab.waitForURL((url) => url.pathname !== '/login');
}

async function fillActivity(form, day, activity) {
    await form.locator('select[name=day]').selectOption(day);
    await form.locator('select[name=activity]').selectOption(activity);
    await form.locator('select[name=channel]').selectOption('phone');
}

try {
    await signIn(page, fixture.email, fixture.password);
    step = 'post ordinary Internal Notes';
    await page.goto(profile);
    for (const [text] of notes) {
        await page.getByRole('button', { name: 'Add note', exact: true }).click();
        await page.getByRole('textbox', { name: 'Internal note', exact: true }).fill(text);
        await page.getByRole('button', { name: 'Post', exact: true }).click();
        await expect(page.getByText(text, { exact: true })).toBeVisible();
    }

    step = 'confirm the original notes start outside the report';
    await page.goto(reportUrl);
    await expect(report(page).locator('dd')).toHaveText(['0', '0', '0']);

    step = 'add the existing notes to the report and keep their original NZ date';
    await page.goto(profile);
    for (const [text, day, activity] of notes) {
        const note = page.getByRole('listitem').filter({ has: page.getByText(text, { exact: true }) });
        const action = note.getByRole('button', { name: 'Add to follow-up report', exact: true });
        await action.click();
        await fillActivity(note, day, activity);
        await note.locator('input[name=date]').fill(fixture.activityDate);
        if (activity === 'follow_up') {
            await note.screenshot({ path: 'proof/01-add-note-to-follow-up-report.png', animations: 'disabled' });
        }
        await note.getByRole('button', { name: 'Save activity', exact: true }).click();
        await expect(action).toHaveCount(0);
        await expect(note.getByText(text, { exact: true })).toBeVisible();
    }

    step = 'check the three totals and capture the completed report';
    await page.goto(reportUrl);
    await expect(report(page).locator('dd')).toHaveText(['1', '1', '1']);
    await expect(report(page).locator('tbody tr')).toHaveCount(3);
    for (const [text] of notes) {
        await expect(report(page).getByText(text, { exact: true })).toHaveCount(1);
    }
    await report(page).screenshot({ path: 'proof/02-immigration-follow-up-report.png', animations: 'disabled' });
    await page.goto(todayReport);
    await expect(report(page).locator('dd')).toHaveText(['0', '0', '0']);

    step = 'confirm another Immigration Manager cannot classify these notes or see them in their report';
    await signIn(observer, fixture.observerEmail, fixture.observerPassword);
    await observer.goto(profile);
    await expect(observer.getByText(notes[0][0], { exact: true })).toBeVisible();
    await expect(observer.getByRole('button', { name: 'Add to follow-up report', exact: true })).toHaveCount(0);
    await observer.goto(reportUrl);
    await expect(report(observer).locator('dd')).toHaveText(['0', '0', '0']);

    step = 'check the existing Record new lead follow-up form still counts a new entry';
    await page.goto(profile);
    const summary = page.getByText('Record new lead follow-up', { exact: true });
    await summary.click();
    const form = page.locator('details').filter({ has: summary }).locator('form');
    await fillActivity(form, '1', 'contacted');
    await form.locator('textarea[name=details]').fill('Dedicated follow-up form regression check.');
    await form.getByRole('button', { name: 'Save activity', exact: true }).click();
    await expect(form.getByRole('status')).toHaveText('Activity saved.');
    await page.goto(todayReport);
    await expect(report(page).locator('dd')).toHaveText(['1', '0', '0']);
    assert.deepEqual(errors, []);

    console.log('Staging confirmed counts 0/0/0 → 1/1/1, the NZ date boundary, separate staff reports, and the existing new-entry form.');
} catch (error) {
    const message = [fixture.email, fixture.password, fixture.observerEmail, fixture.observerPassword]
        .reduce((value, credential) => value.replaceAll(credential, '[redacted]'), String(error.message).split('\n')[0]);
    console.error('Failed to ' + step + ': ' + message);
    process.exitCode = 1;
} finally {
    await browser.close();
}
