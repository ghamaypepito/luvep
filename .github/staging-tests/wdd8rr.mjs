import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const run = process.env.QA_RUN;
assert.match(run, /^\d+-\d+$/);
const origin = 'https://staging.epathways.co.nz';
const source = readFileSync('.github/staging-tests/wdd8rr.php');
const hash = createHash('sha256').update(readFileSync('app/Http/Controllers/LeadPortalController.php')).digest('hex');

function fixture(mode) {
    const remote = 'cd /var/www/epathways-staging && QA_MODE=' + mode + ' QA_RUN=' + run + ' QA_HASH=' + hash + ' php';
    for (let retries = 0; ; retries++) {
        try {
            return JSON.parse(execFileSync('ssh', [
                '-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=15',
                process.env.STAGING_SSH_USER + '@' + process.env.STAGING_SSH_HOST, remote,
            ], { input: source, encoding: 'utf8', stdio: ['pipe', 'pipe', 'inherit'] }));
        } catch (error) {
            if (error.status !== 255 || retries === 2) throw new Error('Staging fixture failed in ' + mode);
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
    const viewport = { width: 1530, height: 1040 };
    const login = async (page, account) => {
        await page.goto(origin + '/login');
        await page.getByLabel('Your Email').fill(account.email);
        await page.locator('input[type=password]').fill(account.password);
        await page.getByRole('button', { name: 'Login', exact: true }).click();
        await page.waitForURL(url => url.pathname !== '/login');
    };
    const staff = await browser.newPage({ viewport });
    await login(staff, setup.staff);
    for (const group of setup.groups) {
        step = group.size + ' applicants: explicit grant';
        const primary = group.cases[0];
        const unapproved = group.cases.at(-1);
        await staff.goto(origin + '/admin/portal-invitations');
        await staff.getByPlaceholder('Search name, email, or lead ID…').fill(group.email);
        const primaryRow = staff.getByRole('row').filter({ hasText: primary.name });
        await primaryRow.getByTitle('More actions').click();
        await staff.getByRole('menu').getByText('Add family assessments', { exact: true }).click();
        const dialog = staff.getByRole('dialog');
        for (const member of group.cases.slice(1, -1)) {
            await dialog.getByRole('checkbox', { name: new RegExp(member.name) }).check();
        }
        await expect(dialog.getByRole('checkbox', { name: /Unapproved/ })).not.toBeChecked();
        await dialog.getByRole('button', { name: 'Approve family assessments' }).click();
        await expect(dialog).not.toBeVisible();

        step = group.size + ' applicants: shared login';
        const client = await browser.newPage({ viewport });
        await login(client, group);
        await client.goto(origin + '/portal/lead/forms');
        await expect(client.getByRole('heading', { name: /^Visa Assessment/ })).toHaveCount(group.size);
        assert.equal((await client.request.get(origin + '/portal/lead/visa-assessment?case=' + unapproved.id)).status(), 404);
        for (const member of group.cases.slice(0, -1)) {
            step = group.size + ' applicants: completing ' + member.name;
            const title = 'Visa Assessment — ' + setup.visa + ' (' + member.name + ')';
            await client.getByRole('button', { name: new RegExp(title.replace(/[.*+?^$(){}|[\]\\]/g, '\\$&')) }).click();
            await expect(client.getByRole('heading', { name: 'Visa Information Form — ' + member.name, exact: true })).toBeVisible();
            const field = client.locator('label').filter({ hasText: /^Country When Application is Submitted$/ }).locator('..').locator('input');
            await field.fill(member.country);
            await client.getByRole('button', { name: 'Submit assessment', exact: true }).click();
            await expect(client.getByText(/Your form has been sent to your licensed adviser/)).toBeVisible();
            assert.equal((await client.request.get(origin + '/portal/lead/vif?case=' + member.id)).status(), 403);
            await client.getByRole('link', { name: 'Back to Forms', exact: true }).click();
            await expect(client.getByRole('heading', { name: title, exact: true })).toBeVisible();
        }
        await expect(client.getByText('Submitted', { exact: true })).toHaveCount(group.size);
        await client.screenshot({ path: 'proof/family-' + group.size + '-client-forms.png' });

        for (const member of group.cases.slice(0, -1)) {
            step = group.size + ' applicants: staff documents for ' + member.name;
            const profilePath = '/portal/immigration/cases/' + member.id + '/profile?tab=documents';
            const response = await staff.goto(origin + profilePath);
            assert.equal(response.status(), 200);
            await expect(staff.getByRole('heading', { name: 'Document checklist' })).toBeVisible();
            const props = JSON.parse(await staff.locator('#app').getAttribute('data-page')).props;
            assert.equal(String(props.lead.id), String(member.id));
            assert.ok(props.vif?.id, 'Staff case response is missing a VIF preview');
            await staff.getByText('Immigration Team', { exact: true }).click();
            await expect(staff.getByRole('button', { name: 'Preview VIF', exact: true })).toBeVisible();
            const preview = await staff.request.get(new URL(props.vif.preview_url, origin).href);
            assert.equal(preview.status(), 200);
            assert.ok((await preview.text()).includes(member.country), 'Staff VIF preview has the wrong applicant answer');
            const document = staff.getByText(member.name + ' VIF.pdf', { exact: true });
            await expect(document).toBeVisible();
            await document.scrollIntoViewIfNeeded();
            for (const other of group.cases.filter(item => item.id !== member.id)) {
                await expect(staff.getByText(other.name + ' VIF.pdf', { exact: true })).toHaveCount(0);
            }
            await staff.screenshot({ path: 'proof/family-' + group.size + '-staff-' + member.name.split(' ')[0].toLowerCase() + '.png' });
            await staff.getByTitle('View & comment').click();
            const frame = staff.locator('iframe[title="' + member.name + ' VIF.pdf"]');
            const pdf = await staff.request.get(new URL(await frame.getAttribute('src'), origin).href);
            assert.equal(pdf.status(), 200);
            assert.equal((await pdf.body()).subarray(0, 4).toString(), '%PDF');
        }
        console.log('PASS: family of ' + group.size + ' approved and submitted all case-specific VIFs. Unapproved case denied.');
        await client.close();
    }
    step = 'exact case, draft and generated PDF reconciliation';
    assert.deepEqual(fixture('check'), { verified: true });
} catch (error) {
    console.error('Staging check failed in ' + step + ': ' + error.name);
    console.error(error.message.split('\n')[0]);
    console.error(String(error.message).split('\n').filter(line => /Expected:|Received:|Locator:|strict mode/.test(line)).slice(0,6).join('\n'));
    process.exitCode = 1;
} finally {
    await browser?.close();
    try {
        fixture('cleanup');
    } catch {
        console.error('Staging QA cleanup failed.');
        process.exitCode = 1;
    }
}
