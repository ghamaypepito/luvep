import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const run = process.env.QA_RUN;
assert.match(run, /^\d+-\d+$/);
const origin = 'https://staging.epathways.co.nz';
const source = readFileSync('.github/staging-tests/petkev.php');
const hash = (file) => createHash('sha256').update(readFileSync(file)).digest('hex');

function fixture(mode) {
    const values = {
        QA_RUN: run, QA_MODE: mode,
        QA_CONTROLLER: hash('app/Http/Controllers/ComposeController.php'),
        QA_VIEW: hash('resources/js/components/email/ComposeView.jsx'),
    };
    const env = Object.entries(values).map(([key, value]) => key + '=' + value).join(' ');
    const command = 'cd /var/www/epathways-staging && ' + env + ' php';
    for (let attempt = 1; ; attempt++) {
        try {
            const result = execFileSync('ssh', [
                '-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=20',
                process.env.STAGING_SSH_USER + '@' + process.env.STAGING_SSH_HOST, command,
            ], { input: source, encoding: 'utf8', stdio: ['pipe', 'pipe', 'inherit'] });
            return JSON.parse(result);
        } catch (error) {
            if (error.status !== 255 || attempt === 3) throw new Error('Staging fixture failed during ' + mode);
        }
    }
}

let browser;
try {
    const sample = fixture('setup');
    assert.equal(sample.origin, origin);
    mkdirSync('proof', { recursive: true });
    browser = await chromium.launch();
    const page = await browser.newPage({ viewport: { width: 1480, height: 930 } });
    await page.goto(origin + '/login');
    await page.getByRole('textbox', { name: 'Your Email' }).fill(sample.email);
    await page.locator('input[type=password]').fill(sample.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login', { timeout: 20000 });
    await page.goto(origin + '/portal/education/compose');

    const toggle = page.getByRole('button', { name: 'Search sent emails', exact: true });
    const sent = page.locator('aside').filter({ has: toggle });
    const search = sent.getByRole('searchbox', { name: 'Search sent emails by recipient or subject' });
    const older = sent.getByRole('button', { name: /January intake follow-up/ });
    await expect(toggle).toBeVisible();
    await expect(search).toBeHidden();
    await expect(sent.getByText(/Recent programme update/)).toHaveCount(100);
    await expect(older).toHaveCount(0);

    await toggle.click();
    await expect(search).toBeFocused();
    await search.fill('Jamie Reyes');
    await expect(older).toBeVisible();
    await older.click();
    await expect(page.getByText(sample.subject, { exact: true })).toHaveCount(2);
    await page.screenshot({ path: 'proof/older-email-open.png' });

    for (const query of [sample.recipient, sample.subject]) {
        await search.fill(query);
        await expect(page).toHaveURL(url => url.searchParams.get('sent_search') === query);
        await expect(older).toBeVisible();
    }

    await search.fill('Recent programme update');
    await expect(sent.getByText(/Recent programme update/)).toHaveCount(25);
    await sent.getByRole('button', { name: 'Older', exact: true }).click();
    await expect(page).toHaveURL(url => url.searchParams.get('sent_page') === '2');
    await expect(search).toHaveValue('Recent programme update');

    await search.fill('PETKEV no matching email');
    await expect(sent.getByText('No matching emails.')).toBeVisible();
    await sent.screenshot({ path: 'proof/no-results.png' });

    await search.clear();
    await expect(sent.getByText(/Recent programme update/)).toHaveCount(100);
    await expect(older).toHaveCount(0);
    await search.press('Escape');
    await expect(search).toBeHidden();
    await expect(toggle).toBeFocused();
    await sent.screenshot({ path: 'proof/initial-sent-list.png' });
    console.log('Staging passed: hidden and focused search, older email by name, address and subject, preview, pagination, no matches, clear, and close.');
} finally {
    try {
        await browser?.close();
    } finally {
        fixture('cleanup');
    }
}
