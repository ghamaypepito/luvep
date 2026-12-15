import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const origin = 'https://staging.epathways.co.nz';
assert.equal(fixture.origin, origin);
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1500, height: 1050 }, locale: 'en-NZ', timezoneId: 'Pacific/Auckland' });
const errors = [];
page.on('pageerror', (error) => errors.push(error.name));
page.on('response', (response) => {
    if (response.url() === origin + '/portal/immigration/dashboard' && response.status() >= 500) errors.push(response.status());
});

const panel = page.getByRole('region', { name: 'Statistics', exact: true });
const yearFilter = panel.locator('select').filter({ has: page.locator('option').filter({ hasText: /^2025$/ }) });
const periodFilter = panel.locator('select').filter({ has: page.locator('option[value=yearly]') });
const monthFilter = panel.locator('select').filter({ has: page.locator('option').filter({ hasText: /^November$/ }) });
let step = 'sign into the staging Immigration portal';

async function checkCounts(year, month, delta) {
    await yearFilter.selectOption(String(year));
    await periodFilter.selectOption(month ? 'monthly' : 'yearly');
    if (month) {
        await monthFilter.selectOption(String(month));
    } else {
        await expect(monthFilter).toHaveCount(0);
    }
    const baseline = month ? fixture.baseline[year].months[month] : fixture.baseline[year].total;
    const expected = ['lodged', 'approved', 'declined'].map((key, index) => (baseline[key] + delta[index]).toLocaleString('en-NZ'));
    await expect(panel.locator('dd')).toHaveText(expected);
}

try {
    await page.goto(origin + '/login');
    await page.getByLabel('Your Email').fill(fixture.email);
    await page.locator('input[type=password]').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL((url) => url.pathname !== '/login');
    await page.goto(origin + '/portal/immigration/dashboard');
    await expect(panel).toBeVisible();

    step = 'check the year selector options';
    await expect(yearFilter.locator('option')).toHaveText(['2026', '2025', '2024']);
    step = 'check the Statistics panel placement';
    const placement = await panel.evaluate((element) => {
        const tiles = element.previousElementSibling?.textContent.toLowerCase() ?? '';
        return ['docs pending review', 'lodged with inz', 'inz info requests'].every((label) => tiles.includes(label));
    });
    assert.equal(placement, true);

    step = 'verify annual 2024, 2025, and 2026 totals';
    await checkCounts(2024, null, [1, 0, 1]);
    await checkCounts(2025, null, [1, 0, 0]);
    await checkCounts(2026, null, [3, 2, 1]);
    await expect(panel.getByRole('heading', { name: '2026 totals' })).toBeVisible();
    await panel.screenshot({ path: 'proof/01-yearly-statistics-2026.png', animations: 'disabled' });

    step = 'verify monthly totals, period boundaries, and return to yearly';
    await checkCounts(2024, 6, [1, 0, 1]);
    await checkCounts(2025, 1, [1, 0, 0]);
    await checkCounts(2026, 10, [0, 0, 0]);
    await checkCounts(2026, 12, [0, 1, 0]);
    await checkCounts(2026, 11, [2, 1, 1]);
    await expect(panel.getByRole('heading', { name: 'November 2026' })).toBeVisible();
    await panel.screenshot({ path: 'proof/02-monthly-statistics-november-2026.png', animations: 'disabled' });
    await checkCounts(2026, null, [3, 2, 1]);
    assert.deepEqual(errors, []);

    console.log('Verified three yearly totals, the selected months, and the expected count changes for cross-year and missing-date cases.');
} catch (error) {
    console.error('Statistics check failed during ' + step + ' (' + error.name + ').');
    process.exitCode = 1;
} finally {
    await browser.close();
}
