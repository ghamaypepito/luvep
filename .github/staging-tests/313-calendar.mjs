import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const phase = process.argv[3];
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const calendar = '/admin/my-task-calendar';
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1512, height: 1000 }, timezoneId: 'Pacific/Auckland' });
const errors = [];
page.on('pageerror', (error) => errors.push(error.name));
page.on('response', (response) => {
    const url = new URL(response.url());
    if (url.origin === fixture.origin && (url.pathname.startsWith(calendar) || url.pathname === '/notifications') && response.status() >= 500) {
        errors.push(response.status());
    }
});
const button = (name) => page.getByRole('button', { name, exact: true });
const list = page.getByRole('region', { name: 'Task list' });
const review = 'Review today’s priorities';
const overdue = 'Reconcile yesterday’s report';
const upcoming = 'Prepare tomorrow’s agenda';
const done = 'Completed check-in';
const calendarRegion = () => page.getByRole('region', { name: 'Calendar', exact: true });

async function addTask(title, date) {
    await button('Add task').click();
    await page.getByLabel('Task', { exact: true }).fill(title);
    await page.getByLabel('Due date').fill(date);
    await button('Save task').click();
    await expect(list.getByText(title, { exact: true })).toBeVisible();
}

let step = 'sign in as the temporary staging Admin';
try {
    await page.goto(fixture.origin + '/login');
    await page.getByLabel('Your Email').fill(fixture.email);
    await page.locator('input[type=password]').fill(fixture.password);
    await button('Login').click();
    await page.waitForURL(url => url.pathname !== '/login');

    if (phase === 'calendar') {
        step = 'open My Task Calendar and confirm the signed-in Admin role';
        await page.goto(fixture.origin + calendar);
        await expect(calendarRegion()).toBeVisible();
        await expect(page.getByRole('heading', { name: 'My Task Calendar', exact: true })).toHaveCount(1);
        const props = JSON.parse(await page.locator('#app').getAttribute('data-page')).props;
        assert.equal(props.auth.user.role, 'admin');
        assert.equal(props.today, fixture.today);
        step = 'create tasks for yesterday, today and tomorrow using the calendar';
        await addTask(overdue, fixture.yesterday);
        await addTask(review, fixture.today);
        await addTask(upcoming, fixture.tomorrow);
        await addTask(done, fixture.today);
        await list.getByRole('checkbox', { name: 'Complete ' + done }).click();
        await expect(list.getByRole('checkbox', { name: 'Reopen ' + done })).toBeChecked();

        step = 'confirm an unfinished task carries into Today once and retains yesterday’s deadline';
        await page.goto(fixture.origin + calendar);
        await expect(list.getByRole('heading', { name: 'Today’s tasks', exact: true })).toBeVisible();
        await expect(list.getByText(overdue, { exact: true })).toHaveCount(1);
        await expect(list.getByText(review, { exact: true })).toBeVisible();
        const original = new Intl.DateTimeFormat('en-NZ', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' })
            .format(new Date(fixture.yesterday + 'T00:00:00Z'));
        await expect(list.getByText('Overdue · ' + original, { exact: true })).toBeVisible();
        await expect(list.getByText(upcoming, { exact: true })).toHaveCount(0);
        await page.screenshot({ path: 'proof/01-admin-task-calendar.png', fullPage: true, animations: 'disabled' });
        console.log('Admin created and completed calendar tasks. The unfinished earlier task carried over exactly once with its original due date.');
    } else {
        assert.equal(phase, 'reminders');
        step = 'read all three real notifications after retrying the reminder command';
        await page.goto(fixture.origin + '/notifications');
        await expect(page.getByRole('heading', { name: 'Notifications', exact: true }).last()).toBeVisible();
        const checks = [
            ['Tasks due tomorrow', '1 due tomorrow.'],
            ["Today's tasks", '1 due today · 1 overdue.'],
            ['Tasks now overdue', '1 unfinished from yesterday.'],
        ];
        for (const [title, body] of checks) {
            const row = page.getByRole('listitem').filter({ has: page.getByText(title, { exact: true }) });
            await expect(row).toHaveCount(1);
            await expect(row.getByText(body, { exact: true })).toBeVisible();
        }
        await page.screenshot({ path: 'proof/02-admin-calendar-notifications.png', fullPage: true, animations: 'disabled' });
        step = 'open the upcoming reminder and verify it selects the correct calendar day';
        await page.getByText('Tasks due tomorrow', { exact: true }).click();
        await page.waitForURL(url => url.pathname === calendar && url.searchParams.get('day') === fixture.tomorrow);
        await expect(calendarRegion()).toBeVisible();
        await expect(list.getByText(upcoming, { exact: true })).toBeVisible();
        console.log('Advance, Today and newly overdue notifications rendered once each. The advance reminder opened the correct calendar date.');
    }
    assert.deepEqual(errors, []);
} catch (error) {
    // Only report the first diagnostic line, with exact fixture credentials redacted.
    const message = String(error.message).split('\n')[0]
        .replaceAll(fixture.password, '[redacted]').replaceAll(fixture.email, '[redacted]');
    console.error('Staging assertion failed while attempting to ' + step + ': ' + message);
    process.exitCode = 1;
} finally {
    await browser.close();
}
