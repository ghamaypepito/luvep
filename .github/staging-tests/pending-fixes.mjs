import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
if (fixture.origin !== 'https://staging.epathways.co.nz') throw new Error('Unexpected staging origin');
const browser = await chromium.launch();
const failures = [];

async function signIn(role) {
    const page = await browser.newPage({ viewport: { width: 1500, height: 950 } });
    await page.goto(`${fixture.origin}/login`);
    await page.locator('#email').fill(fixture[role].email);
    await page.locator('#password').fill(fixture[role].password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(`${fixture.origin}/portal/${role}/**`);
    return page;
}

async function check(label, fn) {
    try {
        await fn();
        console.log(`PASS ${label}`);
    } catch (error) {
        failures.push(label);
        const location = error.stack?.match(/pending-fixes\.mjs:\d+:\d+/)?.[0];
        console.error(`FAIL ${label}${location ? ` at ${location}` : ''}`);
    }
}

async function open(page, path) {
    expect((await page.goto(fixture.origin + path)).status()).toBe(200);
    expect(new URL(page.url()).pathname).toBe(path);
}

try {
    const accommodation = await signIn('accommodation');
    await check('#237 Accommodation Compose opens and clears a draft', async () => {
        await open(accommodation, '/portal/accommodation/compose');
        const newEmail = accommodation.getByRole('button', { name: 'New email', exact: true });
        await newEmail.click();
        const subject = accommodation.getByPlaceholder('Subject', { exact: true });
        await subject.fill('Staging QA draft');
        await newEmail.click();
        await expect(subject).toBeVisible();
        await expect(subject).toHaveValue('');
        await subject.screenshot({ path: 'proof/TKT-YYW7IE-compose-cleared.png' });
        await newEmail.screenshot({ path: 'proof/TKT-YYW7IE-new-email.png' });
    });
    await check('#239 Onboarding displays active stage counts and opens Archived', async () => {
        await open(accommodation, '/portal/accommodation/onboarding');
        const stage = accommodation.locator('select').filter({ has: accommodation.locator('option', { hasText: /All stages \(\d+\)/ }) });
        await expect(stage).toBeVisible();
        await stage.screenshot({ path: 'proof/TKT-IKIB4Y-active-stages.png' });
        await accommodation.getByRole('button', { name: 'Archived', exact: true }).click();
        await expect(accommodation).toHaveURL(/[?&]view=archived/);
        await accommodation.getByRole('button', { name: 'Archived', exact: true }).locator('..').screenshot({ path: 'proof/TKT-IKIB4Y-archived.png' });
    });
    await check('#246 Media Drive opens for Accommodation', async () => {
        await open(accommodation, '/portal/accommodation/media-drive');
        await expect(accommodation.getByRole('heading', { name: 'Media Drive', exact: true })).toBeVisible();
    });
    const education = await signIn('education');
    await check('#238 School Workspace opens enrolments, intakes and the email editor', async () => {
        await open(education, `/portal/education/schools/${fixture.schoolId}/management`);
        await education.getByRole('button', { name: 'Student Enrolments', exact: true }).click();
        await expect(education.getByText(/Student profile links appear automatically/)).toBeVisible();
        await education.getByRole('button', { name: 'Intakes', exact: true }).click();
        await expect(education.getByText(/Intake periods come from Programs/)).toBeVisible();
        await education.getByRole('button', { name: 'Communications', exact: true }).click();
        await education.getByRole('button', { name: 'New email', exact: true }).click();
        await expect(education.getByRole('button', { name: 'Send email', exact: true })).toBeVisible();
        await education.getByRole('button', { name: 'Send email', exact: true }).locator('xpath=ancestor::form[1]').screenshot({ path: 'proof/TKT-5N1LBR-school-email.png' });
    });
    await check('#248 Education Compose accepts an optional CC address', async () => {
        await open(education, '/portal/education/compose');
        const cc = education.getByLabel('CC (optional)', { exact: true });
        await cc.fill('staging-qa@example.test');
        await expect(cc).toHaveValue('staging-qa@example.test');
        await cc.locator('xpath=..').screenshot({ path: 'proof/TKT-7QQZVL-optional-cc.png' });
    });
    await check('#241 Education Leads displays both Updated date filters', async () => {
        await open(education, '/portal/education/leads');
        await education.getByRole('button', { name: /^Filters/ }).click();
        const from = education.getByLabel('Updated from', { exact: true });
        await from.fill('2026-11-01');
        await expect(from).toHaveValue('2026-11-01');
        await expect(education.getByLabel('Updated to', { exact: true })).toBeVisible();
        await from.locator('../..').screenshot({ path: 'proof/TKT-7NOA5O-date-range.png' });
    });
} finally {
    await browser.close();
}

if (failures.length) process.exitCode = 1;
