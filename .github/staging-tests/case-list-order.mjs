import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
const origin = 'https://staging.epathways.co.nz';
assert.equal(fixture.origin, origin);
const base = '/portal/immigration/cases';
const archiveUrl = base + '/archived';
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1480, height: 840 } });
page.setDefaultTimeout(15000);
const archiveLink = () => page.locator('a[href="' + archiveUrl + '"]').filter({ hasText: 'Archived Cases' });
const archiveCount = async () => Number((await archiveLink().innerText()).match(/\d+\s*$/)?.[0]);
const rowLinks = () => page.locator('table tbody tr a[href$="/profile"]');
const caseRows = () => page.locator('table tbody > tr').filter({ has: page.locator('a[href$="/profile"]') });
const caseRow = (id) => caseRows().filter({ has: page.locator('a[href="' + base + '/' + id + '/profile"]') });
const sortedHeader = (column) => page.getByRole('columnheader', { name: column, exact: true });
const search = () => page.getByPlaceholder(/Search by name, lead ID/);
const collator = new Intl.Collator('en-NZ', { sensitivity: 'base' });

const getCaseIds = () => rowLinks().evaluateAll((links) => links.map((link) =>
    Number(link.getAttribute('href').split('/').at(-2))
));

const casesMatch = async (cases, column, dir) => {
    const stageOrder = new Map(fixture.stages.map((stage, index) => [stage, index]));
    const text = (value) => value?.trim() || null;
    const get = {
        Case: (row) => text(row.name),
        Stage: (row) => stageOrder.get(row.immigration_stage) ?? null,
        Visa: (row) => text(row.inz_visa_type),
        Country: (row) => text(row.country),
        Updated: (row) => {
            const time = Date.parse(row.updated_at);
            return Number.isFinite(time) ? time : null;
        },
    }[column];
    const expected = [...cases].sort((a, b) => {
        const av = get(a);
        const bv = get(b);
        if (av == null && bv == null) return a.id - b.id;
        if (av == null) return 1;
        if (bv == null) return -1;
        const primary = typeof av === 'string' ? collator.compare(av, bv) : av - bv;
        return (dir === 'ascending' ? primary : -primary) || a.id - b.id;
    }).map((row) => row.id);
    const observed = await getCaseIds();
    assert.equal(observed.length, expected.length, column + ' · ' + dir + ' · row count');
    assert.ok(observed.every((id, index) => id === expected[index]), column + ' · ' + dir + ' · full sequence');
};

async function setSort(column, direction) {
    const header = sortedHeader(column);
    for (let i = 0; i < 2 && await header.getAttribute('aria-sort') !== direction; i++) {
        await header.getByRole('button').click();
    }
    await expect(header).toHaveAttribute('aria-sort', direction);
}

async function verifySorts(cases, label) {
    for (const column of ['Case', 'Stage', 'Visa', 'Country', 'Updated']) {
        for (const direction of ['ascending', 'descending']) {
            await setSort(column, direction);
            await casesMatch(cases, column, direction);
            await caseRows().first().scrollIntoViewIfNeeded();
            const last = caseRows().last();
            await expect(last).not.toBeInViewport();
            await last.scrollIntoViewIfNeeded();
            await expect(last).toBeInViewport();
            await casesMatch(cases, column, direction);
        }
        console.log('PASS: ' + label + ' · ' + column + ' in both directions before and after scrolling.');
    }
}

