import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const run = process.env.QA_RUN;
assert.match(run, /^\d+-\d+$/);
const origin = 'https://staging.epathways.co.nz';
const source = readFileSync('.github/staging-tests/atluec.php');
const hash = createHash('sha256').update(readFileSync('app/Services/PortalPassphrase.php')).digest('hex');

function fixture(mode) {
    const command = 'cd /var/www/epathways-staging && QA_MODE=' + mode + ' QA_RUN=' + run + ' QA_HASH=' + hash + ' php';
    for (let attempt = 1; ; attempt++) {
        try {
            return JSON.parse(execFileSync('ssh', ['-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=20',
                process.env.VPS_USER + '@' + process.env.VPS_HOST, command],
            { input: source, encoding: 'utf8', stdio: ['pipe', 'pipe', 'inherit'] }));
        } catch (error) {
            if (error.status !== 255 || attempt === 3) throw new Error('Staging fixture failed during ' + mode);
        }
    }
}

async function login(page, email, password) {
    await page.goto(origin + '/login');
    await page.getByLabel('Your Email').fill(email);
    await page.locator('input[type=password]').fill(password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
}

let browser;
let seeded = false;
let step = 'prepare fixtures';
try {
    const data = fixture('setup');
    seeded = true;
    mkdirSync('proof', { recursive: true });
    browser = await chromium.launch({ channel: 'chrome' });
    const admin = await browser.newPage({ viewport: { width: 1440, height: 960 } });
    step = 'admin sign-in';
    await login(admin, data.staffEmail, data.staffPassword);
    await admin.waitForURL(url => url.pathname !== '/login');
    await admin.goto(origin + '/admin/portal-invitations');

    async function openDetails() {
        await admin.getByPlaceholder('Search name, email, or lead ID…').fill(data.contactEmail);
        await admin.getByRole('button', { name: 'Actions for ' + data.name, exact: true }).click();
        await admin.getByText('View login details', { exact: true }).click();
        const details = admin.getByRole('dialog', { name: 'Login details', exact: true });
        await expect(details.getByText(data.clientEmail, { exact: true })).toBeVisible();
        await expect(details.getByRole('link', { name: origin + '/login', exact: true })).toBeVisible();
        await expect(details.getByText(data.contactEmail, { exact: true })).toHaveCount(0);
        await expect(details.locator('input[type=password]')).toHaveCount(0);
        return details;
    }

    step = 'admin views login details';
    const details = await openDetails();
    await details.screenshot({ path: 'proof/admin-login-details.png' });
    step = 'confirmed one-time reset';
    admin.once('dialog', dialog => dialog.dismiss());
    await details.getByRole('button', { name: 'Reset password', exact: true }).click();
    await expect(admin.getByRole('dialog', { name: 'Account credentials', exact: true })).toHaveCount(0);
    admin.once('dialog', dialog => dialog.accept());
    await details.getByRole('button', { name: 'Reset password', exact: true }).click();
    const fresh = admin.getByRole('dialog', { name: 'Account credentials', exact: true });
    const masked = fresh.getByLabel('Generated passphrase', { exact: true });
    await expect(masked).toBeVisible();
    await expect(masked).toHaveAttribute('type', 'password');
    const replacement = await masked.inputValue();
    assert.ok(/^[A-Z][A-Za-z]{9}[0-9]{2}$/.test(replacement), 'Expected exactly ten letters starting in uppercase and two digits');
    assert.ok(replacement !== data.oldPassword, 'Expected the reset to issue a different passphrase');
    await fresh.locator(':scope > div').screenshot({ path: 'proof/one-time-passphrase-masked.png' });
    await fresh.getByRole('button', { name: 'Done', exact: true }).click();
    await expect(fresh).toHaveCount(0);
    await admin.reload();
    const reopened = await openDetails();
    await expect(fresh).toHaveCount(0);
    await reopened.getByRole('button', { name: 'Close', exact: true }).click();

    step = 'old password rejected and new passphrase accepted';
    const client = await browser.newPage({ viewport: { width: 1440, height: 960 } });
    await login(client, data.clientEmail, data.oldPassword);
    await expect(client.getByText(/credentials.*match|incorrect|invalid email or password/i)).toBeVisible();
    await login(client, data.clientEmail, replacement);
    await client.waitForURL(url => url.pathname.startsWith('/portal/lead'));
    const restricted = await client.request.get(origin + '/admin/leads/' + data.leadId + '/portal-invitation/login-details', { headers: { Accept: 'application/json' } });
    assert.equal(restricted.status(), 403);
    await client.screenshot({ path: 'proof/signed-in-with-passphrase.png' });
    step = 'reusing the same password in a fresh browser session';
    const secondSession = await browser.newPage();
    await login(secondSession, data.clientEmail, replacement);
    await secondSession.waitForURL(url => url.pathname.startsWith('/portal/lead'));
    assert.equal(fixture('inspect').audit, true);
    console.log('Verified exact login email, cancel and confirm reset, one-time display, role restriction, audit entry, and two normal sign-ins with the same 12-character password after the previous password was rejected.');
} catch (error) {
    throw new Error('Staging verification failed at ' + step, { cause: error });
} finally {
    try { await browser?.close(); } finally { if (seeded) fixture('cleanup'); }
}
