import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const { origin, email, password, title, dueOn, googleConfigured } = JSON.parse(readFileSync(process.argv[2], 'utf8'));
assert.equal(origin, 'https://staging.epathways.co.nz');
const browser = await chromium.launch({ channel: 'chromium' });
try {
    const page = await browser.newPage({ baseURL: origin, viewport: { width: 1440, height: 1040 } });
    await page.goto('/login');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');
    await page.goto('/admin/my-task-calendar?day='+dueOn);
    const tasks = page.getByRole('region', { name: 'Task list', exact: true });
    await tasks.getByRole('button', { name: 'Add task', exact: true }).click();
    await tasks.getByRole('textbox', { name: 'Task', exact: true }).fill(title);
    await tasks.getByRole('button', { name: 'Save task', exact: true }).click();
    await expect(tasks.getByText(title, { exact: true })).toBeVisible();
    await page.reload();
    await expect(tasks.getByText(title, { exact: true })).toBeVisible();
    await tasks.screenshot({ path: 'proof/01-staging-test-task.png' });

    const google = page.getByRole('region', { name: 'Google Calendar', exact: true });
    if (googleConfigured) {
        await expect(google.getByRole('link', { name: 'Connect Google Calendar', exact: true })).toBeVisible();
        const response = await page.request.get('/admin/my-task-calendar/google/connect', { maxRedirects: 0 });
        assert.equal(response.status(), 302);
        const redirect = new URL(response.headers().location);
        assert.equal(redirect.origin, 'https://accounts.google.com');
        assert.equal(redirect.searchParams.get('redirect_uri'), origin+'/admin/my-task-calendar/google/callback');
        assert.equal(redirect.searchParams.get('scope'), 'https://www.googleapis.com/auth/calendar.app.created');
        console.log('Staging has Google OAuth configuration. Verified the consent redirect. Google account consent still requires a test account.');
    } else {
        await expect(google.getByText('Google Calendar connection is unavailable in this environment.', { exact: true })).toBeVisible();
        const response = await page.request.get('/admin/my-task-calendar/google/connect', { maxRedirects: 0 });
        assert.equal(response.status(), 503);
        console.log('Staging is missing the dedicated Google OAuth client configuration. The app correctly blocks connection.');
    }
    await google.screenshot({ path: 'proof/02-google-connection-readiness.png' });
    console.log('Browser verified the test task appears after reopening My Task Calendar.');
} finally {
    await browser.close();
}
