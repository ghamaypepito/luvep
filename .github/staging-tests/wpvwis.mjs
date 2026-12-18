import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const date = new Intl.DateTimeFormat('en-NZ', {
    timeZone: 'Pacific/Auckland', weekday: 'long', day: 'numeric', month: 'long', year: 'numeric',
}).format(new Date(fixture.clock));
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1440, height: 1000 }, locale: 'en-NZ', timezoneId: 'Pacific/Auckland' });
const errors = [];
page.on('pageerror', error => errors.push(error.name));
page.on('response', response => {
    if (response.url().startsWith(fixture.origin + '/') && response.status() >= 500) errors.push(response.status());
});

const dateButton = page.getByRole('button', { name: 'View schedule for ' + date, exact: true });
const overflow = page.getByRole('button', { name: '+3 more events on ' + date, exact: true });
const modal = page.getByRole('dialog', { name: date, exact: true });
const closeModal = modal.getByRole('button', { name: 'Close daily schedule', exact: true });
const timeLabel = value => {
    const [hours, minutes] = value.split(':');
    return (Number(hours) % 12 || 12) + ':' + minutes + (Number(hours) < 12 ? ' am' : ' pm');
};

async function checkSchedule() {
    const rows = modal.getByRole('listitem');
    await expect(modal).toBeVisible();
    await expect(rows).toHaveCount(6);
    for (const [index, event] of fixture.expected.entries()) {
        const row = rows.nth(index);
        await expect(row.getByText(event.title, { exact: true })).toBeVisible();
        await expect(row.getByText(timeLabel(event.time), { exact: true })).toBeVisible();
    }
}

let step = 'sign in with the staging Accommodation account';
try {
    await page.goto(fixture.origin + '/login');
    await page.getByLabel('Your Email').fill(fixture.email);
    await page.locator('input[type=password]').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');
    await page.clock.setFixedTime(new Date(fixture.clock));
    await page.goto(fixture.origin + '/portal/accommodation/calendar');

    step = 'verify the three-event preview and open the date';
    await expect(overflow).toBeVisible();
    const cell = dateButton.locator('xpath=..');
    await expect(cell.getByRole('button')).toHaveCount(5);
    await cell.screenshot({ path: 'proof/month-cell-plus-3-more.png', animations: 'disabled' });
    await dateButton.click();
    await checkSchedule();
    await modal.screenshot({ path: 'proof/schedule-from-date.png', animations: 'disabled' });
    await closeModal.press('Escape');
    await expect(modal).toHaveCount(0);
    await expect(dateButton).toBeFocused();

    step = 'open +3 more and check the same chronological schedule';
    await overflow.click();
    await checkSchedule();
    await modal.screenshot({ path: 'proof/schedule-from-plus-3-more.png', animations: 'disabled' });
    await closeModal.click();
    await expect(modal).toHaveCount(0);
    await expect(overflow).toBeFocused();

    for (const [index, event] of fixture.expected.entries()) {
        step = 'open and verify the details for event ' + (index + 1);
        await overflow.click();
        await modal.getByRole('button', { name: new RegExp(event.title, 'i') }).click();
        await expect(modal).toHaveCount(0);
        const heading = page.getByRole('heading', { name: event.title, exact: true });
        const drawer = heading.locator('xpath=../..');
        await expect(drawer.getByText(event.description, { exact: true })).toBeVisible();
        await expect(drawer.getByText(event.location, { exact: true }).first()).toBeVisible();
        await expect(drawer.getByText('NZ time', { exact: false })).toContainText(timeLabel(event.time));
        await drawer.screenshot({ path: 'proof/event-' + (index + 1) + '-details.png', animations: 'disabled' });
        await drawer.locator(':scope > div').first().getByRole('button').click();
        await expect(heading).toHaveCount(0);
    }

    assert.deepEqual(errors, []);
    console.log('PASS: ' + date + '. The date and +3 more both opened all six events in chronological NZ time. Verified Escape, focus restoration, all six details drawers, and no page errors.');
} catch (error) {
    console.error('Staging failed at ' + step + ' (' + error.name + ').');
    if (error.matcherResult) console.error(String(error.message).split('\n').slice(0, 13).join('\n'));
    process.exitCode = 1;
} finally {
    await browser.close();
}
