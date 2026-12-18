import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1512, height: 1000 } });
const appErrors = [];
page.on('pageerror', error => appErrors.push(error.name));
page.on('response', response => {
    if (response.url().startsWith(fixture.origin + '/') && response.status() >= 500) appErrors.push(response.status());
});

const button = name => page.getByRole('button', { name, exact: true });
const initialProps = async () => JSON.parse(await page.locator('#app').getAttribute('data-page')).props;
const startsPanel = page.getByRole('region', { name: 'Started Course counts' });
const enrolmentsPanel = page.getByRole('region', { name: 'Enrolment counts' });
const startYear = startsPanel.locator('select');
const completedPanel = page.getByRole('region', { name: 'Completed Course counts' });
const completedYear = completedPanel.locator('select');
const completedTotals = completedPanel.locator('dl[aria-label="Annual course completions"]');
const enrolmentYear = enrolmentsPanel.locator('select');
const startTotals = startsPanel.locator('dl[aria-label="Annual course starts"]');
const enrolmentTotals = enrolmentsPanel.locator('dl[aria-label="Annual enrolments across all schools"]');
const intakeSection = page.getByRole('heading', { name: 'Intake Report', exact: true }).locator('xpath=ancestor::div[3]');
const labels = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

let stage = 'sign in with the staging-only Education account';

