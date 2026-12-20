import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const run = process.env.QA_RUN;
assert.match(run, /^\d+-\d+$/);
const origin = 'https://staging.epathways.co.nz';
const source = readFileSync('.github/staging-tests/iwlsox.php');
const hash = createHash('sha256').update(readFileSync('app/Http/Controllers/Admin/AffiliateApplicationController.php')).digest('hex');
function fixture(mode, payload = {}) {
    const params = Buffer.from(JSON.stringify(payload)).toString('base64');
    const command = 'cd /var/www/epathways-staging && QA_MODE=' + mode + ' QA_RUN=' + run + ' QA_HASH=' + hash + ' QA_PAYLOAD=' + params + ' php';
    for (let attempt = 1; ; attempt++) {
        try {
            const output = execFileSync('ssh', ['-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=20',
                process.env.STAGING_SSH_USER + '@' + process.env.STAGING_SSH_HOST, command],
            { input: source, encoding: 'utf8', stdio: ['pipe', 'pipe', 'inherit'] });
            return JSON.parse(output);
        } catch (error) {
            if (error.status !== 255 || attempt === 3) throw new Error('Staging fixture failed during ' + mode);
        }
    }
}
let browser;
let step = 'setup';
try {
    const setup = fixture('setup');
    assert.equal(setup.origin, origin);
    mkdirSync('proof', { recursive: true });
    browser = await chromium.launch();
    const newPage = () => browser.newPage({ viewport: { width: 1480, height: 1000 } });
    const screenshot = (page, name) => page.screenshot({ path: 'proof/' + name + '.png' });

    for (const type of ['individual', 'company']) {
        step = type + ' public form';
        const page = await newPage();
        await page.goto(origin + '/affiliate/apply');
        const isCompany = type === 'company';
        await page.getByRole('combobox', { name: 'Applicant type' }).selectOption(type);
        const details = setup[type];
        await expect(page.getByRole('textbox', { name: isCompany ? 'Full name' : 'Company name', exact: true })).toHaveCount(0);
        if (isCompany) await expect(page.getByRole('textbox', { name: 'Company (optional)', exact: true })).toHaveCount(0);
        await page.getByRole('textbox', { name: isCompany ? 'Company name' : 'Full name', exact: true }).fill(details.name);
        await page.getByRole('textbox', { name: 'Email address' }).fill(details.email);
        await page.getByRole('textbox', { name: 'Phone number' }).fill('0210000000');
        await page.getByRole('textbox', { name: 'Country or location' }).fill('Auckland');
        await page.getByRole('checkbox', { name: /contact me/ }).check();
        await screenshot(page, type + '-registration');

        const post = page.waitForRequest(request => request.method() === 'POST' && request.url() === origin + '/affiliate/apply');
        await page.route(origin + '/affiliate/apply', route => route.fulfill({ status: 204 }));
        await page.getByRole('button', { name: isCompany ? 'Save application' : 'Submit application', exact: true }).click();
        const registration = fixture('register', (await post).postDataJSON());
        await page.unroute(origin + '/affiliate/apply');
        await page.goto(registration.url);
        await page.getByRole('button', { name: 'Confirm my email' }).click();
        if (isCompany) {
            await expect(page.getByRole('combobox', { name: 'Applicant type' })).toHaveValue('company');
            await expect(page.getByRole('textbox', { name: 'Company name' })).toHaveValue(details.name);
            await page.getByRole('button', { name: 'Submit application', exact: true }).click();
        }
        await expect(page.getByRole('heading', { name: 'Awaiting review' })).toBeVisible();
        await page.close();
    }

    step = 'approve synthetic applicants with mail faked';
    fixture('approve');
    const admin = await newPage();
    await admin.goto(origin + '/login');
    await admin.getByLabel('Your Email').fill(setup.adminEmail);
    await admin.locator('input[type=password]').fill(setup.password);
    await admin.getByRole('button', { name: 'Login', exact: true }).click();
    await admin.waitForURL(url => url.pathname !== '/login');
    const list = origin + '/admin/agents/applications?search=' + encodeURIComponent(setup.tag);
    await admin.goto(list);
    const row = name => admin.getByRole('row').filter({ hasText: name });
    const menu = async name => {
        await row(name).getByRole('button', { name: 'Actions for ' + name }).click();
        return admin.getByRole('menu');
    };
    const individual = setup.individual.name;
    const company = setup.company.name;
    const unlinked = setup.unlinked.name;
    await expect(row(individual)).toContainText(/individual/i);
    await expect(row(company)).toContainText(/company/i);

    step = 'list View and Disable actions';
    let actions = await menu(individual);
    await expect(actions.getByRole('button', { name: 'Disable account' })).toBeVisible();
    await expect.poll(async () => {
        const button = await row(individual).getByRole('button', { name: 'Actions for ' + individual }).boundingBox();
        const menuBox = await actions.boundingBox();
        return button && menuBox && Math.abs((button.x + button.width) - (menuBox.x + menuBox.width)) < 8;
    }).toBe(true);
    await screenshot(admin, 'application-actions');
    await actions.getByRole('link', { name: 'View application' }).click();
    await expect(admin.getByRole('heading', { name: individual })).toBeVisible();
    await admin.goto(list);
    actions = await menu(individual);
    await actions.getByRole('button', { name: 'Disable account' }).click();
    await admin.getByRole('dialog').getByRole('button', { name: 'Disable account' }).click();
    await expect(row(individual)).toContainText('Disabled');

    step = 'archive partner and unlinked application';
    actions = await menu(company);
    await actions.getByRole('button', { name: 'Archive partner' }).click();
    await admin.getByRole('dialog').getByRole('button', { name: 'Archive partner' }).click();
    await expect(row(company)).toHaveCount(0);
    actions = await menu(unlinked);
    await expect(actions.getByRole('button', { name: 'Disable account' })).toHaveCount(0);
    await actions.getByRole('button', { name: 'Archive application' }).click();
    await admin.getByRole('dialog').getByRole('button', { name: 'Archive application' }).click();
    await expect(row(unlinked)).toHaveCount(0);
    await admin.getByRole('link', { name: 'Archived', exact: true }).click();
    await expect(row(company)).toContainText('Archived');
    await expect(row(unlinked)).toContainText('Archived');
    await screenshot(admin, 'archived-applications');
    await row(company).getByRole('link', { name: company }).click();
    await expect(admin.getByRole('link', { name: 'Open partner profile' })).toBeVisible();
    console.log('Staging verified registration types, company draft resume, approval, View, Disable, Archive and archived details.');
} catch (error) {
    throw new Error('Staging check failed at ' + step, { cause: error });
} finally {
    try { await browser?.close(); } finally { fixture('cleanup'); }
}
