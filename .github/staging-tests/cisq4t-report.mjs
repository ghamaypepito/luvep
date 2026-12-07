import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1490, height: 1400 } });
let step = 'sign in to staging';

try {
    await page.goto(fixture.origin + '/login');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(fixture.origin + '/portal/education/**');

    step = 'open the deployed report';
    const response = await page.goto(fixture.origin + '/portal/education/reports?preset=this_week');
    assert.equal(response.status(), 200);
    assert.equal(new URL(page.url()).pathname, '/portal/education/reports');
    const accomplishments = page.getByRole('region', { name: 'My Education accomplishments' });
    const activity = page.locator('#education-note-activity');
    await expect(activity.getByRole('heading', { name: 'My automatic note activity' })).toBeVisible();
    await expect(accomplishments.getByText('No accomplishments recorded for you in this range.')).toBeVisible();
    await expect(activity.getByText('No tracked note posts in this period.')).toBeVisible();
    const weeklyNotes = page.getByRole('heading', { name: 'Weekly notes', exact: true });
    const firstCard = page.getByRole('button', { name: /^New Leads:/ });

    step = 'verify the Education summary cards and Followed-up link';
    await expect(firstCard).toBeVisible();
    await expect(page.getByRole('link', { name: /Followed-up/ })).toHaveAttribute('href', '#education-note-activity');

    step = 'verify the accomplishments, automatic activity and weekly notes order';
    await expect(weeklyNotes).toBeVisible();
    assert.ok(await accomplishments.evaluate(section => section.nextElementSibling?.id === 'education-note-activity'));
    const [cardsBox, accomplishmentsBox, activityBox, weeklyBox] = await Promise.all(
        [firstCard, accomplishments, activity, weeklyNotes].map(locator => locator.boundingBox())
    );
    assert.ok(cardsBox.y < accomplishmentsBox.y);
    assert.ok(activityBox.y + activityBox.height < weeklyBox.y);

    step = 'capture the actual staging report area without staff navigation';
    const clip = {
        x: Math.floor(Math.min(cardsBox.x, accomplishmentsBox.x) - 8),
        y: Math.floor(cardsBox.y - 8),
        width: Math.ceil(accomplishmentsBox.width + 16),
        height: Math.ceil(activityBox.y + activityBox.height - cardsBox.y + 16),
    };
    await page.setViewportSize({ width: 1490, height: clip.y + clip.height + 24 });
    const screenshot = await page.screenshot({
        path: 'proof/TKT-CISQ4T-education-report-staging.png',
        clip,
        animations: 'disabled',
    });
    assert.equal(screenshot.readUInt32BE(20), clip.height, 'The PNG includes the full report area');
    console.log('Deployed Education Reports section order passed.');
} catch (error) {
    console.error('Education Reports staging proof failed at:', step, '-', error.name);
    process.exitCode = 1;
} finally {
    await browser.close();
}
