import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const origin = 'https://staging.epathways.co.nz';
const source = readFileSync('.github/staging-tests/5dv8cp.php');
const hash = createHash('sha256').update(readFileSync('app/Services/Reports/EducationReportService.php')).digest('hex');
const run = process.env.QA_RUN;
assert.match(run, /^\d+-\d+$/);

function fixture(mode) {
    const command = 'cd /var/www/epathways-staging && QA_MODE=' + mode + ' QA_RUN=' + run + ' QA_HASH=' + hash + ' php';
    for (let attempt = 1; ; attempt++) {
        try {
            return JSON.parse(execFileSync('ssh', [
                '-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=18',
                process.env.QA_USER + '@' + process.env.QA_HOST, command,
            ], { input: source, encoding: 'utf8', stdio: ['pipe', 'pipe', 'inherit'] }));
        } catch (error) {
            if (error.status !== 255 || attempt === 3) throw new Error('Could not run staging fixture: ' + mode);
        }
    }
}

let initialized = false;
let browser;
try {
    const data = fixture('setup');
    initialized = true;
    mkdirSync('proof', { recursive: true });
    browser = await chromium.launch();
    const page = await browser.newPage({ viewport: { width: 1500, height: 980 } });
    await page.goto(origin + '/login');
    await page.getByLabel('Your Email').fill(data.email);
    await page.locator('input[type=password]').fill(data.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');
    await page.goto(origin + '/portal/education/reports?preset=this_week');

    const card = page.getByRole('button', { name: `Followed-up: ${data.count} clients with recorded follow-ups`, exact: true });
    const screen = page.getByRole('button', { name: `Pre-Screening Done: ${data.screened} students with recorded entries`, exact: true });
    await expect(card).toBeVisible();
    await expect(screen).toBeVisible();
    await card.locator('..').screenshot({ path: 'proof/01-weekly-report-cards.png' });
    await card.click();
    const panel = page.getByRole('heading', { name: 'Education · Followed-up', exact: true }).locator('../../..');
    const rows = panel.locator('li');
    await expect(rows).toHaveCount(data.count);
    await expect(rows.filter({ hasText: data.prefix })).toHaveCount(2);
    await expect(rows.filter({ hasText: 'Client update only' })).toHaveCount(0);
    await panel.screenshot({ path: 'proof/02-followed-up-client-list.png', mask: [rows.filter({ hasNotText: data.prefix })] });
    await screen.click();
    const screened = page.getByRole('heading', { name: 'Education · Pre-Screening Done', exact: true }).locator('../../..');
    await expect(screened.locator('li')).toHaveCount(data.screened);
    await expect(screened.locator('li').filter({ hasText: data.prefix })).toHaveCount(3);
    console.log('Weekly follow-up count and matching list, cross-source deduplication, update-only exclusion, and Pre-Screening card/list reconciliation passed.');
} finally {
    try { await browser?.close(); } finally { if (initialized) fixture('cleanup'); }
}
