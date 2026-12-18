import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const origin = 'https://staging.epathways.co.nz';
const run = process.env.QA_RUN;
assert.match(run, /^\d+-\d+$/);
const source = readFileSync('.github/staging-tests/nzwdlf.php');
const files = ['resources/js/components/layout/AdminLayout.jsx', 'resources/js/components/layout/DashboardLayout.jsx'];
const hash = createHash('sha256').update(Buffer.concat(files.map(file => readFileSync(file)))).digest('hex');
const expected = [
    ['Dashboard','/admin/dashboard'], ['Media Drive','/admin/media-drive'], ['Document Queue','/admin/document-queue'], ['Leads'],
    ['Verification'], ['Offers of Place','/admin/offers-of-place'], ['Programs','/admin/programs'], ['Schools','/admin/schools'],
    ['System Tickets','/admin/system-tickets'], ['Portal Invitations','/admin/portal-invitations'], ['Immigration'], ['Portals'],
    ['User Management','/admin/users'], ['Email'], ['Affiliate Partners','/admin/agents'], ['Events','/admin/events'],
    ['Bookings','/admin/booking'], ['Availability','/admin/availability'], ['Social'], ['User Reviews','/admin/user-reviews'],
    ['Video Testimonials','/admin/video-testimonials'], ['Promotions','/admin/promos'], ['Facebook Live','/admin/facebook-live'],
    ['Visa Approved','/admin/visa-approvals'], ['Daily Time Record','/admin/dtr'], ['All Tasks','/admin/tasks'],
    ['My Task Calendar','/admin/my-task-calendar'], ['HR Portal','/portal/hr/dashboard'],
];
const expectedSubmenus = {
    Leads: [['List of Leads','/admin/leads'], ['Proposal & Agreements','/admin/leads/proposals-agreements']],
    Verification: [['Proposal','/program-verification'], ['Consultancy Agreement','/consultancy-verification']],
    Immigration: [['Dashboard','/portal/immigration/dashboard']],
    Portals: [
        ['Sales Portal','/portal/sales/dashboard'], ['Education Portal','/portal/education/dashboard'],
        ['English Portal','/portal/english/dashboard'], ['Immigration Portal','/portal/immigration/dashboard'],
        ['Immigration Adviser Portal','/portal/immigration-adviser/dashboard'], ['Accommodation Portal','/portal/accommodation/dashboard'],
        ['Finance Portal','/portal/finance/dashboard'], ['Affiliate Partner Portal','/portal/agent/dashboard'], ['Client Portal','/portal/lead/dashboard'],
    ],
    Email: [['Templates','/admin/message-templates'], ['Automation','/admin/email-automation'], ['Compose','/admin/email/compose'],
        ['Bulk Mail','/admin/email/bulk'], ['SMS','/admin/email/sms'], ['Replies','/admin/email/replies']],
    Social: [['Compose','/social/compose'], ['Content Calendar','/admin/content-calendar'], ['Scheduled','/social/scheduled'],
        ['Inbox','/social/inbox'], ['Ads','/social/ads'], ['Performance','/social/performance'], ['Accounts','/social/accounts']],
};
function fixture(mode) {
    const command = 'cd /var/www/epathways-staging && QA_MODE=' + mode + ' QA_RUN=' + run + ' QA_HASH=' + hash + ' php';
    for (let attempt = 1; attempt <= 3; attempt++) {
        try {
            return JSON.parse(execFileSync('ssh', [
                '-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=25',
                process.env.STAGING_SSH_USER + '@' + process.env.STAGING_SSH_HOST, command,
            ], { input: source, encoding: 'utf8', stdio: ['pipe', 'pipe', 'inherit'] }));
        } catch (error) {
            if (error.status !== 255 || attempt === 3) throw new Error('Sidebar fixture failed in ' + mode);
        }
    }
}
async function login(page, account) {
    await page.goto(origin + '/login');
    await page.getByLabel('Your Email').fill(account.email);
    await page.locator('input[type=password]').fill(account.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');
}
function readRows(list) {
    return list.evaluate((element) => [...element.children].map((row) => {
        const control = row.matches('a') ? row : row.querySelector(':scope > button');
        return control ? [
            control.querySelector('span.flex-1').textContent.trim(),
            ...(control.matches('a') ? [control.getAttribute('href')] : []),
        ] : [];
    }));
}

function requestedRows(rows) {
    return rows.filter(([label]) => expected.some(([name]) => label === name));
}

async function enableHrForThisBrowser(page) {
    await page.route('**/admin/dashboard', async (route) => {
        const response = await route.fetch();
        const body = await response.text();
        const replacement = body.replace(/data-page="([^"]*)"/, (_, original) => {
            const payload = JSON.parse(original.replace(/&quot;/g, '"').replace(/&#039;|&#39;/g, "'")
                .replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&'));
            payload.props.hr = { enabled: true, employee: { id: 1, name: 'Staging Sidebar QA' }, permissions: {} };
            const encoded = JSON.stringify(payload).replace(/&/g, '&amp;').replace(/"/g, '&quot;')
                .replace(/</g, '&lt;').replace(/>/g, '&gt;');
            return 'data-page="' + encoded + '"';
        });
        assert.notEqual(replacement, body, 'Inertia page props were unavailable for the HR visibility check.');
        await route.fulfill({ response, body: replacement });
    }, { times: 1 });
    await page.reload();
}

let browser;
let status = 'setup';
try {
    const setup = fixture('setup');
    assert.equal(setup.origin, origin);
    mkdirSync('proof', { recursive: true });
    browser = await chromium.launch();
    const view = { viewport: { width: 1500, height: 1560 } };
    for (const role of ['admin', 'super_admin']) {
        status = role + ' sidebar order and links';
        const context = await browser.newContext(view);
        const page = await context.newPage();
        await login(page, setup.accounts[role]);
        await page.goto(origin + '/admin/dashboard');
        const sidebar = page.locator('aside.md-workspace-sidebar');
        const list = sidebar.locator('.scrollbar-hide');
        await list.waitFor({ state: 'visible', timeout: 15000 });
        await sidebar.screenshot({ path: 'proof/' + role + '-sidebar.png' });
        const rows = await readRows(list);
        const visibleExpected = expected.filter(([label]) => setup.hr || label !== 'HR Portal');
        assert.deepEqual(requestedRows(rows), visibleExpected);
        status = role + ' external sidebar entries';
        await expect(sidebar.getByRole('button', { name: 'Settings', exact: true })
            .or(sidebar.getByRole('link', { name: 'Settings', exact: true }))).toBeVisible();
        await expect(sidebar.locator('a[href="/admin/activity-logs"]')).toHaveCount(1);
        await expect(sidebar.getByRole('link', { name: 'Help Center', exact: true })).toHaveAttribute('href','/help-center');
        await expect(sidebar.getByRole('button', { name: 'Log out', exact: true })).toBeVisible();
        if (role === 'super_admin') {
            assert.deepEqual(rows[0], ['Super Dashboard','/admin/super-dashboard']);
        } else {
            await expect(sidebar.getByRole('link', { name: 'Super Dashboard', exact: true })).toHaveCount(0);
        }
        status = role + ' submenu actions';
        for (const [label, submenus] of Object.entries(expectedSubmenus)) {
            const toggle = sidebar.getByRole('button', { name: label, exact: true });
            await toggle.click();
            await expect(toggle.locator('..').locator(':scope > div').first()).toHaveClass(/grid-rows-\[1fr\]/);
            const children = await toggle.locator('..').getByRole('link').evaluateAll(nodes => nodes.map(node =>
                [node.querySelector('span.flex-1').textContent.trim(), node.getAttribute('href')]));
            assert.deepEqual(children, submenus);
        }
        if (!setup.hr) {
            status = role + ' sidebar order with HR visibility enabled in the browser fixture';
            await enableHrForThisBrowser(page);
            await expect(list.getByRole('link', { name: 'HR Portal', exact: true })).toHaveAttribute('href', '/portal/hr/dashboard');
            assert.deepEqual(requestedRows(await readRows(list)), expected);
            await sidebar.screenshot({ path: 'proof/' + role + '-sidebar-with-hr-fixture.png' });
        }

        if (role === 'admin') {
            status = 'module screenshots';
            mkdirSync('proof/modules', { recursive: true });
            const reports = new Array(expected.length);
            const links = Object.fromEntries(Object.entries(expectedSubmenus).map(([name, entries]) => [name, entries[0][1]]));
            for (const [index, [name, href]] of expected.entries()) {
                if (href || (name === 'HR Portal' && !setup.hr)) continue;
                const toggle = sidebar.getByRole('button', { name, exact: true });
                if (!await toggle.locator('..').locator(':scope > div').first().evaluate(node => node.className.includes('grid-rows-[1fr]'))) {
                    await toggle.click();
                }
                const file = String(index + 1).padStart(2, '0') + '-' + name.toLowerCase().replaceAll(' ', '-');
                await sidebar.screenshot({ path: 'proof/modules/' + file + '-menu.png' });
            }
            const workers = Array.from({ length: 3 }, (_, offset) => (async () => {
                const viewPage = await page.context().newPage();
                try {
                    for (let index = offset; index < expected.length; index += 3) {
                        const [name, href] = expected[index];
                        const route = href || links[name];
                        const file = String(index + 1).padStart(2, '0') + '-' + name.toLowerCase().replaceAll(' ', '-');
                        if (name === 'HR Portal' && !setup.hr) {
                            reports[index] = { module: name, route, outcome: 'HR is disabled on staging. See the HR visibility fixture screenshot.' };
                            continue;
                        }
                        try {
                            const response = await viewPage.goto(origin + route, { waitUntil: 'domcontentloaded', timeout: 30000 });
                            const heading = viewPage.locator('h1:visible').first();
                            await heading.waitFor({ state: 'visible', timeout: 12000 }).catch(() => {});
                            const finalRoute = new URL(viewPage.url()).pathname;
                            const pageTitle = await heading.innerText({ timeout: 2000 }).catch(() => '');
                            const masks = viewPage.locator('tbody, input, textarea, [contenteditable="true"], [data-private]');
                            await viewPage.screenshot({ path: 'proof/modules/' + file + '.png', mask: [masks], maskColor: '#e2e8f0', timeout: 15000 });
                            reports[index] = { module: name, route, status: response?.status(), finalRoute, pageTitle, file: file + '.png' };
                        } catch (error) {
                            reports[index] = { module: name, route, outcome: 'Screenshot unavailable: ' + error.name };
                        }
                    }
                } finally {
                    await viewPage.close();
                }
            })());
            await Promise.all(workers);
            writeFileSync('proof/modules/results.json', JSON.stringify(reports, null, 2) + '\n');
            console.log('MODULE_PROOF ' + JSON.stringify(reports));
        }
        await context.close();
    }

    status = 'existing non-admin access restrictions';
    const education = await browser.newPage(view);
    await login(education, setup.accounts.education);
    await education.goto(origin + '/portal/education/dashboard');
    const educationSidebar = education.locator('aside.md-workspace-sidebar');
    await expect(educationSidebar.getByRole('link', { name: 'Media Drive', exact: true })).toHaveAttribute('href','/portal/education/media-drive');
    await expect(educationSidebar.getByRole('link', { name: 'Affiliate Partners', exact: true })).toHaveCount(0);
    const restricted = await education.request.get(origin + '/admin/agents', { maxRedirects: 0 });
    assert.ok([302, 303, 403].includes(restricted.status()), 'Unexpected access to Admin Affiliate Partners.');
    writeFileSync('proof/results.json', JSON.stringify({
        verified_roles: ['admin','super_admin'], ordered_entries: 28,
        visible_in_normal_staging_session: setup.hr ? 28 : 27, hr_visibility_fixture_used: !setup.hr,
        submenus_verified_per_role: Object.keys(expectedSubmenus).length, direct_destinations_verified: true,
        settings_help_and_logout_preserved: true, other_portal_access_unchanged: true,
    }, null, 2) + '\n');
    console.log('PASS: Admin and Super Admin sidebar order, existing destinations and six submenus. Education access unchanged.');
} catch (error) {
    console.error('Sidebar verification failed at ' + status + ': ' + error.name);
    console.error(String(error.message).split('\n').slice(0, 25).join('\n'));
    process.exitCode = 1;
} finally {
    await browser?.close();
    try {
        assert.deepEqual(fixture('cleanup'), { cleaned: true });
    } catch {
        console.error('Sidebar fixture cleanup did not complete.');
        process.exitCode = 1;
    }
}
