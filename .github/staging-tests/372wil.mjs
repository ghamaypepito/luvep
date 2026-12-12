import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const browser = await chromium.launch();
let step = 'Education sign-in';

try {
    const page = await browser.newPage({ viewport: { width: 1500, height: 960 }, timezoneId: 'Asia/Manila' });
    page.setDefaultTimeout(15000);
    await page.goto(fixture.origin + '/login');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(fixture.origin + '/portal/education/**');

    const profile = fixture.origin + '/portal/education/leads/' + fixture.ids.student;
    const contact = page.getByText('Last contact', { exact: true }).locator('..');
    const header = contact.locator('../../../..');
    const summary = page.getByRole('region', { name: 'Profile summary' });
    const shortlist = page.getByRole('list', { name: 'Shortlisted programs' });
    step = 'Education student profile opened directly';
    await page.goto(profile + '?tab=personal');
    await expect(page.getByRole('heading', { name: fixture.name, exact: true })).toBeVisible();
    await expect(header.getByText(fixture.addresses[0], { exact: true })).toHaveCount(1);
    await expect(header.getByText(fixture.phone, { exact: true })).toHaveCount(1);
    await expect(header.getByText(fixture.location, { exact: true })).toBeVisible();
    await expect(page.getByText('Record readiness', { exact: true })).toHaveCount(0);
    await expect(summary).toHaveCount(0);
    await expect(header.getByText('Applied On', { exact: true })).toBeVisible();
    await expect(header.getByText('End of school', { exact: true })).toHaveCount(0);
    await expect(page.getByRole('region', { name: 'School enrolment' }).getByText('8 May 2027', { exact: true })).toBeVisible();
    await expect(page.getByText('8 May 2027', { exact: true })).toHaveCount(1);
    await expect(header.getByText('Stage', { exact: true })).toHaveCount(0);
    const educationStage = header.getByRole('button', { name: 'Pre-Screening Done', exact: true });
    await educationStage.click();
    await expect(educationStage).toHaveAttribute('aria-expanded', 'true');
    await educationStage.click();
    await expect(contact.locator('time')).toHaveText(fixture.date);
    await expect(contact.getByText('Contact Attempted · 7 days ago', { exact: true })).toBeVisible();
    assert.ok(await contact.locator('time').locator('..').evaluate(node => node.classList.contains('bg-orange-50')));

    step = 'catalogue shortlist save and reload';
    await page.getByRole('button', { name: 'Programs shortlisted' }).click();
    const picker = page.getByRole('textbox', { name: 'Add a program' });
    await expect(picker).toBeFocused();
    await picker.fill(fixture.title);
    const saved = page.waitForResponse(response => response.request().method() === 'POST'
        && new URL(response.url()).pathname === '/admin/leads/' + fixture.ids.student + '/shortlist');
    await page.getByRole('button', { name: new RegExp(fixture.title) }).click();
    assert.ok((await saved).status() < 400);
    await expect(shortlist.getByRole('listitem')).toHaveText(fixture.title);
    await page.goto(profile + '?tab=personal&nav=students');
    await expect(shortlist.getByRole('listitem')).toHaveText(fixture.title);
    await expect(contact.locator('time')).toHaveText(fixture.date);
    await expect(header.getByText('Applied On', { exact: true })).toBeVisible();
    await expect(header.getByText('End of school', { exact: true })).toHaveCount(0);
    await expect(page.getByRole('region', { name: 'School enrolment' }).getByText('8 May 2027', { exact: true })).toBeVisible();
    await expect(page.getByText('8 May 2027', { exact: true })).toHaveCount(1);
    await header.screenshot({ path: 'proof/TKT-372WIL-student-profile.png', animations: 'disabled' });
    await page.setViewportSize({ width: 1700, height: 1050 });
    await page.evaluate(() => window.scrollTo(0, 0));
    await expect(page.getByRole('heading', { name: fixture.name, exact: true })).toBeInViewport();
    await expect(header).toBeInViewport();
    await page.screenshot({ path: 'proof/TKT-372WIL-full-profile.png', animations: 'disabled' });

    step = 'unchanged Education pipeline profile';
    await page.goto(fixture.origin + '/portal/education/leads/' + fixture.ids.pipeline + '?tab=personal');
    await expect(page.getByText('Record readiness', { exact: true })).toBeVisible();
    for (const name of ['Phone', 'Email', 'Location', 'Applied On']) {
        await expect(summary.getByText(name, { exact: true })).toBeVisible();
    }
    await expect(contact.locator('time')).toHaveCount(0);
    console.log('PASS: Education student profile, Activity Log contact, shortlist persistence after reload, and unchanged Education pipeline profile.');
} catch (error) {
    console.error('Staging failure at ' + step + ': ' + error.message);
    process.exitCode = 1;
} finally {
    await browser.close();
}
