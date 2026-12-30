import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const { origin, staffEmail, password, existingEmail, existingId, newEmail } =
    JSON.parse(readFileSync(process.argv[2], 'utf8'));
assert.equal(origin, 'https://staging.epathways.co.nz');
const browser = await chromium.launch({ channel: 'chromium' });
try {
    const page = await browser.newPage({ baseURL: origin, viewport: { width: 1440, height: 1000 } });
    await page.goto('/login');
    await page.locator('#email').fill(staffEmail);
    await page.locator('#password').fill(password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');

    await page.goto('/portal/english/learners?search=QA%20Review%20Learner');
    const existing = page.getByRole('row').filter({ hasText: existingEmail });
    await expect(existing.getByRole('link', { name: 'View profile' })).toHaveAttribute('href', `/portal/english/leads/${existingId}`);
    page.once('dialog', dialog => dialog.accept());
    await existing.getByRole('button', { name: 'Mark review complete', exact: true }).click();
    await expect(existing.getByText(/^Completed ·/)).toBeVisible();
    await expect(page.getByRole('row').filter({ hasText: 'Pending QA Review Learner' })
        .getByRole('button', { name: 'Mark review complete', exact: true })).toBeVisible();
    await existing.screenshot({ path: 'proof/01-review-completed.png' });

    await page.goto('/portal/english/dashboard');
    const reviewPanel = page.getByRole('region', { name: 'Completed English Reviews' });
    await expect(reviewPanel.getByRole('link', { name: 'Existing QA Review Learner' }))
        .toHaveAttribute('href', `/portal/english/leads/${existingId}`);
    await expect(reviewPanel.getByText('Pending QA Review Learner')).toHaveCount(0);
    await expect(page.getByRole('row').filter({ hasText: existingEmail })).toHaveCount(0);
    await reviewPanel.screenshot({ path: 'proof/02-dashboard-completed-english-reviews.png' });

    await page.goto('/portal/english/learners');
    await page.getByRole('button', { name: 'Add learner', exact: true }).click();
    const form = page.getByRole('dialog', { name: 'Add learner' });
    await form.getByRole('textbox', { name: 'Given names' }).fill('New QA');
    await form.getByRole('textbox', { name: 'Family name' }).fill('English Learner');
    await form.getByRole('textbox', { name: 'Email' }).fill(existingEmail);
    await form.getByRole('button', { name: 'Save learner' }).click();
    await expect(form.getByRole('alert')).toContainText('A record already uses this email or phone');
    await form.screenshot({ path: 'proof/03-duplicate-blocked.png' });
    await form.getByRole('textbox', { name: 'Email' }).fill(newEmail);
    await form.getByRole('button', { name: 'Save learner' }).click();
    await page.waitForURL(/\/portal\/english\/leads\/\d+$/);
    assert.notEqual(new URL(page.url()).pathname, `/portal/english/leads/${existingId}`);
    await expect(page.getByText('New QA English Learner', { exact: true }).first()).toBeVisible();
    await expect(page.getByRole('button', { name: /^Documents/ }).first()).toBeVisible();
    await page.getByRole('button', { name: 'Add pathway', exact: true }).click();
    const pathway = page.getByRole('dialog', { name: 'Add pathway' });
    await expect(pathway.getByRole('combobox', { name: 'Pathway' })).toBeVisible();
    await pathway.getByRole('combobox', { name: 'Pathway' }).selectOption('education');
    await expect(pathway.getByRole('combobox', { name: 'Starting stage' })).toBeVisible();
    await pathway.screenshot({ path: 'proof/04-add-pathway-from-learner-profile.png' });
    console.log('Verified review completion, dashboard listing, exam exclusion, duplicate protection, learner profile and pathway picker.');
} finally {
    await browser.close();
}
