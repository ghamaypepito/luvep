import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const isolated = process.env.QA_ISOLATED === '1';
const host = isolated ? 'http://127.0.0.1:8010' : 'https://staging.epathways.co.nz';
const accommodation = host + '/portal/accommodation';
const run = process.env.QA_RUN;
assert.match(run, /^\d+-\d+$/);
const name = 'QA Home Enquiry ' + run;
const client = 'qa-ulnx-client-' + run + '@example.test';
const staff = 'qa-ulnx-staff-' + run + '@example.test';
const source = readFileSync('.github/staging-tests/ulnx7n.php');
const fixture = action => {
    if (isolated) {
        return JSON.parse(execFileSync('php', { input: source, encoding: 'utf8', env: { ...process.env, QA_ACTION: action } }));
    }
    const command = 'cd /var/www/epathways-staging && QA_RUN=' + run + ' QA_ACTION=' + action + ' php';
    for (let attempt = 1; ; attempt++) {
        try {
            return JSON.parse(execFileSync('ssh', [
                '-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=18',
                process.env.QA_USER + '@' + process.env.QA_HOST, command,
            ], { input: source, encoding: 'utf8', stdio: ['pipe', 'pipe', 'inherit'] }));
        } catch (error) {
            if (error.status !== 255 || attempt === 3) throw new Error('Could not run staging fixture: ' + action);
        }
    }
};

let browser, setup;
try {
    setup = fixture('setup');
    mkdirSync('proof', { recursive: true });
    browser = await chromium.launch();
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
    await page.goto(host + '/accommodation/help-me-find-a-home');
    for (const [selector, value] of Object.entries({
        full_name: name, email: client, phone: '+64 21 000 0000', home_size: '3 bedrooms',
        household_size: '3', move_in_date: '2027-02-15', requirements: 'One off-street car park',
    })) await page.locator('#' + selector).fill(value);
    await page.getByLabel('Hobsonville', { exact: true }).check();
    await page.getByLabel('Other suburb or area', { exact: true }).check();
    await page.locator('#other_suburb').fill('Te Atatu');
    await page.getByLabel('Fully furnished', { exact: true }).check();
    await page.locator('#weekly_budget').selectOption('700');
    await page.locator('#stay_duration').selectOption({ label: 'Long-term (12 months or more)' });
    await page.getByRole('button', { name: 'Submit enquiry' }).click();
    await expect(page.getByText('Your enquiry has been submitted.', { exact: true })).toBeVisible();
    await page.goto(accommodation + '/onboarding?stage=registration');
    await page.waitForURL(/\/login/);
    await page.locator('input#email').fill(staff);
    await page.locator('input#password').fill(setup.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');
    await page.goto(accommodation + '/onboarding?stage=registration&search=' + encodeURIComponent(client));
    const onboarding = page.getByRole('row').filter({ hasText: name });
    await expect(onboarding).toContainText('Cold Lead');
    await expect(onboarding).toContainText('Not matched');
    await expect(onboarding).toContainText('Registration / Leads');
    await page.getByRole('table').screenshot({ path: 'proof/01-onboarding.png' });
    const fromOnboarding = await onboarding.getByRole('link', { name: 'View' }).getAttribute('href');
    await onboarding.getByRole('link', { name: 'View' }).click();
    await expect(page.getByRole('heading', { name, exact: true })).toBeVisible();
    for (const answer of [client, '+64 21 000 0000', 'Te Atatu', '3 bedrooms', 'NZ$700', 'One off-street car park', 'Help Me Find a Home']) {
        await expect(page.getByText(answer, { exact: true })).toBeVisible();
    }
    await page.locator('article').screenshot({ path: 'proof/02-shared-enquiry.png' });
    await page.getByRole('link', { name: 'Back to Cold Leads', exact: true }).click();
    const fromLeads = page.getByRole('link', { name, exact: true });
    await expect(fromLeads).toHaveAttribute('href', fromOnboarding);
    await fromLeads.click();
    await expect(page.getByRole('heading', { name, exact: true })).toBeVisible();
    console.log('Public submission appeared in Registration / Leads as an unmatched Cold Lead. Both views opened the same enquiry URL and answers.');
} finally {
    try { await browser?.close(); } finally { if (setup) fixture('cleanup'); }
}
