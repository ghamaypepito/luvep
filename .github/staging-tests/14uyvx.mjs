import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const reportUrl = fixture.origin + '/portal/accommodation/reports';
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1500, height: 1000 }, timezoneId: 'Asia/Manila' });
page.setDefaultTimeout(18000);
let step = 'sign in';

try {
    await page.goto(fixture.origin + '/login');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(fixture.origin + '/portal/accommodation/**');
    await page.goto(reportUrl);

    let screenshotIndex = 0;
    for (const [preset, period] of Object.entries(fixture.periods)) {
        const other = Object.values(fixture.periods).find(candidate => candidate.label !== period.label);
        const weekButton = page.getByRole('button', { name: period.label, exact: true });
        step = period.label;
        await weekButton.click();
        await expect(weekButton).toHaveAttribute('aria-pressed', 'true');
        await expect(page.getByRole('heading', { name: 'Accommodation reports' })).toBeVisible();
        for (const [card, tenant] of Object.entries(period.rows)) {
            step = period.label + ', ' + card;
            const cardButton = page.locator('.ai-tenancy-cards button').filter({ hasText: card });
            if (await cardButton.getAttribute('aria-expanded') !== 'true') await cardButton.click();
            const panel = page.locator('#weekly-tenancy-details');
            await expect(panel.getByRole('heading', { name: card + ' · ' + period.label, exact: true })).toBeVisible();
            const allRows = panel.locator('tbody tr');
            const matching = allRows.filter({ hasText: tenant.name });
            await expect(matching).toHaveCount(1);
            await expect(allRows.filter({ hasText: other.rows[card].name })).toHaveCount(0);
            await expect(matching.getByRole('cell', { name: fixture.address, exact: true })).toBeVisible();
            await expect(matching.getByRole('cell', { name: 'Completed', exact: true })).toBeVisible();
            await expect(matching.locator('time')).toHaveAttribute('datetime', period.date);
            await expect(cardButton.locator('.ai-metric-value')).toHaveText(String(await allRows.count()));
            const link = matching.getByRole('link', { name: 'View tenant' });
            const href = new URL(await link.getAttribute('href'), fixture.origin);
            assert.equal(href.origin, fixture.origin);
            assert.equal(href.pathname, '/portal/accommodation/tenants/' + tenant.id);

            const header = page.locator('.accommodation-insights .ai-header');
            await header.evaluate(e => e.scrollIntoView({ block: 'start' }));
            const top = await header.boundingBox();
            const row = await matching.boundingBox();
            const details = await panel.boundingBox();
            const scroll = await page.evaluate(() => ({ x: window.scrollX, y: window.scrollY }));
            const y = Math.max(0, top.y + scroll.y - 12);
            const bottom = Math.min(details.y + details.height, row.y + row.height + 26) + scroll.y + 12;
            await page.screenshot({
                path: 'proof/TKT-14UYVX-' + String(++screenshotIndex).padStart(2, '0') + '-' + preset.replace('_', '-') + '-' + card.toLowerCase().replaceAll(' ', '-') + '.png',
                fullPage: true,
                clip: { x: top.x + scroll.x - 8, y, width: top.width + 16, height: bottom - y },
                mask: [allRows.filter({ hasNotText: tenant.name })],
                maskColor: '#e5e7eb',
                animations: 'disabled',
            });

            await link.click();
            await expect(page).toHaveURL(href.href);
            await expect(page.getByRole('heading', { name: tenant.name, exact: true })).toBeVisible();
            if (preset === 'this_week' && card === 'Move-Outs') {
                await expect(page.getByRole('link', { name: 'Edit', exact: true })).toHaveCount(0);
            }
            await page.goBack();
            await expect(weekButton).toHaveAttribute('aria-pressed', 'true');
            console.log(step + ' passed with Auckland date ' + period.date + ' and correct tenant profile.');
        }
    }
} catch (error) {
    console.error('Staging verification failed during ' + step + ': ' + error.name);
    if (step !== 'sign in') console.error(error.message);
    process.exitCode = 1;
} finally {
    await browser.close();
}
