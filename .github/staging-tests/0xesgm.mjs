import assert from 'node:assert/strict';
import { mkdirSync, readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1500, height: 1000 } });
const button = name => page.getByRole('button', { name, exact: true });
const initialProps = async () => JSON.parse(await page.locator('#app').getAttribute('data-page')).props;

mkdirSync('proof', { recursive: true });

try {
    await page.goto(fixture.origin + '/login');
    await page.getByLabel('Your Email').fill(fixture.email);
    await page.locator('input[type=password]').fill(fixture.password);
    await button('Login').click();
    await page.waitForURL(url => url.pathname !== '/login');

    await page.goto(fixture.origin + '/portal/education/students/intake-monitoring');
    const rows = (await initialProps()).students;
    assert.ok(rows.some(row => row.school === fixture.schools[0] && row.month_key === '2025-01'));
    const starts = new Map();
    for (const row of rows) {
        if (String(row.status).trim().toLowerCase() !== 'started course') continue;
        const students = starts.get(row.month_key) ?? new Set();
        students.add(row.id);
        starts.set(row.month_key, students);
    }

    await page.goto(fixture.origin + '/portal/education/reports?preset=today');
    const report = (await initialProps()).intakeReport;
    const monthTable = page.getByRole('table', { name: 'Started Course by intake month' });
    const schoolTable = page.getByRole('table', { name: 'Enrolled students by school and intake year' });
    await expect(monthTable.locator('tbody tr')).toHaveCount(12);
    for (const [column, year] of [2025, 2026].entries()) {
        let total = 0;
        for (let month = 1; month <= 12; month++) {
            const key = year + '-' + String(month).padStart(2, '0');
            const count = starts.get(key)?.size ?? 0;
            assert.equal(report.years[year].months[month - 1], count);
            await expect(monthTable.locator('tbody tr').nth(month - 1).locator('td').nth(column)).toHaveText(String(count));
            total += count;
        }
        assert.equal(report.years[year].started, total);
        await expect(monthTable.locator('tfoot td').nth(column)).toHaveText(String(total));
        const schoolTotal = report.schools.reduce((sum, school) => sum + school.enrolled[year], report.years[year].missing_school);
        assert.equal(schoolTotal, report.years[year].enrolled);
        await expect(schoolTable.locator('tfoot td').nth(column)).toHaveText(String(schoolTotal));
    }
    for (const [i, school] of fixture.schools.entries()) {
        const expected = [[2, 1], [0, 2], [0, 0]][i];
        const schoolRow = schoolTable.getByRole('row').filter({ has: page.getByRole('rowheader', { name: school, exact: true }) });
        await expect(schoolRow.locator('td')).toHaveText(expected.map(String));
    }

    const titles = await page.locator('h2, [aria-label="My Education accomplishments"]').evaluateAll(nodes =>
        nodes.map(node => node.getAttribute('aria-label') ?? node.textContent.trim()));
    const order = ['Education', 'My automatic note activity', 'Intake Report', 'ePortal Programs', 'My Education accomplishments'];
    const orderIndexes = order.map(label => titles.indexOf(label));
    assert.ok(orderIndexes.every((index, position) => index >= 0 && (!position || index > orderIndexes[position - 1])));
    await page.getByRole('button', { name: /^New Leads:/ }).click();

    await button('All').click();
    await page.waitForURL(url => url.searchParams.get('preset') === 'all');
    await expect(monthTable.locator('tfoot td')).toHaveText([String(report.years[2025].started), String(report.years[2026].started)]);
    const intakeSection = page.getByRole('heading', { name: 'Intake Report', exact: true }).locator('xpath=ancestor::section');
    await intakeSection.screenshot({ path: 'proof/education-intake-report.png', animations: 'disabled' });
    console.log('PASS: Staging section order, every monthly count versus Intake Monitoring, annual totals, per-school counts and date-filter independence.');
} finally {
    await browser.close();
}
