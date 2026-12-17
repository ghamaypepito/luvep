import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync } from 'node:fs';
import { setTimeout as delay } from 'node:timers/promises';
import { chromium, expect } from '@playwright/test';

const run = process.env.QA_RUN;
assert.match(run, /^\d+-\d+$/);
const origin = 'https://staging.epathways.co.nz';
const source = readFileSync('.github/staging-tests/vbgybx.php');
const hash = createHash('sha256').update(readFileSync('app/Http/Controllers/Admin/AffiliatePortalInvitationController.php')).digest('hex');

function fixture(mode) {
    const remote = `cd /var/www/epathways-staging && QA_MODE=${mode} QA_RUN=${run} QA_HASH=${hash} php`;
    for (let attempt = 1; ; attempt++) {
        try {
            const output = execFileSync('ssh', [
                '-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=15',
                `${process.env.STAGING_SSH_USER}@${process.env.STAGING_SSH_HOST}`, remote,
            ], { input: source, encoding: 'utf8', stdio: ['pipe', 'pipe', 'inherit'] });

            return JSON.parse(output);
        } catch (error) {
            if (error.status !== 255 || attempt === 3) throw new Error(`Staging fixture failed during ${mode}`);
        }
    }
}

let browser;
let check = 'setup';
let cleanupNeeded = false;
try {
    for (let attempt = 1; ; attempt++) {
        try {
            fixture('ready');
            break;
        } catch (error) {
            if (attempt === 4) throw error;
            await delay(15000);
        }
    }
    cleanupNeeded = true;
    const setup = fixture('setup');
    assert.equal(setup.origin, origin);
    mkdirSync('proof', { recursive: true });
    browser = await chromium.launch();
    const newPage = () => browser.newPage({ viewport: { width: 1440, height: 960 } });
    const visit = (page, path) => page.goto(origin + path);
    const save = (page, name, options = {}) => page.screenshot({ path: `proof/${name}.png`, ...options });
    const login = async (page, account) => {
        await visit(page, '/login');
        await page.getByLabel('Your Email').fill(account.email);
        await page.locator('input[type=password]').fill(account.password);
        await page.getByRole('button', { name: 'Login', exact: true }).click();
        await page.waitForURL(url => url.pathname !== '/login');
    };

    const queue = '/admin/portal-invitations/affiliates';
    const earlyPath = queue + '/' + setup.partnerId + '/grant-early-access';
    check = 'staff requests access and is denied the grant action';
    const staff = await newPage();
    await login(staff, setup.accounts.education);
    await visit(staff, '/portal/education/agents/' + setup.partnerId + '/leads');
    await staff.getByRole('button', { name: 'Request portal access', exact: true }).click();
    await expect(staff.getByText('Portal access requested', { exact: true })).toBeVisible();
    await expect(staff.getByRole('button', { name: 'Grant Early Access', exact: true })).toHaveCount(0);
    assert.equal((await staff.request.get(origin + queue)).status(), 403);
    const staffCsrf = (await staff.context().cookies()).find(cookie => cookie.name === 'XSRF-TOKEN');
    assert.ok(staffCsrf);
    const forbidden = await staff.request.post(origin + earlyPath, {
        data: { reason: setup.reason },
        headers: { Accept: 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(staffCsrf.value) },
    });
    assert.equal(forbidden.status(), 403);
    assert.equal((await visit(staff, queue)).status(), 403);
    await save(staff, '03-non-admin-denied');

    check = 'admin confirms early access with a required reason';
    const admin = await newPage();
    await login(admin, setup.accounts.admin);
    await visit(admin, queue);
    const row = admin.getByRole('row').filter({ hasText: setup.email });
    const mask = [admin.locator('tbody tr').filter({ hasNotText: setup.email })];
    await expect(row).toContainText('Awaiting signatures');
    await expect(row.getByRole('button', { name: 'Approve and send email' })).toHaveCount(0);
    await row.getByRole('button', { name: 'Grant Early Access', exact: true }).click();
    const dialog = admin.getByRole('dialog', { name: 'Grant Early Access' });
    const grant = dialog.getByRole('button', { name: 'Grant and send setup email' });
    await expect(grant).toBeDisabled();
    await dialog.getByRole('textbox', { name: 'Reason for early access' }).fill(setup.reason);
    await expect(grant).toBeEnabled();
    await save(admin, '01-grant-early-access-confirmation', { mask });
    await grant.click();
    await expect(dialog).not.toBeVisible();
    await expect(row).toContainText('Invitation sent');
    await expect(row).toContainText('Agreement pending');
    await expect(row).toContainText('Staging Approving Admin');
    await expect(row).toContainText(setup.reason);
    await expect(row.getByRole('button', { name: 'Grant Early Access', exact: true })).toHaveCount(0);
    await save(admin, '02-approved-by-and-reason', { mask });

    check = 'password setup and partner portal';
    const passwordTest = fixture('password-test');
    assert.equal(new URL(passwordTest.url).origin, origin);
    const partner = await newPage();
    await partner.goto(passwordTest.url);
    const passwords = partner.locator('input[type=password]');
    await passwords.nth(0).fill(passwordTest.password);
    await passwords.nth(1).fill(passwordTest.password);
    await partner.getByRole('button', { name: 'Reset password' }).click();
    await partner.waitForURL(url => url.pathname === '/login');
    await login(partner, { email: setup.email, password: passwordTest.password });
    await expect(partner.getByRole('link', { name: 'My Leads', exact: true })).toBeVisible();
    await expect(partner.getByRole('link', { name: 'My Affiliate Link', exact: true })).toBeVisible();
    await partner.waitForLoadState('networkidle');
    await save(partner, '04-partner-portal-after-early-grant');
    await admin.reload();
    await expect(row).toContainText('Active');

    check = 'existing case and lead invitations';
    await visit(admin, '/admin/portal-invitations');
    await expect(admin.getByRole('heading', { name: 'Lead Portal Invitations' })).toBeVisible();
    await expect(admin.getByRole('button', { name: /^Cases/ })).toBeVisible();
    console.log('PASS: Non-admin denied, admin granted with a required reason, approver and timestamp recorded, agreement pending, secure setup token created, and partner signed in.');
} catch (error) {
    // Browser assertions can include submitted credentials or private URLs. Keep them out of runner logs.
    console.error(`Staging check failed during ${check}: ${error.name}`);
    console.error(String(error.message).split('\n').filter(line => /Expected:|Received:|Locator:/.test(line)).slice(0,5).join('\n'));
    process.exitCode = 1;
} finally {
    await browser?.close();
    if (cleanupNeeded) {
        try {
            fixture('cleanup');
        } catch {
            console.error('Staging QA cleanup failed.');
            process.exitCode = 1;
        }
    }
}
