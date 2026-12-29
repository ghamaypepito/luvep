import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const browser = await chromium.launch();
try {
    const page = await browser.newPage({ baseURL: fixture.origin });
    await page.goto('/login');
    await page.locator('#email').fill(fixture.staffEmail);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');

    for (const query of ['', '?q=' + encodeURIComponent(fixture.caseReference)]) {
        await page.goto('/portal/immigration/cases/engagement' + query);
        const data = await page.locator('[data-page]').getAttribute('data-page');
        const state = JSON.parse(data);
        assert.equal(state.component, 'portal/immigration/Engagement');
        assert.ok(!state.props.loadError, 'Engagement listing failed');
        const match = state.props.generated?.find(entry => entry.case_id === fixture.caseId);
        assert.ok(match?.has_invoice, 'Legacy invoice missing from Engagement list');
        await expect(page.getByRole('row').filter({ hasText: fixture.caseReference })).toBeVisible();
        console.log(query ? 'Legacy invoice appears in search.' : 'Legacy invoice appears in the full list.');
    }
} finally {
    await browser.close();
}
