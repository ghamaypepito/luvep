import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const url = fixture.origin + '/portal/accommodation/calendar';
const browser = await chromium.launch();
const page = await browser.newPage({ timezoneId: 'Pacific/Auckland', locale: 'en-NZ', viewport: { width: 1440, height: 950 } });
page.setDefaultTimeout(12000);
const [inspection, catchup, overlap] = fixture.events;
const eventButton = (target, title) => target.getByRole('button', { name: new RegExp(title) });
const drawer = (target, title) => target.getByRole('heading', { name: title, exact: true }).locator('../..');

async function openAgenda(target) {
    await target.goto(url);
    await expect(target).toHaveURL(url);
    await target.getByRole('button', { name: /^agenda$/i }).click();
}

async function createEvent(title, start, end) {
    await page.getByRole('button', { name: 'Add event', exact: true }).click();
    const form = page.getByRole('form', { name: 'Add event', exact: true });
    await form.getByRole('textbox').first().fill(title);
    await form.getByLabel('Start date', { exact: true }).fill(fixture.date);
    await form.getByLabel('End date', { exact: true }).fill(fixture.date);
    await form.getByLabel('Start time', { exact: true }).fill(start);
    await form.getByLabel('End time', { exact: true }).fill(end);
    await form.getByRole('button', { name: 'Create event', exact: true }).click();
    await expect(form).toBeHidden();
}

async function sameDay(target) {
    const group = eventButton(target, inspection).locator('../..');
    await expect(group).toContainText(/Tue,? 15 Dec/i);
    await expect(eventButton(group, inspection)).toContainText('11:00 am');
    await expect(eventButton(group, catchup)).toContainText('2:00 pm');
    await expect(eventButton(group, overlap)).toContainText('2:30 pm');
}

let step = 'sign in to staging';
try {
    await page.goto(fixture.origin + '/login');
    await expect(page).toHaveURL(fixture.origin + '/login');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(fixture.origin + '/portal/accommodation/**');
    step = 'save all three events on December 15 in Auckland';
    await openAgenda(page);
    await createEvent(inspection, '11:00', '13:00');
    await createEvent(catchup, '14:00', '15:00');
    await createEvent(overlap, '14:30', '15:30');
    await openAgenda(page);
    await sameDay(page);

    step = 'verify catch-up then edit its start and end times';
    await eventButton(page, catchup).click();
    await expect(drawer(page, catchup)).toContainText(/Tuesday, 15 December.*2:00 pm – 3:00 pm NZ time/);
    await drawer(page, catchup).getByRole('button', { name: 'Edit', exact: true }).click();
    const edit = page.getByRole('form', { name: 'Edit event', exact: true });
    await expect(edit.getByLabel('Start date', { exact: true })).toHaveValue(fixture.date);
    await expect(edit.getByLabel('End date', { exact: true })).toHaveValue(fixture.date);
    await expect(edit.getByLabel('Start time', { exact: true })).toHaveValue('14:00');
    await expect(edit.getByLabel('End time', { exact: true })).toHaveValue('15:00');
    await edit.getByLabel('Start time', { exact: true }).fill('14:05');
    await edit.getByLabel('End time', { exact: true }).fill('15:10');
    await edit.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(edit).toBeHidden();
    await openAgenda(page);
    await eventButton(page, catchup).click();
    await expect(drawer(page, catchup)).toContainText(/Tuesday, 15 December.*2:05 pm – 3:10 pm NZ time/);
    await drawer(page, catchup).getByRole('button', { name: 'Edit', exact: true }).click();
    await edit.getByLabel('Start time', { exact: true }).fill('14:00');
    await edit.getByLabel('End time', { exact: true }).fill('15:00');
    await edit.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(edit).toBeHidden();

    step = 'verify matching dates and times in a browser outside Auckland';
    const remote = await browser.newPage({
        timezoneId: 'America/Los_Angeles', locale: 'en-NZ', viewport: { width: 1440, height: 950 },
        storageState: await page.context().storageState(),
    });
    await openAgenda(remote);
    await sameDay(remote);
    for (const [title, time] of [[inspection, '11:00 am – 1:00 pm'], [catchup, '2:00 pm – 3:00 pm'], [overlap, '2:30 pm – 3:30 pm']]) {
        await eventButton(remote, title).click();
        await expect(drawer(remote, title)).toContainText(time + ' NZ time');
        if (title === catchup) {
            await drawer(remote, title).locator('h2').locator('..').screenshot({ path: 'proof/TKT-GP53BH-saved-catch-up.png' });
        }
        await openAgenda(remote);
    }
    console.log('GP53BH verified: all three events on Tuesday 15 December, overlapping events, persisted edit, and identical NZ display across browser time zones.');
} catch (error) {
    console.error(`Calendar staging check failed at ${step}: ${error.name}`);
    if (step !== 'sign in to staging') {
        console.error(error.message.split('\n').filter(line => /waiting for|locator\(|getByRole|getByLabel|Expected|Received|Timeout/.test(line)).slice(0, 10).join('\n'));
    }
    process.exitCode = 1;
} finally {
    await browser.close();
}
