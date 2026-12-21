import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const run = process.env.QA_RUN;
assert.match(run, /^\d+-\d+$/);
const isolated = process.env.QA_ISOLATED === '1';
const origin = isolated ? 'http://127.0.0.1:8020' : 'https://staging.epathways.co.nz';
const source = readFileSync('.github/staging-tests/4zpjvz.php');
const hash = createHash('sha256').update(readFileSync('app/Services/Reports/EducationStageHistory.php')).digest('hex');

function fixture(mode) {
    if (isolated) {
        return JSON.parse(execFileSync('php', {
            input: source, encoding: 'utf8', env: { ...process.env, QA_MODE: mode, QA_HASH: hash },
        }));
    }
    const command = 'cd /var/www/epathways-staging && QA_MODE=' + mode + ' QA_RUN=' + run + ' QA_HASH=' + hash + ' php';
    for (let attempt = 1; ; attempt++) {
        try {
            const output = execFileSync('ssh', [
                '-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=20',
                process.env.STAGING_SSH_USER + '@' + process.env.STAGING_SSH_HOST, command,
            ], { input: source, encoding: 'utf8', stdio: ['pipe', 'pipe', 'inherit'] });
            return JSON.parse(output);
        } catch (error) {
            if (error.status !== 255 || attempt === 3) throw new Error('Staging fixture failed during ' + mode);
        }
    }
}

let browser;
let setupCompleted = false;
let step = 'setup';
try {
    const data = fixture('setup');
    setupCompleted = true;
    assert.equal(data.origin, origin);
    mkdirSync('proof', { recursive: true });
    browser = await chromium.launch();
    const page = await browser.newPage({ viewport: { width: 1450, height: 980 } });
    step = 'staging sign-in';
    await page.goto(origin + '/login');
    await page.getByLabel('Your Email').fill(data.adminEmail);
    await page.locator('input[type=password]').fill(data.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');
    const report = origin + '/portal/education/reports';
    await page.goto(report + '?preset=custom&from=' + data.date + '&to=' + data.date);
    const department = page.getByRole('group', { name: 'Department', exact: true });
    await expect(department).toContainText('3 students · 5 stage events');
    const dashboard = department.locator('..');
    const [corrected, confirmed, progressed] = data.names;

    for (const [stage, count, names, image] of [
        ['Pre-Screening Done', 3, [corrected, confirmed, progressed], 'pre-screening-report'],
        ['School Enrolment', 2, [confirmed, progressed], 'school-enrolment-report'],
    ]) {
        step = stage;
        await page.getByRole('button', { name: stage + ': ' + count + ' students with recorded entries', exact: true }).click();
        const panel = page.getByRole('heading', { name: 'Education · ' + stage, exact: true }).locator('../../..');
        await expect(panel.getByRole('listitem')).toHaveCount(count);
        for (const name of names) await expect(panel.getByText(name, { exact: true })).toBeVisible();
        if (stage === 'School Enrolment') await expect(panel.getByText(corrected, { exact: true })).toHaveCount(0);
        await dashboard.screenshot({ path: 'proof/' + image + '.png' });
    }
    step = 'current register';
    await page.goto(report + '?preset=all');
    await page.getByRole('button', { name: /^Pre-Screening Done: \d+ current students$/ }).click();
    const panel = page.getByRole('heading', { name: 'Education · Pre-Screening Done', exact: true }).locator('../../..');
    await expect(panel.getByText(corrected, { exact: true })).toHaveCount(1);
    await expect(panel.getByText(progressed, { exact: true })).toHaveCount(0);
    console.log('Verified dated and current stage drill-downs, distinct students, and a genuine same-day progression.');
} catch (error) {
    throw new Error('Staging check failed at ' + step, { cause: error });
} finally {
    try { await browser?.close(); } finally { if (setupCompleted) fixture('cleanup'); }
}
