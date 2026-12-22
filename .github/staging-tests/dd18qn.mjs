import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync } from 'node:fs';
import assert from 'node:assert/strict';
import { chromium, expect } from '@playwright/test';

const host = 'https://staging.epathways.co.nz';
const portal = '/portal/accommodation';
const run = process.env.QA_RUN;
assert.match(run, /^\d+-\d+$/);
const source = readFileSync('.github/staging-tests/dd18qn.php');
const fixture = (action) => {
    for (let attempt = 1; ; attempt++) {
        try {
            return JSON.parse(execFileSync('ssh', [
                '-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=15',
                process.env.QA_USER + '@' + process.env.QA_HOST,
                'cd /var/www/epathways-staging && QA_RUN=' + run + ' QA_ACTION=' + action + ' php',
            ], { input: source, encoding: 'utf8', stdio: ['pipe', 'pipe', 'inherit'] }));
        } catch (error) {
            if (error.status !== 255 || attempt === 3) throw new Error('Staging fixture step failed: ' + action);
        }
    }
};

let browser, seed;
try {
    seed = fixture('setup');
    mkdirSync('proof', { recursive: true });
    browser = await chromium.launch();
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
    const visit = (path) => page.goto(host + path, { waitUntil: 'domcontentloaded' });
    const screenshot = (locator, filename) => locator.screenshot({ path: 'proof/' + filename + '.png' });
    await visit('/accommodation/expression-of-interest-hot');
    await expect(page.getByRole('radio', { name: 'Apply for a room' })).toBeChecked();
    await page.getByRole('radio', { name: 'Renew my current tenancy' }).check();
    const form = page.locator('form').filter({ has: page.getByRole('heading', { name: 'Request a tenancy renewal' }) });
    await form.getByLabel('Full name').fill(seed.name + ' Tenant');
    await form.getByLabel('Email address').fill(seed.tenantEmail);
    await form.getByLabel('Phone number').fill('0210001234');
    await form.getByLabel('Current rental address and room').fill(seed.propertyName);
    await screenshot(form, '03-public-renewal');
    await form.getByRole('button', { name: 'Request renewal' }).click();
    await expect(page.getByText(/Your renewal request was received/).first()).toBeVisible();
    await visit(portal + '/onboarding');
    await page.waitForURL(/\/login/);
    await page.locator('input#email').fill(seed.staffEmail);
    await page.locator('input#password').fill(seed.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL((url) => url.pathname !== '/login');

    const base = portal + '/onboarding?stage=registration&search=' + encodeURIComponent(seed.name);
    await visit(base);
    const hot = page.getByRole('row').filter({ hasText: seed.name + ' Hot' });
    const cold = page.getByRole('row').filter({ hasText: seed.name + ' Cold' });
    await expect(hot).toContainText('Hot Lead');
    await expect(cold).toContainText('Not matched');
    await expect(cold).toContainText('Cold Lead');
    await page.getByLabel('Lead type').selectOption('hot');
    await expect(cold).toHaveCount(0);
    await expect(hot).toBeVisible();
    await screenshot(page.getByRole('main').getByRole('table'), '01-hot-filter');
    await page.getByLabel('Lead type').selectOption('cold');
    await expect(hot).toHaveCount(0);
    await expect(cold).toBeVisible();
    await screenshot(page.getByRole('main').getByRole('table'), '02-cold-filter');
    assert.match(await cold.getByRole('link', { name: 'View' }).getAttribute('href'), /\/leads\/home-enquiries\//);
    await visit(portal + '/applications/' + seed.hot);
    await expect(page.getByRole('button', { name: 'Copy rental application link' })).toBeVisible();
    const applicationUrl = await page.getByLabel('Rental application link').inputValue();
    assert.match(new URL(applicationUrl).pathname, /^\/pre-tenancy\//);

    await visit(portal + '/renewals/requests');
    const request = page.locator('article').filter({ hasText: seed.tenantEmail });
    await expect(request).toContainText(seed.propertyName);
    await screenshot(request, '04-staff-renewal-request');
    await visit(portal + '/move-out/' + seed.term + '?renewals=pipeline');
    await page.getByRole('button', { name: 'Send renewal form', exact: true }).click();
    const sendForm = page.locator('form').filter({ has: page.getByRole('heading', { name: 'Send renewal form' }) });
    await expect(sendForm).toContainText(seed.tenantEmail);
    await screenshot(sendForm, '05-staff-renewal-link');
    const renewal = fixture('link');
    const tenantPage = await browser.newPage();
    const renewalResponse = await tenantPage.goto(host + renewal.path);
    assert.equal(renewalResponse.status(), 200);
    assert.equal(renewalResponse.headers()['referrer-policy'], 'no-referrer');
    await expect(tenantPage.getByRole('heading', { name: /renewal/i }).first()).toBeVisible();
    assert.notEqual(new URL(applicationUrl).pathname, renewal.path);

    await visit(portal + '/duplicate-review?search=' + encodeURIComponent(seed.tenantEmail));
    const candidate = page.getByRole('article').filter({ hasText: seed.name + ' Hot' }).filter({ hasText: seed.name + ' Tenant' });
    await expect(candidate).toContainText('Same email');
    await candidate.getByRole('button', { name: 'Approve merge' }).click();
    await expect(candidate.getByRole('button', { name: 'Confirm merge' })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Merged profiles', exact: true })).toHaveCount(0);
    await screenshot(candidate, '06-duplicate-approval');
    await candidate.getByRole('button', { name: 'Confirm merge' }).click();
    await expect(page.getByRole('heading', { name: 'Merged profiles', exact: true })).toBeVisible();
    await screenshot(page.getByRole('article').filter({ hasText: seed.name + ' Hot' }).filter({ hasText: seed.name + ' Tenant' }), '07-merged-profile');
    console.log('Verified Hot and Cold filters, unmatched lead, private staff renewal link using array mail, public renewal request, and confirmed duplicate merge.');
} finally {
    try { await browser?.close(); } finally { if (seed) fixture('cleanup'); }
}
