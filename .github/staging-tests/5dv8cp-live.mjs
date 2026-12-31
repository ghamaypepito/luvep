import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const { email, password, prefix, labels } = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const browser = await chromium.launch({ channel: 'chromium' });
try {
    const page = await browser.newPage({ baseURL: 'https://luvep.com', viewport: { width: 1440, height: 980 } });
    await page.goto('/login');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');
    for (const [preset, expected] of [['this_week', labels.slice(0, 3)], ['last_week', [labels[4]]]]) {
        await page.goto('/portal/education/reports?preset=' + preset);
        const card = page.getByRole('button', { name: /^Followed-up: \d+ clients with recorded follow-ups$/ });
        await expect(card).toBeVisible();
        const count = Number((await card.getAttribute('aria-label')).match(/: (\d+) /)[1]);
        await expect(card.getByText(String(count), { exact: true })).toBeVisible();
        await card.click();
        const panel = page.getByRole('heading', { name: 'Education · Followed-up', exact: true }).locator('../../..');
        const rows = panel.locator('li');
        assert.equal(await rows.count(), count, preset + ': Followed-up card and list length differ');
        const qaRows = rows.filter({ hasText: prefix });
        assert.equal(await qaRows.count(), expected.length, preset + ': unexpected number of test clients');
        for (const label of expected) {
            assert.equal(await qaRows.getByText(prefix + ' ' + label, { exact: true }).count(), 1, preset + ': a test client is missing or duplicated');
        }
        console.log(preset + ': visible Followed-up count matched the drill-down list. The test clients matched the expected set.');
    }
    console.log('Verified cross-source deduplication, manual and note-only inclusion, update-only exclusion, and weekly boundaries.');
} finally {
    await browser.close();
}
