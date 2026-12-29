import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const browser = await chromium.launch();
try {
    const page = await browser.newPage({ baseURL: fixture.origin, viewport: { width: 1360, height: 900 } });
    await page.goto('/login');
    await page.locator('#email').fill(fixture.staffEmail);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');

    const url = '/portal/immigration/cases/engagement?q=' + encodeURIComponent(fixture.caseReference);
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
} finally {
    await browser.close();
}
