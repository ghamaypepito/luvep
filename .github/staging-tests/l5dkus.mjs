import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const isolated = process.env.QA_ISOLATED === '1';
const release = process.env.QA_RELEASE;
if (release) assert.match(release, /^[0-9a-f]{40}$/);
const origin = isolated ? 'http://127.0.0.1:8020' : release ? 'https://luvep.com' : 'https://staging.epathways.co.nz';
const source = readFileSync('.github/staging-tests/l5dkus.php');
const hash = createHash('sha256').update(readFileSync('app/Http/Controllers/Admin/AffiliatePortalInvitationController.php')).digest('hex');
const run = process.env.QA_RUN;
assert.match(run, /^\d+-\d+$/);

function fixture(mode, data = {}) {
    const payload = Buffer.from(JSON.stringify(data)).toString('base64');
    if (isolated) {
        return JSON.parse(execFileSync('php', {
            input: source, encoding: 'utf8', env: { ...process.env, QA_MODE: mode, QA_HASH: hash, QA_PAYLOAD: payload },
        }));
    }
    const directory = release ? '/var/www/epathways-production' : '/var/www/epathways-staging';
    const command = 'cd ' + directory + ' && QA_MODE=' + mode + ' QA_RUN=' + run + ' QA_HASH=' + hash
        + ' QA_RELEASE=' + (release ?? '') + ' QA_PAYLOAD=' + payload + ' php';
    for (let attempt = 1; ; attempt++) {
        try {
            const output = execFileSync('ssh', [
                '-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=18',
                process.env.QA_USER + '@' + process.env.QA_HOST, command,
            ], { input: source, encoding: 'utf8', stdio: ['pipe', 'pipe', 'inherit'] });
            return JSON.parse(output);
        } catch (error) {
            if (error.status !== 255 || attempt === 3) throw new Error('Browser QA connection or fixture failed during ' + mode);
        }
    }
}

let browser;
let initialized = false;
let step = 'fixture setup';
try {
    const data = fixture('setup');
    initialized = true;
    mkdirSync('proof', { recursive: true });
    browser = await chromium.launch();
    const context = await browser.newContext({ viewport: { width: 1460, height: 940 }, permissions: ['clipboard-read', 'clipboard-write'] });
    const admin = await context.newPage();
    const signIn = async (page, email, password) => {
        await page.goto(origin + '/login');
        await page.getByLabel('Your Email').fill(email);
        await page.locator('input[type=password]').fill(password);
        await page.getByRole('button', { name: 'Login', exact: true }).click();
        await page.waitForURL(url => url.pathname !== '/login');
    };
    await signIn(admin, data.addresses.admin, data.password);
    await admin.goto(origin + '/admin/portal-invitations/affiliates');
    const menu = admin.getByRole('menu');
    const trigger = admin.getByRole('button', { name: 'Actions for ' + data.name, exact: true });

    step = 'invitation menu, captured email, and copy';
    const passwords = new Map();
    const credentialRoute = /\/admin\/portal-invitations\/affiliates\/\d+\/credentials(?:\/\d+)?$/;
    let recipientKind;
    let reply;
    await admin.route(credentialRoute, async route => {
        reply = fixture('generate', { kind: recipientKind });
        await route.fulfill({ status: 200, json: reply });
    });
    for (const kind of ['one', 'two']) {
        recipientKind = kind;
        await trigger.click();
        await expect(menu.getByRole('button', { name: 'Generate credentials', exact: true })).toBeVisible();
        if (kind === 'one') await menu.screenshot({ path: 'proof/01-invitation-actions.png' });
        await menu.getByRole('button', { name: 'Generate credentials', exact: true }).click();
        const dialog = admin.getByRole('dialog');
        const select = dialog.getByRole('combobox', { name: 'Recipient' });
        const value = await select.getByRole('option').filter({ hasText: data.addresses[kind] }).getAttribute('value');
        await select.selectOption(value);
        if (kind === 'one') await dialog.screenshot({ path: 'proof/02-select-representative.png' });
        await dialog.getByRole('button', { name: 'Generate and email' }).click();
        await expect(dialog.getByRole('status')).toContainText('with a copy to Ma’am Eireen');
        await dialog.getByRole('button', { name: 'Copy credentials' }).click();
        const copied = await admin.evaluate(() => navigator.clipboard.readText());
        assert.ok(copied === reply.instructions, 'Copied message and captured mail must match');
        passwords.set(kind, copied.match(/^Password: (.+)$/m)?.[1]);
        if (kind === 'one') await dialog.screenshot({ path: 'proof/03-generated-and-email-cc.png' });
        await dialog.getByRole('button', { name: 'Close' }).click();
    }
    assert.ok(passwords.get('one') && passwords.get('two') && passwords.get('one') !== passwords.get('two'));
    console.log('Captured both credential emails, verified their To and CC addresses, and checked the exact clipboard text.');

    step = 'separate direct sign-ins';
    for (const [kind, name] of [['one', 'QA Representative One'], ['two', 'QA Representative Two']]) {
        const page = await browser.newPage({ viewport: { width: 1460, height: 940 } });
        await signIn(page, data.addresses[kind], passwords.get(kind));
        await page.waitForURL(origin + '/portal/sub-agent/dashboard');
        await expect(page.getByText(data.name, { exact: true })).toBeVisible();
        await expect(page.getByText(name, { exact: true }).first()).toBeVisible();
        await page.screenshot({ path: 'proof/04-login-' + kind + '.png' });
    }

    step = 'application delete and cancel';
    const applications = origin + '/admin/agents/applications';
    await admin.goto(applications + '?search=' + encodeURIComponent(data.addresses.unlinked));
    const row = admin.getByRole('row').filter({ hasText: data.addresses.unlinked });
    const openDelete = async () => {
        await row.getByRole('button', { name: 'Actions for QA Unlinked Application', exact: true }).click();
        await menu.getByRole('button', { name: 'Delete application', exact: true }).click();
    };
    await openDelete();
    const confirm = admin.getByRole('dialog');
    await confirm.screenshot({ path: 'proof/05-delete-confirmation.png' });
    await confirm.getByRole('button', { name: 'Cancel', exact: true }).click();
    await expect(row).toBeVisible();
    await openDelete();
    await confirm.getByRole('button', { name: 'Delete application', exact: true }).click();
    await expect(row).toHaveCount(0);
    await expect(admin.getByText('No applications match this name or email.')).toBeVisible();
    await admin.goto(applications + '?search=' + encodeURIComponent(data.addresses.company));
    await admin.getByRole('button', { name: 'Actions for ' + data.name, exact: true }).click();
    await expect(menu.getByRole('button', { name: 'Delete application', exact: true })).toHaveCount(0);
    console.log('Separate representative logins, Delete cancellation, deletion, and linked record protections passed.');
} catch (error) {
    throw new Error('Affiliate browser check failed at ' + step, { cause: error });
} finally {
    try { await browser?.close(); } finally { if (initialized) fixture('cleanup'); }
}
