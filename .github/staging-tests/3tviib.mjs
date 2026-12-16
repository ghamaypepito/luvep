import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const run = process.env.QA_RUN;
assert.match(run, /^\d+-\d+$/);
const origin = 'https://staging.epathways.co.nz';
const source = readFileSync('.github/staging-tests/3tviib.php');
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

    check = 'public registration and email verification';
    const applicant = await newPage();
    await visit(applicant, '/affiliate/apply');
    await applicant.getByRole('textbox', { name: 'Full name' }).fill(setup.name);
    await applicant.getByRole('textbox', { name: 'Email address' }).fill(setup.email);
    await applicant.getByRole('textbox', { name: 'Phone number' }).fill('000000000');
    await applicant.getByRole('textbox', { name: 'Country or location' }).fill('New Zealand');
    await applicant.getByRole('checkbox', { name: /contact me/ }).check();
    await applicant.getByRole('button', { name: 'Submit application', exact: true }).click();
    await expect(applicant.getByRole('heading', { name: 'Check your email' })).toBeVisible();
    await save(applicant, '01-registration-submitted');
    const verification = fixture('registration');
    assert.equal(new URL(verification.url).origin, origin);
    await applicant.goto(verification.url);
    await applicant.getByRole('button', { name: 'Confirm my email' }).click();
    await expect(applicant.getByRole('heading', { name: 'Awaiting review' })).toBeVisible();

    check = 'admin search and application approval';
    const admin = await newPage();
    await login(admin, setup.accounts.admin);
    await visit(admin, '/admin/agents/applications');
    await admin.getByRole('textbox', { name: 'Applicant name or email' }).fill(setup.email);
    await admin.getByRole('button', { name: 'Search', exact: true }).click();
    await admin.waitForURL(url => url.searchParams.get('search') === setup.email);
    await expect(admin.getByRole('button', { name: 'Search', exact: true })).toBeVisible();
    await expect(admin.locator('tbody tr')).toHaveCount(1);
    const applicationLink = admin.getByRole('link', { name: setup.name, exact: true });
    await expect(applicationLink).toBeVisible();
    await expect(admin.getByRole('row').filter({ hasText: setup.email })).toContainText('Awaiting review');
    await save(admin, '02-application-visible-in-admin');
    await applicationLink.click();
    await admin.getByRole('button', { name: 'Approve application', exact: true }).click();
    await admin.waitForURL(/\/admin\/agents\/\d+$/);
    const partnerId = new URL(admin.url()).pathname.split('/').at(-1);
    await expect(admin.getByRole('button', { name: 'Request portal access', exact: true })).toBeVisible();
    await save(admin, '03-partner-profile-request');

    check = 'staff request and admin-only approval';
    const staff = await newPage();
    await login(staff, setup.accounts.education);
    await visit(staff, `/portal/education/agents/${partnerId}/leads`);
    await staff.getByRole('button', { name: 'Request portal access', exact: true }).click();
    await expect(staff.getByText('Portal access requested', { exact: true })).toBeVisible();
    assert.equal((await staff.request.get(origin + '/admin/portal-invitations/affiliates')).status(), 403);

    check = 'signature gate and signed pending request';
    const queue = '/admin/portal-invitations/affiliates';
    await visit(admin, queue);
    const row = admin.getByRole('row').filter({ hasText: setup.email });
    const mask = [admin.locator('tbody tr').filter({ hasNotText: setup.email })];
    await expect(row).toContainText('Awaiting signatures');
    await expect(row.getByRole('button', { name: 'Approve and send email' })).toHaveCount(0);
    await save(admin, '04-approval-awaits-signatures', { mask });
    fixture('signed-agreement');
    await admin.reload();
    await expect(row).toContainText('Pending approval');
    await save(admin, '05-signed-request-ready-to-approve', { mask });

    check = 'approve and issue setup email';
    await admin.context().grantPermissions(['clipboard-read', 'clipboard-write'], { origin });
    await row.getByRole('button', { name: 'Approve and send email' }).click();
    await expect(row).toContainText('Invitation sent');
    await expect(row.getByRole('button', { name: 'Resend setup email' })).toBeVisible();
    await row.getByRole('button', { name: 'Copy sign-in instructions' }).click();
    const copied = await admin.evaluate(() => navigator.clipboard.readText());
    assert.ok(copied.includes(setup.email) && copied.includes(origin + '/login') && !copied.includes('/reset-password/'));
    await save(admin, '06-invitation-sent', { mask });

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
    await save(partner, '07-affiliate-portal-access');
    await admin.reload();
    await expect(row).toContainText('Active');

    check = 'existing case and lead invitations';
    await visit(admin, '/admin/portal-invitations');
    await expect(admin.getByRole('heading', { name: 'Lead Portal Invitations' })).toBeVisible();
    await expect(admin.getByRole('button', { name: /^Cases/ })).toBeVisible();
    console.log('PASS: Public submission and verification, admin lookup, staff request and authorization, signature gate, approval and setup token, copied instructions, partner login, and existing invitation page.');
} catch (error) {
    // Browser assertions can include submitted credentials or private URLs. Keep them out of runner logs.
    console.error(`Staging check failed during ${check}: ${error.name}`);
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
