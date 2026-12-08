import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const browser = await chromium.launch();
let step = 'sign in as temporary Education staff';

try {
    const page = await browser.newPage({ viewport: { width: 1500, height: 960 }, timezoneId: 'Asia/Manila' });
    page.setDefaultTimeout(18000);
    await page.goto(fixture.origin + '/login');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(fixture.origin + '/portal/education/**');

    const contactLabel = page.getByText('Last contact', { exact: true });
    const tile = contactLabel.locator('..');
    const header = tile.locator('../../../..');
    const shortlist = page.getByRole('list', { name: 'Shortlisted programs' });
    for (const [index, row] of fixture.rows.entries()) {
        step = row.key + ' Last Contact state';
        await page.goto(fixture.origin + '/portal/education/leads/' + row.id + '?nav=students');
        await expect(page.getByRole('heading', { name: row.name, exact: true })).toBeVisible();
        if (row.days === null) {
            await expect(tile.getByText('No contact recorded', { exact: true })).toBeVisible();
            await expect(tile.locator('time')).toHaveCount(0);
        } else {
            const date = tile.locator('time');
            await expect(date).toHaveText(row.date);
            const relative = row.days === 0 ? 'Today' : row.days + ' days ago';
            await expect(tile.getByText(relative, { exact: true })).toBeVisible();
            assert.ok(await date.locator('..').evaluate((node, expected) => node.classList.contains(expected), row.class));
            const background = await date.locator('..').evaluate(node => getComputedStyle(node).backgroundColor);
            assert.ok(background !== 'rgba(0, 0, 0, 0)' && background !== 'transparent');
        }
        if (row.key === 'green') {
            await expect(shortlist.getByRole('listitem')).toHaveText(fixture.shortlist);
            await expect(shortlist.locator('..').locator('xpath=following-sibling::*[1]')).toContainText('Last contact');
        }
        await header.screenshot({
            path: 'proof/TKT-AVJHFS-0' + (index + 1) + '-' + row.key + '.png', animations: 'disabled',
        });
    }

    step = 'verify the shared Leads profile still uses its original Last Contact display';
    const legacy = fixture.rows.find(row => row.key === 'orange');
    await page.goto(fixture.origin + '/portal/education/leads/' + legacy.id);
    await expect(tile.getByText('Email sent', { exact: true })).toBeVisible();
    await expect(tile.locator('time')).toHaveCount(0);
    console.log('Verified five Last Contact colours, the empty state, Auckland dates in a Manila browser, the saved shortlist, and the shared Leads profile.');
} catch (error) {
    console.error('Staging browser failed while checking ' + step + ' (' + error.name + ').');
    process.exitCode = 1;
} finally {
    await browser.close();
}
