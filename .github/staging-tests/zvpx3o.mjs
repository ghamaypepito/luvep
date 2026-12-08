import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const url = fixture.origin + '/portal/accommodation/calendar';
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1536, height: 1200 } });
page.setDefaultTimeout(10000);
const form = page.getByRole('form', { name: 'Add event', exact: true });
const day = form.getByRole('checkbox', { name: 'All day', exact: true });
const screenshot = (target, name) => target.screenshot({ path: `proof/TKT-ZVPX3O-${name}.png`, animations: 'disabled' });
const drawerFor = title => page.getByRole('heading', { name: title, exact: true }).locator('../..');
const eventButton = title => page.getByRole('button', { name: new RegExp(title) });

async function openCalendar() {
    await page.goto(url);
    await expect(page).toHaveURL(url);
    await page.getByRole('button', { name: /^agenda$/i }).click();
}

async function openForm(title) {
    await page.getByRole('button', { name: 'Add event', exact: true }).click();
    await form.getByRole('textbox').first().fill(title);
    await form.getByLabel('Start date', { exact: true }).fill(fixture.date);
    await form.getByLabel('End date', { exact: true }).fill(fixture.date);
}

async function save() {
    await form.getByRole('button', { name: 'Create event', exact: true }).click();
    await expect(form).toBeHidden();
}

let step = 'sign in to staging';
try {
    await page.goto(fixture.origin + '/login');
    await expect(page).toHaveURL(fixture.origin + '/login');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(fixture.origin + '/portal/accommodation/**');
    step = 'create timed inspection with two properties';
    await openCalendar();
    await openForm(fixture.timed);
    await form.getByLabel('Start time', { exact: true }).fill('10:00');
    await form.getByLabel('End time', { exact: true }).fill('14:30');
    await form.locator('summary').click();
    for (const name of [/29 Vazey Way \(staging test\)/i, /31 Vazey Way \(staging test\)/i]) {
        await form.getByRole('checkbox', { name }).check();
    }
    await expect(form.locator('summary')).toContainText('2 properties selected');
    await screenshot(form, '01-timed-form');
    await save();
    step = 'reload and verify both saved times and properties';
    await openCalendar();
    await eventButton(fixture.timed).click();
    const timedDrawer = drawerFor(fixture.timed);
    await expect(timedDrawer).toContainText('10:00 am – 2:30 pm NZ time');
    await expect(timedDrawer.getByRole('listitem')).toHaveCount(2);
    await expect(timedDrawer.getByRole('listitem').filter({ hasText: /29 Vazey Way/i })).toBeVisible();
    await expect(timedDrawer.getByRole('listitem').filter({ hasText: /31 Vazey Way/i })).toBeVisible();
    await screenshot(timedDrawer, '02-saved-timed-event');
    step = 'create all-day inspection with no properties';
    await openCalendar();
    await openForm(fixture.allDay);
    await day.check();
    await expect(form.locator('input[type=time]')).toHaveCount(0);
    await expect(form.locator('input[type=date]')).toHaveCount(2);
    await expect(form.locator('summary')).toContainText('None selected');
    await screenshot(form, '03-all-day-form');
    await save();
    step = 'reload and verify saved all-day event';
    await openCalendar();
    await eventButton(fixture.allDay).click();
    const allDayDrawer = drawerFor(fixture.allDay);
    await expect(allDayDrawer).toContainText('All day');
    await expect(allDayDrawer).not.toContainText('NZ time');
    await screenshot(allDayDrawer, '04-saved-all-day-event');
    console.log('Staging Calendar verified: timed inspection with two properties and all-day inspection with no properties, both after reload.');
} catch (error) {
    console.error(`Calendar staging check failed at ${step}: ${error.name}`);
    if (step !== 'sign in to staging') {
        console.error(error.message.split('\n').filter(line => /waiting for|locator\(|getByRole|getByLabel|Expected|Received|Timeout/.test(line)).slice(0, 10).join('\n'));
    }
    process.exitCode = 1;
} finally {
    await browser.close();
}
