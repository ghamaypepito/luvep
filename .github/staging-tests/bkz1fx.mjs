import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const browser = await chromium.launch();
const prefix = 'proof/TKT-BKZ1FX-';
let step = 'sign in as temporary Education staff';

try {
    const page = await browser.newPage({ viewport: { width: 1500, height: 960 }, timezoneId: 'Pacific/Auckland' });
    page.setDefaultTimeout(18000);
    await page.goto(fixture.origin + '/login');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(fixture.origin + '/portal/education/**');

    step = 'open the test student on Documents';
    const profile = fixture.origin + '/portal/education/leads/' + fixture.studentId + '?nav=students';
    const name = page.getByRole('heading', { name: 'Shortlist QA Student', exact: true });
    const headerButton = page.getByRole('button', { name: 'Programs shortlisted', exact: true });
    const picker = page.getByRole('textbox', { name: 'Add a program', exact: true });
    const titles = page.getByRole('list', { name: 'Shortlisted programs' }).getByRole('listitem');
    await page.goto(profile + '&tab=documents');
    await expect(name).toBeVisible();
    await expect(headerButton).toBeVisible();
    await expect(titles).toHaveCount(0);
    await expect(picker).toBeHidden();

    step = 'open the catalogue from Programs shortlisted';
    await headerButton.click();
    await expect(picker).toBeFocused();
    await picker.fill(fixture.title);
    const option = page.getByRole('button').filter({ has: page.getByText(fixture.title, { exact: true }) }).first();
    await expect(option).toBeVisible();
    await page.screenshot({ path: prefix + '01-catalogue-picker.png', animations: 'disabled' });

    step = 'save the selected program';
    const save = page.waitForResponse(response => response.request().method() === 'POST'
        && new URL(response.url()).pathname.endsWith('/leads/' + fixture.studentId + '/shortlist'));
    await option.click();
    assert.ok((await save).status() < 400);
    await expect(titles).toHaveCount(1);
    await expect(titles.first()).toHaveText(fixture.title);

    step = 'leave and reopen the student profile from a fresh request';
    await page.goto(fixture.origin + '/portal/education/dashboard');
    await page.goto(profile);
    await expect(name).toBeVisible();
    await expect(titles).toHaveCount(1);
    await expect(titles.first()).toHaveText(fixture.title);
    await expect(page.getByText('Last contact', { exact: true })).toBeVisible();
    await headerButton.locator('../../../..').screenshot({
        path: prefix + '02-saved-after-reopening.png', animations: 'disabled',
    });
    console.log('Verified that an Education user can open the catalogue from Documents, save one program, and see it after reopening the test student profile.');
} catch (error) {
    console.error('Staging browser failed while attempting to ' + step + ' (' + error.name + ').');
    process.exitCode = 1;
} finally {
    await browser.close();
}
