import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';
const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const paths = fixture.records.map(id => '/portal/accommodation/communications/enquiry/' + id);
const browser = await chromium.launch({ channel: 'chromium' });
try {
    const page = await browser.newPage({ baseURL: fixture.origin, viewport: { width: 1360, height: 900 } });
    await page.goto('/login');
    await page.locator('#email').fill(fixture.staffEmail);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');
    await page.goto(paths[1]);
    await expect(page.getByRole('heading', { name: 'Communications', exact: true })).toBeVisible();
    await expect(page.getByText('Alex QA Example', { exact: true })).toBeVisible();
    await expect(page.getByText('Tuesday afternoon works for the viewing.', { exact: true })).toBeVisible();
    await page.screenshot({ path: 'proof/01-correct-record.png' });
    await page.getByRole('button', { name: 'Notifications', exact: true }).click();
    await expect(page.getByText('Accommodation client replied', { exact: true })).toHaveCount(1);
    await page.screenshot({ path: 'proof/02-janille-notification.png' });
    await page.getByText('Accommodation client replied', { exact: true }).click();
    await expect(page).toHaveURL(new RegExp(paths[1] + '$'));
    await page.goto(paths[0]);
    await expect(page.getByText('Riley QA Example', { exact: true })).toBeVisible();
    await expect(page.getByText('Viewing availability', { exact: true })).toBeVisible();
    await expect(page.getByText('Tuesday afternoon works for the viewing.', { exact: true })).toHaveCount(0);
    await page.screenshot({ path: 'proof/03-shared-email-other-record.png' });
    await page.getByRole('link', { name: 'Review unmatched replies' }).click();
    await expect(page.getByRole('heading', { name: 'Review unmatched replies', exact: true })).toBeVisible();
    const message = page.getByRole('article').filter({ hasText: 'Please check which record this belongs to.' });
    await expect(message).toBeVisible();
    await message.screenshot({ path: 'proof/04-unmatched-reply.png' });
    console.log('Both records share an address. Only the correct thread shows the reply, Janille sees one notification, and the unresolved reply appears in staff review.');
} finally {
    await browser.close();
}
