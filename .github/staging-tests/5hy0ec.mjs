import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const url = fixture.origin + '/portal/accommodation/dtr';
const browser = await chromium.launch();
const page = await browser.newPage({ timezoneId: 'Pacific/Auckland', locale: 'en-NZ', viewport: { width: 1300, height: 1050 } });
page.setDefaultTimeout(14000);
const notes = page.getByRole('region', { name: 'Notes', exact: true });
const referral = ['Client referral', 'Discussed the type of home the client is looking for.\n\nNext step: Send suitable options and confirm their preferred move-in date.'];
const planning = ['Inspection planning', 'Coordinated schedules and prepared the inspection checklist.'];
const saveImage = (target, name) => target.screenshot({ path: `proof/TKT-5HY0EC-${name}.png`, animations: 'disabled' });

async function add([title, body]) {
    await notes.getByRole('button', { name: 'Add note', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'Add note', exact: true });
    await dialog.getByLabel('Title', { exact: true }).fill(title);
    await dialog.getByLabel('Note', { exact: true }).fill(body);
    await dialog.getByRole('button', { name: 'Save note', exact: true }).click();
    await expect(dialog).toBeHidden();
    await expect(notes.getByRole('button', { name: title, exact: true })).toBeVisible();
}

async function open(region, [title, body], date, filename) {
    await region.getByRole('button', { name: title, exact: true }).click();
    const dialog = page.getByRole('dialog', { name: title, exact: true });
    await expect(dialog).toBeVisible();
    await expect(dialog.locator('time')).toHaveText(date);
    assert.equal(await dialog.locator('p').textContent(), body);
    await expect(dialog.locator('p')).toHaveCSS('white-space', 'pre-wrap');
    if (filename) await saveImage(dialog, filename);
    await dialog.getByRole('button', { name: 'Close', exact: true }).click();
}

let step = 'sign in to staging';
try {
    await page.goto(fixture.origin + '/login');
    await expect(page).toHaveURL(fixture.origin + '/login');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(fixture.origin + '/portal/accommodation/**');
    await page.goto(url);
    await expect(page).toHaveURL(url);

    step = 'add two independent notes to an existing DTR';
    await add(referral);
    await add(planning);
    await page.reload();
    await expect(notes.getByRole('button', { name: referral[0], exact: true })).toContainText('Discussed the type of home');
    await expect(notes.getByRole('button', { name: planning[0], exact: true })).toContainText('Coordinated schedules');
    await expect(page.locator('input[value="Prepare inspection checklist"]')).toBeVisible();
    await saveImage(notes, '01-notes-list');
    step = 'verify the opened note and original remarks';
    await open(notes, referral, fixture.today, '02-opened-note');
    await open(notes, ['Existing remarks', fixture.remarks], fixture.today);

    step = 'reopen the same saved note from Recent days';
    const { STAGING_SSH_USER, STAGING_SSH_HOST, DTR_QA_RUN, DTR_QA_HASH } = process.env;
    assert.match(DTR_QA_RUN, /^\d+-\d+$/);
    assert.match(DTR_QA_HASH, /^[a-f0-9]{64}$/);
    execFileSync('ssh', [
        '-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=15', `${STAGING_SSH_USER}@${STAGING_SSH_HOST}`,
        `cd /var/www/epathways-staging && DTR_QA_MODE=history DTR_QA_RUN=${DTR_QA_RUN} DTR_QA_HASH=${DTR_QA_HASH} php`,
    ], { input: await readFile('.github/staging-tests/5hy0ec.php'), timeout: 30000, stdio: ['pipe', 'pipe', 'pipe'] });
    await page.reload();
    await page.getByRole('cell', { name: fixture.past, exact: true }).click();
    const history = notes.filter({ has: page.getByRole('button', { name: referral[0], exact: true }) });
    await expect(history).toBeVisible();
    await expect(history.getByRole('button', { name: 'Add note', exact: true })).toHaveCount(0);
    await expect(history.getByRole('button', { name: planning[0], exact: true })).toBeVisible();
    await expect(page.getByText('Prepare inspection checklist', { exact: true })).toBeVisible();
    await open(history, referral, fixture.past, '03-reopened-from-recent-days');
    await open(history, ['Existing remarks', fixture.remarks], fixture.past);
    console.log('Staging DTR notes passed: two notes saved and reloaded, paragraphs and old remarks intact, and the same notes reopen from a locked Recent day.');
} catch (error) {
    console.error(`Staging DTR test failed at ${step}: ${error.name}`);
    if (step !== 'sign in to staging') {
        console.error(error.message.split('\n').filter(line => /waiting for|locator\(|getByRole|getByLabel|Expected|Received|Timeout|Staging DTR fixture/.test(line)).slice(0, 12).join('\n'));
    }
    process.exitCode = 1;
} finally {
    await browser.close();
}
