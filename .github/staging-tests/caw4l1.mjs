import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://luvep.com');
const browser = await chromium.launch();
try {
    const page = await browser.newPage({ baseURL: fixture.origin, viewport: { width: 1360, height: 900 } });
    await page.goto('/login');
    await page.locator('#email').fill(fixture.staffEmail);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');

    const engagement = '/portal/immigration/cases/engagement';
    await page.goto(engagement);
    await expect(page.getByRole('heading', { name: 'Generated documents', exact: true })).toBeVisible();
    await expect(page.locator('tbody tr').first()).toBeVisible();
    assert.ok(await page.locator('tbody tr').count() > 1, 'The unfiltered list should show existing Engagement rows.');
    console.log('The live unfiltered Generated documents list contains existing records.');

    const url = engagement + '?q=' + encodeURIComponent(fixture.caseReference);
    await page.goto(url);
    const row = page.getByRole('row').filter({
        has: page.locator('a[href="/portal/immigration/cases/' + fixture.caseId + '/profile"]'),
    });
    const trigger = row.getByRole('button', { name: /^Actions for / });
    const menu = page.getByRole('menu');
    const actions = ['Revise invoice', 'Audit trail', 'Upload signature', 'Archive engagement'];
    for (const action of actions) {
        await expect(row.getByRole('button', { name: action, exact: true })).toHaveCount(0);
    }
    await trigger.click();
    await expect(menu.getByRole('button')).toHaveText(actions);
    await page.keyboard.press('Escape');
    await expect(menu).toHaveCount(0);

    for (const [action, title] of [
        ['Revise invoice', /^Revise invoice/],
        ['Audit trail', 'Audit trail'],
        ['Upload signature', 'Upload client-provided signature'],
        ['Archive engagement', 'Archive engagement?'],
    ]) {
        await trigger.click();
        await menu.getByRole('button', { name: action, exact: true }).click();
        await expect(page.getByText(title, { exact: typeof title === 'string' }).first()).toBeVisible();
        await expect(menu).toHaveCount(0);
        if (action === 'Archive engagement') {
            await page.getByRole('button', { name: 'Cancel', exact: true }).click();
            await expect(row).toBeVisible();
        } else {
            await page.goto(url);
        }
        console.log(action + ' opened the expected dialog.');
    }
    await page.setViewportSize({ width: 390, height: 844 });
    await trigger.click();
    await expect(menu.getByRole('button')).toHaveText(actions);
    const visible = await menu.boundingBox();
    assert.ok(visible && visible.x >= 0 && visible.x + visible.width <= 390);
    console.log('The menu fits within a 390px viewport.');
    await page.keyboard.press('Escape');
    await page.setViewportSize({ width: 1360, height: 900 });
    await trigger.click();
    await menu.getByRole('button', { name: 'Archive engagement', exact: true }).click();
    const archiveResponse = page.waitForResponse(response =>
        response.request().method() === 'POST' &&
        new URL(response.url()).pathname === '/portal/immigration/cases/' + fixture.caseId + '/engagement/archive');
    await page.getByRole('button', { name: 'Archive', exact: true }).click();
    assert.ok((await archiveResponse).status() < 400);
    await expect(row).toHaveCount(0);
    await expect(page.getByText(/no engagement records match your search/i)).toBeVisible();
    await page.goto(engagement);
    await expect(page.locator('tbody tr').first()).toBeVisible();
    console.log('Only the test engagement was archived. The unfiltered list still loads.');
} finally {
    await browser.close();
}
