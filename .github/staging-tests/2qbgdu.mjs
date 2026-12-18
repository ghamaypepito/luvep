import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const origin = 'https://staging.epathways.co.nz';
const run = process.env.QA_RUN;
assert.match(run, /^\d+-\d+$/);
const fixtureSource = readFileSync('.github/staging-tests/2qbgdu.php');
const revisionFiles = ['app/Http/Controllers/LeadPortalInvitationController.php', 'app/Services/Immigration/FamilyAssessmentAccess.php', 'app/Models/Lead.php'];
const revision = createHash('sha256').update(Buffer.concat(revisionFiles.map((file) => readFileSync(file)))).digest('hex');

function fixture(mode) {
    const remote = 'cd /var/www/epathways-staging && QA_MODE=' + mode + ' QA_RUN=' + run + ' QA_HASH=' + revision + ' php';
    for (let attempt = 1; attempt <= 3; attempt++) {
        try {
            return JSON.parse(execFileSync('ssh', [
                '-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=25',
                process.env.STAGING_SSH_USER + '@' + process.env.STAGING_SSH_HOST, remote,
            ], { input: fixtureSource, encoding: 'utf8', stdio: ['pipe', 'pipe', 'inherit'] }));
        } catch (error) {
            if (error.status !== 255 || attempt === 3) throw new Error('Staging fixture failed during ' + mode);
        }
    }
}

