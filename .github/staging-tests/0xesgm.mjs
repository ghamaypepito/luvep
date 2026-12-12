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
    const dropdown = text => page.locator('label').filter({ has: page.getByText(text, { exact: true }) }).locator('select');
    const startYear = dropdown('Course start year');
    const startMonth = dropdown('Intake month');
    const enrolmentYear = dropdown('Enrolment year');
    const schoolFilter = dropdown('School');
    const startsPanel = page.getByRole('region', { name: 'Started Course counts' });
    const enrolmentsPanel = page.getByRole('region', { name: 'Enrolment counts' });
    const startCount = startsPanel.locator('[aria-live] strong');
    const enrolmentCount = enrolmentsPanel.locator('[aria-live] strong');
    const startTotals = startsPanel.locator('dl');
    const enrolmentTotals = enrolmentsPanel.locator('dl');
    await expect(startYear).toHaveValue(String(report.current_year));
    await expect(startMonth).toHaveValue(String(report.current_month - 1));
    await expect(enrolmentYear).toHaveValue(String(report.current_year));

    for (const year of [2025, 2026, 2027]) {
        await startYear.selectOption(String(year));
        let total = 0;
        for (let month = 1; month <= 12; month++) {
            const key = year + '-' + String(month).padStart(2, '0');
            const count = starts.get(key)?.size ?? 0;
            assert.equal(report.years[year].months[month - 1], count);
            await startMonth.selectOption(String(month - 1));
            await expect(startCount).toHaveText(String(count));
            total += count;
        }
        assert.equal(report.years[year].started, total);
        await expect(startTotals.locator('dt').first()).toHaveText(year + ' total');
        await expect(startTotals.locator('dd').first()).toHaveText(String(total));
        assert.ok(await startTotals.locator('dd').count() <= 2);
        await enrolmentYear.selectOption(String(year));
        await expect(schoolFilter).toHaveValue('');
        const schoolTotal = report.schools.reduce((sum, school) => sum + (school.enrolled[year] ?? 0), report.years[year].missing_school);
        assert.equal(schoolTotal, report.years[year].enrolled);
        await expect(enrolmentCount).toHaveText(String(schoolTotal));
        await expect(enrolmentTotals.locator('dd').first()).toHaveText(String(schoolTotal));
    }
    for (const [i, school] of fixture.schools.entries()) {
        const expected = [[2, 1, 1], [null, 2, null], [null, 0, null]][i];
        for (const [index, year] of [2025, 2026, 2027].entries()) {
            await enrolmentYear.selectOption(String(year));
            if (expected[index] === null) {
                await expect(schoolFilter.locator('option').filter({ hasText: school })).toHaveCount(0);
                continue;
            }
            await schoolFilter.selectOption('school:' + school);
            await expect(enrolmentCount).toHaveText(String(expected[index]));
        }
    }
    await startYear.selectOption('2026');
    await startMonth.selectOption('1');
    await enrolmentYear.selectOption('2026');
    await schoolFilter.selectOption('school:' + fixture.schools[0]);

    const titles = await page.locator('h2, [aria-label="My Education accomplishments"]').evaluateAll(nodes =>
        nodes.map(node => node.getAttribute('aria-label') ?? node.textContent.trim()));
    const order = ['Education', 'My automatic note activity', 'Intake Report', 'ePortal Programs', 'My Education accomplishments'];
    const orderIndexes = order.map(label => titles.indexOf(label));
    assert.ok(orderIndexes.every((index, position) => index >= 0 && (!position || index > orderIndexes[position - 1])));
    await page.getByRole('button', { name: /^New Leads:/ }).click();

    await button('All').click();
    await page.waitForURL(url => url.searchParams.get('preset') === 'all');
    await expect(startTotals.locator('dd')).toHaveText([String(report.years[2026].started), String(report.years[2025].started)]);
    await expect(startYear).toHaveValue('2026');
    await expect(startMonth).toHaveValue('1');
    await expect(schoolFilter).toHaveValue('school:' + fixture.schools[0]);
    const intakeSection = page.getByRole('heading', { name: 'Intake Report', exact: true }).locator('xpath=ancestor::div[3]');
    await intakeSection.screenshot({ path: 'proof/education-intake-filters.png', animations: 'disabled' });
    await page.setViewportSize({ width: 390, height: 844 });
    const intakeWidth = await intakeSection.evaluate(node => ({ scroll: node.scrollWidth, client: node.clientWidth }));
    assert.ok(intakeWidth.scroll <= intakeWidth.client + 1, 'Intake report has no horizontal overflow on mobile');
    await intakeSection.screenshot({ path: 'proof/education-intake-filters-mobile.png', animations: 'disabled' });
    console.log('PASS: Staging section order, every monthly count versus Intake Monitoring, annual totals, per-school counts and date-filter independence.');
} finally {
    await browser.close();
}
