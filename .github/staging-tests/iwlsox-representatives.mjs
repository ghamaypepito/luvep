import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash, randomBytes } from 'node:crypto';
import { mkdirSync, readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const run = process.env.QA_RUN;
assert.match(run, /^\d+-\d+$/);
const isolated = process.env.QA_ISOLATED === '1';
const origin = isolated ? 'http://127.0.0.1:8020' : 'https://luvep.com';
const source = readFileSync('.github/staging-tests/iwlsox-representatives.php');
const hash = createHash('sha256').update(readFileSync('app/Http/Controllers/Admin/AffiliateCompanyController.php')).digest('hex');

function fixture(mode, data = {}) {
    const payload = Buffer.from(JSON.stringify(data)).toString('base64');
    if (isolated) {
        return JSON.parse(execFileSync('php', {
            input: source, encoding: 'utf8', env: { ...process.env, QA_MODE: mode, QA_HASH: hash, QA_PAYLOAD: payload },
        }));
    }
    const command = 'cd /var/www/epathways-production && QA_MODE=' + mode + ' QA_DEPLOYED_SHA=' + process.env.QA_DEPLOYED_SHA + ' QA_RUN=' + run + ' QA_HASH=' + hash + ' QA_PAYLOAD=' + payload + ' php';
    for (let attempt = 1; ; attempt++) {
        try {
            const output = execFileSync('ssh', [
                '-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=20',
                process.env.PROD_SSH_USER + '@' + process.env.PROD_SSH_HOST, command,
            ], { input: source, encoding: 'utf8', stdio: ['pipe', 'pipe', 'inherit'] });
            return JSON.parse(output);
        } catch (error) {
            if (error.status !== 255 || attempt === 3) throw new Error('Production fixture failed during ' + mode);
        }
    }
}

let browser;
let initialized = false;
let step = 'setup';
try {
    initialized = true;
    const data = fixture('setup');
    assert.equal(data.origin, origin);
    mkdirSync('proof', { recursive: true });
    browser = await chromium.launch();
    const newPage = () => browser.newPage({ viewport: { width: 1480, height: 1010 } });
    const shot = (locator, file) => locator.screenshot({ path: 'proof/' + file + '.png' });
    const signIn = async (page, email, password) => {
        await page.goto(origin + '/login');
        await page.getByLabel('Your Email').fill(email);
        await page.locator('input[type=password]').fill(password);
        await page.getByRole('button', { name: 'Login', exact: true }).click();
        await page.waitForURL(url => url.pathname !== '/login');
    };
    const admin = await newPage();
    await signIn(admin, data.adminEmail, data.password);

    step = 'both verification options';
    const registration = origin + '/admin/agents/applications/register';
    for (const [index, type] of ['company', 'individual'].entries()) {
        const company = type === 'company';
        await admin.goto(registration);
        await admin.getByLabel('Applicant type').selectOption(type);
        await admin.getByLabel(company ? 'Company name' : 'Full name', { exact: true }).fill('QA ' + type + ' registration');
        await admin.getByLabel(company ? 'Company contact email' : 'Email address', { exact: true }).fill(data.applications[index]);
        await admin.getByLabel('Phone number', { exact: true }).fill('0210000000');
        await admin.getByLabel('Country or location', { exact: true }).fill('Auckland');
        await admin.getByRole('radio', { name: company ? 'Send verification email now' : 'Continue without sending' }).check();
        await shot(admin.getByRole('heading', { name: 'Register affiliate partner' }).locator('..'), company ? 'send-verification-company' : 'defer-verification-individual');
        if (company) {
            const submission = admin.waitForRequest(request => request.method() === 'POST' && request.url() === registration);
            await admin.route(registration, route => route.fulfill({ status: 204 }));
            await admin.getByRole('button', { name: 'Register partner', exact: true }).click();
            const saved = fixture('send', (await submission).postDataJSON());
            await admin.unroute(registration);
            await admin.goto(origin + saved.registration);
            await expect(admin.getByText('Email verification pending', { exact: true })).toBeVisible();
            await expect(admin.getByRole('button', { name: 'Approve application' })).toHaveCount(0);
        } else {
            await admin.getByRole('button', { name: 'Register partner', exact: true }).click();
            await expect(admin.getByText('Email verification deferred', { exact: true })).toBeVisible();
            await admin.getByRole('button', { name: 'Approve application', exact: true }).click();
            await admin.waitForURL(url => /^\/admin\/agents\/\d+$/.test(url.pathname));
        }
    }

    step = 'company and representative edits';
    const companyURL = origin + '/admin/agents/applications/' + data.companyId;
    await admin.goto(companyURL);
    await admin.getByRole('button', { name: 'Edit company details' }).click();
    let edit = admin.getByRole('form', { name: 'Edit company details' });
    const renamed = data.companyName + ' Updated';
    await edit.getByLabel('Company name', { exact: true }).fill(renamed);
    await edit.getByLabel('Country or location', { exact: true }).fill('Wellington');
    await shot(edit, 'edit-company');
    const companySave = admin.waitForResponse(response => response.request().method() === 'PATCH'
        && response.url().endsWith('/company'), { timeout: 12000 });
    await edit.getByRole('button', { name: 'Save company details' }).click();
    try {
        console.log('Company save status', (await companySave).status());
        await expect(admin.getByRole('heading', { name: renamed, exact: true })).toBeVisible();
    } catch (error) {
        const alerts = await managerAlerts(admin);
        console.log('Company editor alerts:', alerts);
        await admin.screenshot({ path: 'proof/company-edit-diagnostic.png' });
        throw error;
    }
    const reps = ['QA Representative One', 'QA Representative Two'];
    const manager = admin.getByRole('region', { name: 'Company management' });
    for (const [index, name] of reps.entries()) {
        await manager.getByRole('button', { name: 'Add representative', exact: true }).click();
        const form = manager.getByRole('form', { name: 'Add company representative' });
        await form.getByLabel('Representative name', { exact: true }).fill(name);
        await form.getByLabel('Representative email', { exact: true }).fill(data.representatives[index]);
        await form.getByRole('button', { name: 'Save new representative' }).click();
        await expect(manager.getByRole('listitem', { name, exact: true })).toBeVisible();
    }
    await manager.getByRole('listitem', { name: reps[0], exact: true }).getByRole('button', { name: 'Edit representative' }).click();
    await manager.getByLabel('Representative email', { exact: true }).fill(data.representatives[2]);
    await manager.getByRole('button', { name: 'Save representative details', exact: true }).click();
    await admin.getByRole('dialog').getByRole('button', { name: 'Change email', exact: true }).click();
    await expect(manager.getByText(data.representatives[2], { exact: true })).toBeVisible();
    await expect(manager.getByText(data.representatives[0], { exact: true })).toHaveCount(0);

    step = 'separate setup invitations and sign-ins';
    const pages = [];
    for (const [index, email] of [data.representatives[2], data.representatives[1]].entries()) {
        const { setupUrl } = fixture('invite', { email });
        assert.equal(new URL(setupUrl).origin, origin);
        const page = await newPage();
        pages.push(page);
        const password = 'QA9' + randomBytes(20).toString('hex');
        await page.goto(setupUrl);
        await page.getByLabel('New password', { exact: true }).fill(password);
        await page.getByLabel('Confirm password', { exact: true }).fill(password);
        await page.getByRole('button', { name: 'Reset password', exact: true }).click();
        await page.waitForURL(origin + '/login');
        await signIn(page, email, password);
        await page.waitForURL(origin + '/portal/sub-agent/dashboard');
        await expect(page.getByText(renamed, { exact: true })).toBeVisible();
        await expect(page.getByText(reps[index], { exact: true }).first()).toBeVisible();
        await page.screenshot({ path: 'proof/representative-' + (index + 1) + '-portal.png' });
    }
    fixture('verify');
    await admin.reload();
    await expect(manager.getByText('Access granted', { exact: true })).toHaveCount(2);
    await shot(manager, 'company-representatives');

    step = 'independent removal';
    await manager.getByRole('listitem', { name: reps[0], exact: true }).getByRole('button', { name: 'Remove representative' }).click();
    await admin.getByRole('dialog').getByRole('button', { name: 'Remove representative', exact: true }).click();
    await expect(manager.getByRole('listitem', { name: reps[0], exact: true })).toHaveCount(0);
    await pages[0].reload();
    await pages[0].waitForURL(origin + '/login');
    await pages[1].reload();
    await expect(pages[1].getByText(renamed, { exact: true })).toBeVisible();
    console.log('Verified both registration choices, company and representative edits, distinct setup and sign-in, and independent removal.');
} catch (error) {
    throw new Error('Production check failed at ' + step, { cause: error });
} finally {
    try { await browser?.close(); } finally { if (initialized) fixture('cleanup'); }
}

async function managerAlerts(page) {
    return (await page.getByRole('region', { name: 'Company management' }).getByRole('alert').allTextContents())
        .map(value => value.slice(0, 180));
}