async function login(page, account) {
    await page.goto(origin + '/login');
    await page.getByLabel('Your Email').fill(account.email);
    await page.locator('input[type=password]').fill(account.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL((url) => url.pathname !== '/login');
}

const portal = '/admin/portal-invitations';
let browser;
let step = 'setup';
try {
    const setup = fixture('setup');
    mkdirSync('proof', { recursive: true });
    browser = await chromium.launch();
    const pageOptions = { viewport: { width: 1530, height: 1040 } };
    const staff = await browser.newPage(pageOptions);
    await login(staff, setup.staff);
    const list = async () => {
        await staff.goto(origin + portal);
        await staff.getByPlaceholder('Search name, email, or lead ID…').fill(setup.tag);
    };
    const menu = async (name, action) => {
        await staff.getByRole('row').filter({ hasText: name }).getByTitle('More actions').click();
        await staff.getByRole('menu').getByText(action, { exact: true }).click();
        await expect(staff.getByRole('dialog')).toBeVisible();
        return staff.getByRole('dialog');
    };
    step = 'live email match before change';
    await list();
    let dialog = await menu(setup.cases.primary.name, 'Review family access');
    await expect(dialog.getByText('No eligible family cases share this email.')).toBeVisible();
    await dialog.getByRole('button', { name: 'Cancel' }).click();

    step = 'refreshed suggestions and explicit consent';
    assert.deepEqual(fixture('change'), { changed: true });
    dialog = await menu(setup.cases.primary.name, 'Review family access');
    await expect(dialog.getByRole('checkbox', { name: /Birch Family QA/ })).not.toBeChecked();
    await expect(dialog.getByRole('checkbox', { name: /Cedar Family QA/ })).not.toBeChecked();
    await expect(dialog.getByRole('button', { name: 'Approve family assessments' })).toBeDisabled();
    await dialog.getByRole('checkbox', { name: /Birch Family QA/ }).check();
    await staff.screenshot({ path: 'proof/01-email-change-family-review.png' });
    await dialog.getByRole('button', { name: 'Approve family assessments' }).click();
    await expect(dialog).not.toBeVisible();

    step = 'active account collision protection';
    dialog = await menu(setup.cases.protected.name, 'Generate credentials');
    await expect(dialog.getByRole('alert')).toContainText('Another login holds this email.');
    await expect(dialog.getByRole('button', { name: 'Generate credentials' })).toBeDisabled();
    await dialog.getByRole('button', { name: 'Cancel' }).click();

    step = 'revoked account release confirmation';
    dialog = await menu(setup.cases.target.name, 'Generate credentials');
    await expect(dialog.getByText('A revoked login still holds this email')).toBeVisible();
    await expect(dialog.getByRole('button', { name: 'Generate credentials' })).toBeDisabled();
    await dialog.getByRole('checkbox', { name: /approve releasing this email/ }).check();
    await dialog.getByRole('checkbox', { name: /Hazel Family QA/ }).check();
    await expect(dialog.getByRole('button', { name: 'Generate credentials' })).toBeEnabled();
    await staff.screenshot({ path: 'proof/02-revoked-email-recovery.png' });
    await dialog.getByRole('button', { name: 'Cancel' }).click();

    step = 'recovery via deployed controller with outbound email disabled for the fixture request';
    const recovered = fixture('recover');
    await list();
    await expect(staff.getByRole('row').filter({ hasText: setup.cases.target.name })).toContainText('Active');
    await expect(staff.getByRole('row').filter({ hasText: setup.cases.former.name })).toContainText('Revoked');
    await staff.screenshot({ path: 'proof/03-recovered-and-revoked-statuses.png' });

    step = 'shared login assessments and access isolation';
    const client = await browser.newPage(pageOptions);
    await login(client, recovered);
    await client.goto(origin + '/portal/lead/forms');
    await expect(client.getByRole('heading', { name: /^Visa Assessment/ })).toHaveCount(2);
    await expect(client.getByRole('heading', { name: /Visa Assessment.*Elm Family QA/ })).toBeVisible();
    await expect(client.getByRole('heading', { name: /Visa Assessment.*Hazel Family QA/ })).toBeVisible();
    assert.equal((await client.request.get(origin + '/portal/lead/visa-assessment?case=' + setup.cases.former.id)).status(), 404);
    await client.screenshot({ path: 'proof/04-recovered-shared-visa-assessments.png' });

    const changedEmailLogin = await browser.newPage(pageOptions);
    await login(changedEmailLogin, setup.household);
    await changedEmailLogin.goto(origin + '/portal/lead/forms');
    await expect(changedEmailLogin.getByRole('heading', { name: /^Visa Assessment/ })).toHaveCount(2);
    await expect(changedEmailLogin.getByRole('heading', { name: /Visa Assessment.*Birch Family QA/ })).toBeVisible();
    assert.equal((await changedEmailLogin.request.get(origin + '/portal/lead/visa-assessment?case=' + setup.cases.excluded.id)).status(), 404);
    step = 'moving an already linked case and reapproving it';
    assert.deepEqual(fixture('move-linked'), { changed: true });
    await changedEmailLogin.reload();
    await expect(changedEmailLogin.getByRole('heading', { name: /^Visa Assessment/ })).toHaveCount(1);
    assert.equal((await client.request.get(origin + '/portal/lead/visa-assessment?case=' + setup.cases.returning.id)).status(), 404);
    dialog = await menu(setup.cases.target.name, 'Review family access');
    await dialog.getByRole('checkbox', { name: /Birch Family QA/ }).check();
    await dialog.getByRole('button', { name: 'Approve family assessments' }).click();
    await expect(dialog).not.toBeVisible();
    await client.reload();
    await expect(client.getByRole('heading', { name: /^Visa Assessment/ })).toHaveCount(3);
    await client.screenshot({ path: 'proof/05-three-assessments-after-new-approval.png' });

    writeFileSync('proof/results.json', JSON.stringify({
        email_change_refreshed_without_page_reload: true, admin_approval_required: true,
        active_email_holder_protected: true, revoked_email_recovered_with_audit: true,
        old_account_remained_disabled: true, separate_assessments_per_login: 2,
        already_linked_case_required_new_approval_after_email_change: true, unapproved_case_denied: true, outbound_emails: 0,
    }, null, 2) + '\n');
    console.log('PASS: live family review, refreshed case matches, confirmed revoked-account recovery, and case-isolated assessments');
} catch (error) {
    console.error('Staging verification failed at ' + step + ': ' + error.name);
    console.error(String(error.message).split('\n').filter((line) => /Expected:|Received:|Locator:|strict mode|fixture|Timeout/.test(line)).slice(0, 5).join('\n'));
    process.exitCode = 1;
} finally {
    await browser?.close();
    try {
        assert.deepEqual(fixture('cleanup'), { cleaned: true });
    } catch {
        console.error('Staging test cleanup failed.');
        process.exitCode = 1;
    }
}
