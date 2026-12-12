import assert from 'node:assert/strict';
import { mkdirSync, readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1366, height: 768 } });
const button = (locator, name) => locator.getByRole('button', { name, exact: true });

mkdirSync('proof', { recursive: true });

try {
    await page.goto(fixture.origin + '/login');
    await page.getByLabel('Your Email').fill(fixture.email);
    await page.locator('input[type=password]').fill(fixture.password);
    await button(page, 'Login').click();
    await page.waitForURL(url => url.pathname !== '/login');
    await page.goto(fixture.origin + '/portal/education/programs');
    const search = page.getByPlaceholder('Search by title or institution...');
    await search.fill(fixture.longTitle);
    const row = page.getByRole('row').filter({ hasText: fixture.longTitle });
    const title = row.getByText(fixture.longTitle, { exact: true });
    await expect(title).toBeVisible();
    assert.equal(await title.evaluate((element) => {
        const range = document.createRange();
        range.selectNodeContents(element);
        return range.getClientRects().length > 1 && element.scrollWidth <= element.clientWidth;
    }), true);
    await row.getByText('Program overview', { exact: true }).click();
    await expect(row.getByText('Second paragraph', { exact: false })).toBeVisible();
    assert.equal(await row.getByText('Second paragraph', { exact: false }).textContent(), fixture.overview);
    await title.locator('..').screenshot({ path: 'proof/full-title-and-overview.png', animations: 'disabled' });

    await search.fill(fixture.prefix);
    await page.setViewportSize({ width: 960, height: 690 });
    const actions = () => page.getByRole('button', { name: 'Actions', exact: true });
    const menu = page.getByRole('group', { name: 'Program actions' });
    for (const [index, count] of [10, 10, 1].entries()) {
        await expect(actions()).toHaveCount(count);
        const trigger = actions().last();
        await trigger.scrollIntoViewIfNeeded();
        const rowTitle = await trigger.locator('xpath=ancestor::tr').locator('td:first-child p').first().textContent();
        assert.ok(rowTitle.includes(fixture.prefix));
        await trigger.click();
        await expect(menu).toBeVisible();
        for (const item of await menu.locator('button, a').all()) {
            assert.equal(await item.evaluate((element) => {
                const rect = element.getBoundingClientRect();
                const hit = document.elementFromPoint(rect.left + rect.width / 2, rect.top + rect.height / 2);
                return element.contains(hit);
            }), true);
        }
        if (index === 1) await menu.screenshot({ path: 'proof/last-row-actions.png', animations: 'disabled' });
        if (index === 2) {
            await button(menu, 'Edit').click();
            await expect(page.getByText('Edit Program', { exact: true })).toBeVisible();
            await expect(page.getByPlaceholder('e.g. NZ Diploma in Enrolled Nursing')).toHaveValue(rowTitle);
        } else {
            await page.keyboard.press('Escape');
            await expect(menu).toHaveCount(0);
            await expect(trigger).toBeFocused();
            await button(page, 'Next').click();
        }
    }
    console.log('PASS: Education staging title wrapping, full overview, and hit-tested Actions on all three pages.');
} finally {
    await browser.close();
}
