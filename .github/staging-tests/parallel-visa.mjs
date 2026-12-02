import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
const origin = 'https://staging.epathways.co.nz';
assert.equal(fixture.origin, origin);
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1440, height: 990 } });
let step = 'sign in as temporary Immigration manager';
try {
    await page.goto(origin + '/login');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(origin + '/portal/immigration/**');

    step = 'start Visa 2 from the lodged case';
    const profile = `/portal/immigration/cases/${fixture.leadId}/profile`;
    assert.equal((await page.goto(origin + profile)).status(), 200);
    await page.getByRole('button', { name: 'Apply for another visa', exact: true }).click();
    await page.getByLabel('New visa type').selectOption({ label: fixture.visaName });
    await page.getByRole('button', { name: 'Start', exact: true }).click();
    await expect(page.getByText('Visa 2 of 2', { exact: true })).toBeVisible({ timeout: 20000 });
    await expect(page.getByText('Closed — read only', { exact: true })).toHaveCount(0);

    await page.getByText('Visa 2 of 2', { exact: true }).locator('../../..').screenshot({ path: 'proof/TKT-WPI0AX-visa-2.png' });
    step = 'switch back and save a Visa 1 edit';
    await page.getByRole('button', { name: 'Visa 1', exact: true }).click();
    await expect(page.getByText('Visa 1 of 2', { exact: true })).toBeVisible();
    await expect(page.getByText('Closed — read only', { exact: true })).toHaveCount(0);
    await page.getByText('Visa 1 of 2', { exact: true }).locator('../../..').screenshot({ path: 'proof/TKT-WPI0AX-visa-1.png' });
    await page.getByRole('button', { name: 'Personal', exact: true }).click();
    const saved = page.waitForResponse(response => response.request().method() === 'POST'
        && new URL(response.url()).pathname === profile.replace('/profile', '/personal'));
    const refreshed = page.waitForResponse(response => response.request().method() === 'GET'
        && new URL(response.url()).pathname === profile && response.headers()['content-type']?.includes('json'));
    await page.getByPlaceholder('Mobile number', { exact: true }).fill('212345672');
    assert.ok([200, 302, 303].includes((await saved).status()));
    const { props } = await (await refreshed).json();
    assert.deepEqual(props.errors, {});
    assert.equal(props.lead.phone, '+64 212345672');
    console.log('PASS: added Visa 2 from lodged Visa 1, switched back, and saved a Visa 1 edit in the browser.');
} catch (error) {
    const location = error.stack?.match(/parallel-visa\.mjs:\d+:\d+/)?.[0];
    console.error(`FAIL: ${step}${location ? ` at ${location}` : ''}`);
    process.exitCode = 1;
} finally {
    await browser.close();
}
