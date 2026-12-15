import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const origin = 'https://staging.epathways.co.nz';
assert.equal(fixture.origin, origin);
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1500, height: 1620 }, locale: 'en-NZ', timezoneId: 'Pacific/Auckland' });
const errors = [];
page.on('pageerror', (error) => errors.push(error.name));
page.on('response', (response) => {
    if (response.url() === origin + '/portal/immigration/dashboard' && response.status() >= 500) errors.push(response.status());
});

const panel = page.getByRole('region', { name: 'Statistics', exact: true });
const comparison = panel.getByRole('region', { name: 'Year-over-year comparison', exact: true });
const yearFilter = panel.getByRole('combobox', { name: 'Year', exact: true });
const periodFilter = panel.getByRole('combobox', { name: 'Period', exact: true });
const monthFilter = panel.getByRole('combobox', { name: 'Month', exact: true });
const months = [
    'January', 'February', 'March', 'April', 'May', 'June',
    'July', 'August', 'September', 'October', 'November', 'December',
];
const addedByMonth = {
    2024: { 6: [1, 0, 1] },
    2025: { 1: [1, 0, 0] },
    2026: { 2: [1, 0, 0], 11: [2, 1, 1], 12: [0, 1, 0] },
};
const metrics = ['lodged', 'approved', 'declined'];
const countText = (value) => value.toLocaleString('en-NZ');
let step = 'sign into staging';

function expectedMonth(year, month) {
    const baseline = fixture.baseline[year].months[month];
    const added = addedByMonth[year]?.[month] ?? [0, 0, 0];
    return metrics.map((metric, index) => baseline[metric] + added[index]);
}

function expectedYear(year) {
    return months.reduce((totals, _, index) => {
        const values = expectedMonth(year, index + 1);
        return totals.map((total, metric) => total + values[metric]);
    }, [0, 0, 0]);
}

try {
    await page.goto(origin + '/login');
    await page.getByLabel('Your Email').fill(fixture.email);
    await page.locator('input[type=password]').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL((url) => url.pathname !== '/login');
    await page.goto(origin + '/portal/immigration/dashboard');
    await expect(panel).toBeVisible();

    step = 'check January to December for each year';
    await periodFilter.selectOption('monthly');
    await monthFilter.selectOption('all');
    for (const year of [2024, 2025, 2026]) {
        await yearFilter.selectOption(String(year));
        const breakdown = panel.getByRole('table', { name: 'Monthly breakdown for ' + year, exact: true });
        await expect(breakdown.locator('tbody th')).toHaveText(months.map((month) => month + ' ' + year));
        for (const [index, month] of months.entries()) {
            const row = breakdown.getByRole('row', { name: new RegExp('^' + month + ' ' + year + '\\b') });
            await expect(row.getByRole('cell')).toHaveText(expectedMonth(year, index + 1).map(countText));
        }
    }

    step = 'verify annual percentage changes including zero and missing baselines';
    const percent = new Intl.NumberFormat('en-NZ', { style: 'percent', maximumFractionDigits: 1, signDisplay: 'exceptZero' });
    for (const year of [2024, 2025, 2026]) {
        const row = comparison.getByRole('row').filter({ has: page.getByRole('rowheader', { name: new RegExp('^' + year + '\\b') }) });
        const counts = expectedYear(year);
        await expect(row.locator('td span:first-child')).toHaveText(counts.map(countText));
        const previous = fixture.baseline[year - 1] ? expectedYear(year - 1) : null;
        const changes = counts.map((count, index) => previous?.[index] ? percent.format((count - previous[index]) / previous[index]) : '—');
        await expect(row.locator('td span:last-child')).toHaveText(changes);
    }
    await expect(comparison.getByText('In progress', { exact: true })).toBeVisible();
    await panel.screenshot({
        path: 'proof/all-months-and-year-comparison.png',
        animations: 'disabled',
        style: 'button[aria-label="Open EP Assistant"] { visibility: hidden; }',
    });

    step = 'confirm single-month and yearly views still work';
    await monthFilter.selectOption('11');
    await expect(panel.getByRole('heading', { name: 'November 2026', exact: true })).toBeVisible();
    await expect(panel.locator('dd')).toHaveText(expectedMonth(2026, 11).map(countText));
    await periodFilter.selectOption('yearly');
    await expect(monthFilter).toHaveCount(0);
    await expect(panel.locator('dd')).toHaveText(expectedYear(2026).map(countText));
    await expect(comparison).toBeVisible();
    assert.deepEqual(errors, []);

    console.log('Verified all 36 monthly rows, annual totals and percentage changes, zero baselines, and existing filters.');
} catch (error) {
    console.error('Statistics comparison check failed during ' + step + ' (' + error.name + ').');
    process.exitCode = 1;
} finally {
    await browser.close();
}