try {
    await page.goto(fixture.origin + '/login');
    await page.getByLabel('Your Email').fill(fixture.email);
    await page.locator('input[type=password]').fill(fixture.password);
    await button('Login').click();
    await page.waitForURL(url => url.pathname !== '/login');

    stage = 'read Started Course counts from Intake Monitoring';
    await page.goto(fixture.origin + '/portal/education/students/intake-monitoring');
    const rows = (await initialProps()).students;
    assert.ok(rows.length < 1000, 'The monitoring view must include all staging rows for this reconciliation');
    assert.ok(rows.some(row => row.school === fixture.schools[0] && row.month_key === '2025-01'));
    const starts = new Map();
    const completed = new Map();
    for (const row of rows) {
        const status = String(row.status).trim().toLowerCase();
        const group = { 'started course': starts, completed }[status];
        if (!group) continue;
        const ids = group.get(row.month_key) ?? new Set();
        ids.add(row.id);
        group.set(row.month_key, ids);
    }

    assert.equal(rows.filter(row => row.name === 'Synthetic Intake report QA ' + fixture.run && row.status === 'Completed' && row.month_key === '2025-03').length, 2);
    stage = 'check report cards and all twelve completion months';
    await page.goto(fixture.origin + '/portal/education/reports?preset=today');
    const report = (await initialProps()).intakeReport;
    await expect(startsPanel.locator('select')).toHaveCount(1);
    await expect(enrolmentsPanel.locator('select')).toHaveCount(1);
    await expect(startYear).toHaveValue(String(report.current_year));
    await expect(enrolmentYear).toHaveValue(String(report.current_year));

    await expect(completedYear).toHaveValue(String(report.current_year));
    assert.equal(report.unscheduled.completed, completed.get('9999-99')?.size ?? 0);
    for (const year of [2024, 2025, 2026, 2027]) {
        stage = 'reconcile completed intakes for ' + year;
        await completedYear.selectOption(String(year));
        await expect(startYear).toHaveValue(String(report.current_year));
        await expect(enrolmentYear).toHaveValue(String(report.current_year));
        const monthly = completedPanel.locator('dl[aria-label="Monthly course completions for ' + year + '"]');
        await expect(monthly.locator('dt')).toHaveText(labels);
        const expected = labels.map((_, index) => completed.get(year + '-' + String(index + 1).padStart(2, '0'))?.size ?? 0);
        assert.deepEqual(report.years[year].completed_months, expected);
        await expect(monthly.locator('dd')).toHaveText(expected.map(String));
        const total = expected.reduce((sum, count) => sum + count, 0);
        assert.equal(report.years[year].completed, total);
        await expect(completedTotals.locator('dd').first()).toHaveText(String(total));
        if ([2025, 2026].includes(year)) {
            await completedPanel.screenshot({ path: 'proof/completed-course-' + year + '.png', animations: 'disabled' });
        }
    }
    await completedYear.selectOption('2025');

    for (const [i, year] of [2025, 2026, 2027].entries()) {
        stage = 'validate all twelve months and the school table for ' + year;
        const before = await enrolmentYear.inputValue();
        await startYear.selectOption(String(year));
        await expect(enrolmentYear).toHaveValue(before);
        const monthly = startsPanel.locator('dl[aria-label="Monthly course starts for ' + year + '"]');
        await expect(monthly.locator('dt')).toHaveText(labels);
        const expectedMonths = labels.map((_, index) => starts.get(year + '-' + String(index + 1).padStart(2, '0'))?.size ?? 0);
        assert.deepEqual(report.years[year].months, expectedMonths);
        await expect(monthly.locator('dd')).toHaveText(expectedMonths.map(String));
        const startsTotal = expectedMonths.reduce((sum, count) => sum + count, 0);
        assert.equal(report.years[year].started, startsTotal);
        await expect(startTotals.locator('dt').first()).toHaveText(year + ' total');
        await expect(startTotals.locator('dd').first()).toHaveText(String(startsTotal));

        await enrolmentYear.selectOption(String(year));
        await expect(startYear).toHaveValue(String(year));
        const table = enrolmentsPanel.getByRole('table', { name: 'School enrolments for ' + year });
        const schoolNames = report.schools.map(school => school.name);
        const expectedCounts = report.schools.map(school => school.enrolled[year] ?? 0);
        const missing = report.years[year].missing_school;
        if (missing > 0) {
            schoolNames.push('School not recorded');
            expectedCounts.push(missing);
        }
        await expect(table.locator('tbody th')).toHaveText(schoolNames);
        await expect(table.locator('tbody td')).toHaveText(expectedCounts.map(String));
        const enrolled = expectedCounts.reduce((sum, count) => sum + count, 0);
        assert.equal(report.years[year].enrolled, enrolled);
        await expect(enrolmentTotals.locator('dd').first()).toHaveText(String(enrolled));
        for (const [school, values] of fixture.schools.map((name, index) => [name, [[2, 1, 1], [0, 2, 0], [0, 0, 0]][index]])) {
            const row = table.getByRole('row').filter({ has: page.getByRole('rowheader', { name: school, exact: true }) });
            await expect(row.getByRole('cell')).toHaveText(String(values[i]));
        }
        if (year === 2025) assert.ok(missing >= 1, 'The synthetic student without a school is included in 2025');
        await expect(completedYear).toHaveValue('2025');
        if (year === 2025) await intakeSection.screenshot({ path: 'proof/intake-report-2025.png', animations: 'disabled' });
    }

    stage = 'verify the report section order and independence from the overall period';
    const titles = await page.locator('h2, [aria-label="My Education accomplishments"]').evaluateAll(nodes =>
        nodes.map(node => node.getAttribute('aria-label') ?? node.textContent.trim()));
    const order = ['Education', 'My automatic note activity', 'Intake Report', 'ePortal Programs', 'My Education accomplishments'];
    const indexes = order.map(label => titles.indexOf(label));
    assert.ok(indexes.every((index, position) => index >= 0 && (!position || index > indexes[position - 1])));
    await startYear.selectOption('2026');
    await enrolmentYear.selectOption('2025');
    await button('All').click();
    await page.waitForURL(url => url.searchParams.get('preset') === 'all');
    await expect(startYear).toHaveValue('2026');
    await expect(enrolmentYear).toHaveValue('2025');
    await expect(startTotals.locator('dd').first()).toHaveText(String(report.years[2026].started));
    await expect(enrolmentTotals.locator('dd').first()).toHaveText(String(report.years[2025].enrolled));

    stage = 'verify readable mobile cards and capture their full height';
    await enrolmentYear.selectOption('2026');
    await page.setViewportSize({ width: 390, height: 844 });
    for (const panel of [intakeSection, startsPanel, completedPanel, enrolmentsPanel]) {
        const width = await panel.evaluate(node => ({ scroll: node.scrollWidth, client: node.clientWidth }));
        assert.ok(width.scroll <= width.client + 1, 'Intake report card has horizontal overflow on mobile');
    }
    await expect(startsPanel.locator('dl[aria-label="Monthly course starts for 2026"] dt')).toHaveCount(12);
    await expect(enrolmentsPanel.getByRole('table')).toBeVisible();
    await completedYear.selectOption('2026');
    await completedPanel.screenshot({ path: 'proof/completed-course-2026-mobile.png', animations: 'disabled' });
    assert.deepEqual(appErrors, []);
    console.log('PASS: 48 monthly completion counts and 36 monthly start counts matched Intake Monitoring. Verified annual totals, missing dates, enrolment totals, independent year selectors, mobile layout and browser errors.');
} catch (error) {
    console.error('Staging failed at ' + stage + ' (' + error.name + ').');
    if (error.matcherResult) console.error(String(error.message).split('\n').slice(0, 15).join('\n'));
    process.exitCode = 1;
} finally {
    await browser.close();
}
