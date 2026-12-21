import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const origin = 'https://staging.epathways.co.nz';
const source = readFileSync('.github/staging-tests/oxg4cx.php');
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

let data;
let browser;
try {
    data = fixture('setup');
    mkdirSync('proof', { recursive: true });
    browser = await chromium.launch();
    const page = await browser.newPage({ viewport: { width: 1500, height: 980 } });
    await page.goto(origin + '/login');
    await page.getByLabel('Your Email').fill(data.email);
    await page.locator('input[type=password]').fill(data.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');
    for (const [preset, counts] of Object.entries(data.periods)) {
        await page.goto(origin + '/portal/education/reports?preset=' + preset);
        const card = page.getByRole('button', { name: `Proposal Sent: ${counts.count} students with recorded entries`, exact: true });
        await expect(card.getByText('Accumulated ' + counts.accumulated, { exact: true })).toBeVisible();
        await card.locator('..').screenshot({ path: 'proof/' + preset + '.png' });
        await card.click();
        const panel = page.getByRole('heading', { name: 'Education · Proposal Sent', exact: true }).locator('../../..');
        await expect(panel.locator('li')).toHaveCount(counts.count);
        await expect(panel.locator('li').filter({ hasText: data.prefix })).toHaveCount(counts.current_fixture_count);
        console.log(preset + ' counts and scoped drill-down reconciled.');
    }
} finally {
    try { await browser?.close(); } finally { if (data) fixture('cleanup'); }
}
