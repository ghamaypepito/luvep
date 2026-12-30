import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const { origin, staffEmail, password, primaryName, otherName } = JSON.parse(readFileSync(process.argv[2], 'utf8'));
assert.equal(origin, 'https://staging.epathways.co.nz');
const browser = await chromium.launch({ channel: 'chromium' });
try {
    const page = await browser.newPage({ baseURL: origin, viewport: { width: 1440, height: 1040 } });
    await page.goto('/login');
    await page.locator('#email').fill(staffEmail);
    await page.locator('#password').fill(password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');
    await page.goto('/portal/immigration/visa-types');

    const open = async (name) => {
        await page.getByRole('row').filter({ hasText: name }).getByRole('button', { name: 'Edit', exact: true }).click();
        await page.getByRole('button', { name: /^Visa checklist/ }).click();
    };
    const handle = (label) => page.getByRole('button', { name: `Reorder ${label}`, exact: true });
    const identitySection = page.getByRole('button', { name: /^Identity 3 documents/ }).locator('..');
    const checkOrder = async (labels) => {
        await expect(identitySection.getByRole('button', { name: /^Reorder QA / })).toHaveCount(3);
        for (const [index, label] of labels.entries()) {
            const row = identitySection.getByRole('button', { name: /^Reorder QA / }).nth(index);
            await expect(row).toHaveAccessibleName(`Reorder ${label}`);
            await expect(row.locator('..').getByText(`0${index + 1}`, { exact: true })).toBeVisible();
        }
        const employment = page.getByRole('button', { name: /^04 QA Employment Letter/ });
        await expect(employment).toBeVisible();
    };
    const original = ['QA Passport', 'QA Biographical Page', 'QA Face Photo'];
    const saved = ['QA Face Photo', 'QA Biographical Page', 'QA Passport'];
    await open(primaryName);
    await checkOrder(original);
    await identitySection.screenshot({ path: 'proof/01-original-order.png' });

    await handle('QA Face Photo').dragTo(handle('QA Passport').locator('..'));
    await checkOrder(['QA Face Photo', 'QA Passport', 'QA Biographical Page']);
    await identitySection.screenshot({ path: 'proof/02-dragged-up-and-renumbered.png' });

    await handle('QA Passport').dragTo(handle('QA Biographical Page').locator('..'));
    await checkOrder(saved);
    await identitySection.screenshot({ path: 'proof/03-dragged-down-and-renumbered.png' });
    await page.getByRole('button', { name: 'Save checklist', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Save checklist', exact: true })).toHaveCount(0);

    await page.reload();
    await open(otherName);
    await checkOrder(original);
    await handle('QA Face Photo').focus();
    await page.keyboard.press('ArrowUp');
    await checkOrder(['QA Passport', 'QA Face Photo', 'QA Biographical Page']);
    await expect(handle('QA Face Photo')).toBeFocused();
    await page.getByRole('button', { name: 'Cancel', exact: true }).click();

    await open(primaryName);
    await checkOrder(saved);
    await identitySection.screenshot({ path: 'proof/04-saved-order-after-reopen.png' });
    console.log('Drag up, drag down, sequential labels, save and reopen, independent checklist and keyboard reorder verified.');
} finally {
    await browser.close();
}