let step = 'sign in';
try {
    await page.goto(origin + '/login');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL((url) => url.origin === origin && url.pathname !== '/login' && !url.pathname.startsWith('/login/'));

    step = 'load the complete Case payload';
    assert.equal((await page.goto(origin + base)).status(), 200);
    await expect(archiveLink()).toBeVisible();
    const props = JSON.parse(await page.locator('#app').getAttribute('data-page')).props;
    const firstSix = ['For Assessment', 'Endorsed', 'For Agreement & Invoice', 'Agreement Sent', 'Agreement Signed', 'Invoice Paid'];
    assert.ok(props.stages.slice(0, 6).every((stage, index) => stage === firstSix[index]));
    assert.equal(props.total, props.loaded);
    assert.equal(props.cases.length, props.total);
    await expect(rowLinks()).toHaveCount(props.total);
    const byId = new Map(props.cases.map((row) => [row.id, row]));
    const synthetic = fixture.rows.map((row) => byId.get(row.id));
    assert.ok(synthetic.every(Boolean) && synthetic.length === 36);

    step = 'sort the complete list in the browser';
    await verifySorts(props.cases, 'All cases');

    step = 'sort search results and scroll';
    await search().fill(fixture.marker);
    await expect(rowLinks()).toHaveCount(synthetic.length);
    await expect(sortedHeader('Updated')).toHaveAttribute('aria-sort', 'descending');
    await casesMatch(synthetic, 'Updated', 'descending');
    await verifySorts(synthetic, 'Search results');

    step = 'sort filtered search results and scroll';
    await page.getByRole('button', { name: /^Unassigned\s*\d+$/ }).click();
    const unassigned = synthetic.filter((row) => !row.owner);
    await expect(rowLinks()).toHaveCount(unassigned.length);
    await expect(sortedHeader('Updated')).toHaveAttribute('aria-sort', 'descending');
    await casesMatch(unassigned, 'Updated', 'descending');
    await verifySorts(unassigned, 'Search + Unassigned filter');
    await page.getByRole('button', { name: 'All', exact: true }).click();
    await expect(rowLinks()).toHaveCount(synthetic.length);

    step = 'verify stage menus across several case rows';
    for (const stage of ['For Assessment', 'Agreement Sent', 'Visa Lodged', 'Withdrawn']) {
        const target = synthetic.find((row) => row.immigration_stage === stage);
        const trigger = caseRow(target.id).getByRole('button', { name: new RegExp('^' + stage + '$', 'i') });
        await trigger.click();
        const options = await page.getByRole('listbox').getByRole('button').allTextContents();
        assert.deepEqual(options.slice(0, 6).map((value) => value.trim()), firstSix);
        await page.keyboard.press('Escape');
        await expect(page.getByRole('listbox')).toHaveCount(0);
    }
    console.log('PASS: Four different rows showed the same corrected stage menu.');

    step = 'verify the Advisers filter respects the selected Stage sort';
    await setSort('Stage', 'ascending');
    await page.getByRole('button', { name: /^Advisers\b/ }).click();
    const adviserStages = new Set(['Endorsed', 'Agreement Sent', 'Agreement Signed', 'For Agreement & Invoice', 'Request to Lodge', 'Request for Medical', 'Request for Information']);
    const adviserCases = synthetic.filter((row) => adviserStages.has(row.immigration_stage));
    await expect(rowLinks()).toHaveCount(adviserCases.length);
    await casesMatch(adviserCases, 'Stage', 'ascending');
    await setSort('Stage', 'descending');
    await casesMatch(adviserCases, 'Stage', 'descending');
    console.log('PASS: Adviser filter preserved Stage order in both directions, including Request to Lodge.');
    await page.getByRole('button', { name: /^All Assessments\b/ }).click();
    await expect(rowLinks()).toHaveCount(synthetic.length);

    step = 'archive a synthetic case and check both badges';
    const target = fixture.rows[0];
    const previous = await archiveCount();
    assert.ok(Number.isInteger(previous) && previous >= 0);
    await caseRow(target.id).getByTitle('More actions').click();
    page.once('dialog', (dialog) => dialog.accept());
    await page.getByRole('button', { name: 'Archive case', exact: true }).click();
    await expect(caseRow(target.id)).toHaveCount(0);
    await expect.poll(archiveCount).toBe(previous + 1);
    await archiveLink().click();
    await page.waitForURL(origin + archiveUrl);
    await expect.poll(archiveCount).toBe(previous + 1);
    await page.getByRole('textbox', { name: 'Search by name or case reference' }).fill(target.reference);
    await page.getByRole('button', { name: 'Search', exact: true }).click();
    const archivedRow = page.locator('table tbody tr').filter({ hasText: target.reference });
    await expect(archivedRow).toHaveCount(1);
    await expect.poll(archiveCount).toBe(previous + 1);
    console.log('PASS: Archive added one to both badges and the synthetic case appeared in the archive.');

    step = 'restore the same case and check both badges';
    page.once('dialog', (dialog) => dialog.accept());
    await archivedRow.getByRole('button', { name: 'Restore', exact: true }).click();
    await expect(archivedRow).toHaveCount(0);
    await expect.poll(archiveCount).toBe(previous);
    await page.getByRole('link', { name: 'Active Cases', exact: true }).click();
    await page.waitForURL(origin + base);
    await expect.poll(archiveCount).toBe(previous);
    await search().fill(target.reference);
    await expect(caseRow(target.id)).toHaveCount(1);
    console.log('PASS: Restore removed one from both badges and the synthetic case returned to the active list.');
} catch (error) {
    console.error('Case list staging check failed at: ' + step);
    throw error;
} finally {
    await browser.close();
}
