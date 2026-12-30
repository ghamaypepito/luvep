import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const { origin, staffEmail, password, date, propertyName, fixture: [vacating, remaining] } =
    JSON.parse(readFileSync(process.argv[2], 'utf8'));
assert.equal(origin, 'https://luvep.com');
const portal = '/portal/accommodation';
const browser = await chromium.launch({ channel: 'chromium' });
try {
    const page = await browser.newPage({ baseURL: origin, viewport: { width: 1440, height: 920 } });
    await page.goto('/login');
    await page.locator('#email').fill(staffEmail);
    await page.locator('#password').fill(password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');

    const count = page.getByText('Total Active Agreements', { exact: true }).locator('..');
    const rooms = page.getByRole('row').filter({ hasText: propertyName });
    const cells = () => rooms.getByRole('cell').allTextContents();
    const dashboard = async (suffix, expectedRooms) => {
        await page.goto(portal + '/dashboard');
        await expect(count).toBeVisible();
        await expect(rooms.getByRole('cell').nth(1)).toHaveText('2');
        assert.deepEqual((await cells()).slice(1, 6), expectedRooms);
        const number = Number((await count.locator('.ai-metric-value').innerText()).replaceAll(',', '').trim());
        assert.ok(Number.isInteger(number) && number > 0, 'Expected a numerical dashboard portfolio count');
        await count.screenshot({ path: `proof/${suffix}-dashboard.png` });
        await rooms.screenshot({ path: `proof/${suffix}-room-inventory.png` });
        return number;
    };
    const agreementRow = record => page.getByText(record.name, { exact: true }).locator('../../..');
    await page.goto(portal + '/forms/agreements');
    await expect(agreementRow(vacating).getByText('Signed', { exact: true })).toBeVisible();
    await agreementRow(vacating).screenshot({ path: 'proof/01-before-agreement.png' });
    const before = await dashboard('01-before', ['2', '2', '2', '0', '0']);

    await page.goto(portal + '/tenants/' + vacating.tenant);
    const contract = page.getByRole('heading', { name: 'Contract', exact: true }).locator('../..');
    const startDate = contract.getByText('Start', { exact: true }).locator('..').locator('span').last();
    const endDate = contract.getByText('End', { exact: true }).locator('..').locator('span').last();
    await expect(contract.getByText('Active', { exact: true })).toBeVisible();
    const signedStartDate = await startDate.innerText();
    const signedEndDate = await endDate.innerText();
    await contract.screenshot({ path: 'proof/01-before-profile-contract.png' });
    await page.getByRole('button', { name: 'Vacate', exact: true }).click();
    const confirm = page.getByRole('button', { name: 'Mark vacated', exact: true });
    await page.locator('form').filter({ has: confirm }).locator('input[type=date]').fill(date);
    await confirm.click();
    await expect(page.getByRole('button', { name: 'Vacate', exact: true })).toHaveCount(0);
    await expect(page.getByText('Vacated', { exact: true }).first()).toBeVisible();
    await expect(contract.getByText('Ended', { exact: true })).toBeVisible();
    await expect(startDate).toHaveText(signedStartDate);
    await expect(endDate).toHaveText(signedEndDate);
    await contract.screenshot({ path: 'proof/02-after-profile-contract.png' });
    console.log(`Tenant profile Contract status changed Active → Ended. Contract dates preserved: ${signedStartDate} to ${signedEndDate}.`);

    await page.goto(portal + '/forms/agreements');
    await expect(agreementRow(vacating).getByText('Ended', { exact: true })).toBeVisible();
    await expect(agreementRow(vacating).getByRole('link', { name: 'History', exact: true })).toHaveAttribute('href',
        portal + '/forms/agreements/' + vacating.agreement + '/history');
    await expect(agreementRow(remaining).getByText('Signed', { exact: true })).toBeVisible();
    await agreementRow(vacating).screenshot({ path: 'proof/02-after-agreement.png' });
    const after = await dashboard('02-after', ['2', '1', '1', '1', '0']);
    assert.equal(after, before - 1);
    console.log(`Vacate verified. Dashboard active count ${before} → ${after}; test property rooms 2 → 2, occupied 2 → 1, vacant 0 → 1. The moved-out agreement shows Ended and the other remains Signed.`);
} finally {
    await browser.close();
}
