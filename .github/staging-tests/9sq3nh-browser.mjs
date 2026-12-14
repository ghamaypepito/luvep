import { mkdirSync, readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const origin = 'http://127.0.0.1:8000';
const profile = origin + '/portal/immigration/leads/' + fixture.leadId;
const reportUrl = origin + '/portal/immigration/reports?preset=custom&from=' + fixture.activityDate + '&to=' + fixture.activityDate;
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1500, height: 1000 } });
mkdirSync('proof', { recursive: true });
const button = (name) => page.getByRole('button', { name, exact: true });
const records = [
    ['Called the lead to introduce our services.', '1', 'contacted'],
    ['Called again with appointment options.', '4', 'follow_up'],
    ['The lead replied and chose a time.', '7', 'response'],
];
const report = page.getByRole('region', { name: 'My new lead follow-ups' });
let step = 'sign in as the synthetic Immigration Manager';

try {
    await page.goto(origin + '/login');
    await page.getByLabel('Your Email').fill(fixture.email);
    await page.locator('input[type=password]').fill(fixture.password);
    await button('Login').click();
    await page.waitForURL(url => url.pathname !== '/login');

    step = 'post three ordinary Internal Notes through Add note';
    await page.goto(profile);
    for (const [text] of records) {
        await button('Add note').click();
        await page.getByRole('textbox', { name: 'Internal note', exact: true }).fill(text);
        await button('Post').click();
        await expect(page.getByText(text, { exact: true })).toBeVisible();
    }

    step = 'reproduce the original zero-count behavior for unclassified notes';
    await page.goto(reportUrl);
    await expect(report.locator('dd')).toHaveText(['0', '0', '0']);

    step = 'classify the original notes using their activity date';
    await page.goto(profile);
    for (const [text, day, activity] of records) {
        const note = page.getByRole('listitem').filter({ has: page.getByText(text, { exact: true }) });
        const action = note.getByRole('button', { name: 'Add to follow-up report', exact: true });
        await action.click();
        await note.locator('select[name=day]').selectOption(day);
        await note.locator('select[name=activity]').selectOption(activity);
        await note.locator('select[name=channel]').selectOption('phone');
        await note.locator('input[name=date]').fill(fixture.activityDate);
        if (activity === 'follow_up') {
            await note.screenshot({ path: 'proof/01-add-note-to-follow-up-report.png', animations: 'disabled' });
        }
        await note.getByRole('button', { name: 'Save activity', exact: true }).click();
        await expect(action).toHaveCount(0);
        await expect(note.getByText(text, { exact: true })).toBeVisible();
    }

    step = 'verify all three counts, the same three notes and report-period filtering';
    await page.goto(reportUrl);
    await expect(report.locator('dd')).toHaveText(['1', '1', '1']);
    await expect(report.locator('tbody tr')).toHaveCount(3);
    for (const [text] of records) {
        await expect(report.getByText(text, { exact: true })).toHaveCount(1);
    }
    await report.screenshot({ path: 'proof/02-immigration-follow-up-report.png', animations: 'disabled' });
    await page.goto(origin + '/portal/immigration/reports?preset=today');
    await expect(report.locator('dd')).toHaveText(['0', '0', '0']);
    console.log('Browser verified three original notes, all three counters, and the NZ date filter.');
} catch (error) {
    const message = String(error.message).split('\n')[0]
        .replaceAll(fixture.email, '[redacted]').replaceAll(fixture.password, '[redacted]');
    console.error('Failed to ' + step + ': ' + message);
    process.exitCode = 1;
} finally {
    await browser.close();
}
