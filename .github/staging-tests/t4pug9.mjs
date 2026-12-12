import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const f = JSON.parse(await readFile(process.argv[2], 'utf8'));
assert.equal(f.origin, 'https://staging.epathways.co.nz');
const browser = await chromium.launch();
let step = 'Education sign-in';

try {
    const page = await browser.newPage({ viewport: { width: 1740, height: 1300 }, timezoneId: 'Asia/Manila' });
    page.setDefaultTimeout(16000);
    const browserErrors = [];
    page.on('pageerror', error => browserErrors.push(error.name));
    page.on('request', request => {
        if (request.method() === 'POST') {
            const path = new URL(request.url()).pathname;
            if (path.includes('/students/' + f.id + '/') || path.includes('/leads/' + f.id + '/')) {
                console.log('Submitted ' + path.replace(String(f.id), '<synthetic>'));
            }
        }
    });
    page.on('response', response => {
        if (response.url().startsWith(f.origin + '/') && response.status() >= 500) {
            browserErrors.push('HTTP ' + response.status());
        }
    });
    const capture = name => page.screenshot({ path: 'proof/' + name + '.png', animations: 'disabled' });
    const post = async (path, change) => {
        const [response] = await Promise.all([
            page.waitForResponse(r => r.request().method() === 'POST' && new URL(r.url()).pathname === path, { timeout: 30000 }),
            change(),
        ]);
        assert.ok(response.status() < 400, 'POST failed: ' + response.status());
    };
    await page.goto(f.origin + '/login');
    await page.locator('#email').fill(f.email);
    await page.locator('#password').fill(f.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(f.origin + '/portal/education/**');

    const list = f.origin + '/portal/education/students';
    const studentPath = '/portal/education/students/' + f.id;
    const profilePath = '/portal/education/leads/' + f.id;
    const edit = page.getByRole('button', { name: 'Edit study details', exact: true });
    const expand = async () => {
        await page.getByPlaceholder('Search name, school, intake…').fill(f.name);
        const row = page.getByRole('row').filter({ has: page.getByText(f.name, { exact: true }) });
        await expect(row).toHaveCount(1);
        await row.getByTitle('Expand details').click();
        await expect(edit).toBeVisible();
    };

    step = 'find and expand the synthetic student';
    await page.goto(list);
    await expand();
    await edit.click();

    step = 'edit study details, with two schools and independent intake dates';
    const search = page.getByPlaceholder(/Search or type a program|Add another program/);
    for (const title of f.titles) {
        await search.fill(title);
        await page.getByRole('button', { name: new RegExp(title) }).click();
    }
    const planned = ['2027-02-15', '2027-07-19'];
    for (const [index, title] of f.titles.entries()) {
        const school = page.getByLabel('School for ' + title, { exact: true });
        if (index === 1) {
            await school.selectOption({ label: f.schools[0] });
            await expect(school).toHaveValue(f.schools[0]);
        }
        await school.selectOption({ label: f.schools[index] });
        await page.getByLabel('Planned intake for ' + title, { exact: true }).fill(planned[index]);
    }
    await page.getByLabel('PTE / IELTS', { exact: true }).selectOption('IELTS');
    await page.getByLabel('Test status', { exact: true }).selectOption('taken');
    await page.getByLabel('Overall score', { exact: true }).fill('6.5');
    await page.getByLabel('Actual course start date', { exact: true }).fill('2027-02-16');
    await expect(page.getByRole('button', { name: 'Save changes', exact: true })).toBeInViewport();
    await page.getByText('Overall score', { exact: true }).click();
    await capture('01-study-details-editable-full-screen');
    await post(studentPath + '/study-details', () => page.getByRole('button', { name: 'Save changes', exact: true }).click());
    await expect(page.getByRole('button', { name: 'Save changes', exact: true })).toHaveCount(0);
    await expect(page.getByText('IELTS · 6.5', { exact: true })).toBeVisible();

    step = 'reopen saved study details';
    await page.reload();
    await expand();
    await edit.click();
    for (const [index, title] of f.titles.entries()) {
        await expect(page.getByLabel('School for ' + title, { exact: true })).toHaveValue(f.schools[index]);
        await expect(page.getByLabel('Planned intake for ' + title, { exact: true })).toHaveValue(planned[index]);
    }
    await expect(page.getByLabel('Actual course start date', { exact: true })).toHaveValue('2027-02-16');
    await expect(page.getByLabel('Overall score', { exact: true })).toHaveValue('6.5');
    await page.getByRole('button', { name: 'Cancel', exact: true }).click();

    step = 'edit Payment, COOP, OOP and Google Drive from the row';
    for (const [label, value] of [['Payment', 'NZD 250'], ['COOP', 'Yes'], ['OOP', 'Pending'], ['GDrive link', f.drive]]) {
        const pencil = page.getByRole('button', { name: 'Edit ' + label, exact: true });
        await pencil.locator('..').hover();
        await pencil.click();
        const field = page.getByLabel(label, { exact: true });
        await field.fill(value);
        if (label === 'Payment') await capture('02-payment-inline-edit');
        await post(studentPath + '/dashboard-field', () => page.getByRole('button', { name: 'Save', exact: true }).click());
        await expect(field).toHaveCount(0);
        await expect(pencil).toBeVisible();
    }

    step = 'append and reload two separate comments';
    for (const [index, comment] of f.comments.entries()) {
        step = 'save comment ' + (index + 1);
        const input = page.getByLabel('Add a comment', { exact: true });
        const button = page.getByRole('button', { name: 'Add comment', exact: true });
        await input.fill(comment);
        await expect(button).toBeEnabled();
        await post(profilePath + '/notes', () => button.click());
        await expect(page.getByRole('region', { name: 'Student comments' }).getByRole('listitem').getByText(comment, { exact: true })).toBeVisible();
        await expect(input).toHaveValue('');
        await expect(input).toBeEnabled();
    }
    await page.reload();
    await expand();
    await page.getByRole('button', { name: 'Show comments', exact: true }).click();
    for (const comment of [...f.comments, f.legacy]) {
        await expect(page.getByText(comment, { exact: true })).toBeVisible();
    }

    step = 'capture full Students view';
    await expect(page.getByText(f.schools.join(' · '), { exact: true })).toBeVisible();
    const documents = page.getByRole('link', { name: 'Manage documents', exact: true });
    await edit.scrollIntoViewIfNeeded();
    await expect(edit).toBeInViewport();
    await expect(documents).toBeInViewport();
    await expect(page.getByRole('button', { name: 'Add comment', exact: true })).toBeInViewport();
    await page.setViewportSize({ width: 1740, height: 1680 });
    await capture('03-students-expanded-full-screen');
    await page.setViewportSize({ width: 1740, height: 1300 });


    step = 'open and edit the existing Documents checklist';
    await documents.click();
    await page.waitForURL(url => url.origin === f.origin && url.pathname === profilePath
        && url.searchParams.get('nav') === 'students' && url.searchParams.get('tab') === 'documents');
    const personalDocuments = page.getByRole('button', { name: /^Personal Documents\b/i });
    await personalDocuments.click();
    const passport = page.getByRole('row').filter({ has: page.getByText('Valid Passport (Original & Copy)', { exact: true }) });
    const status = passport.getByRole('combobox');
    await expect(status).toBeVisible();
    await post('/admin/leads/' + f.id + '/documents/checklist', () => status.selectOption('under_review'));
    await page.reload();
    await personalDocuments.click();
    await expect(status).toHaveValue('under_review');
    await passport.scrollIntoViewIfNeeded();
    await capture('04-documents-checklist-editable');

    step = 'verify shared fields and both comments on the profile';
    await page.goto(f.origin + profilePath + '?nav=students');
    const tracking = page.getByRole('region', { name: 'Student tracking details', exact: true });
    for (const value of ['NZD 250', 'IELTS · 6.5', '2027-02-16', ...planned, f.legacy]) {
        await expect(tracking.getByText(value, { exact: !planned.includes(value) })).toBeVisible();
    }
    await expect(tracking.getByRole('link', { name: 'Open GDrive' })).toHaveAttribute('href', f.drive);
    for (const comment of f.comments) await expect(page.getByText(comment, { exact: true }).first()).toBeVisible();
    await tracking.scrollIntoViewIfNeeded();
    await capture('05-shared-student-profile');

    step = 'check for application errors';
    assert.deepEqual(browserErrors, []);
    console.log('PASS: staged Education student edit, round-trip save, checklist status, comments, profile data, and browser error check.');
} catch (error) {
    const message = error.message.split('\n').slice(0, 13).join('\n');
    console.error('Staging browser failed at ' + step + '\n' + message);
    process.exitCode = 1;
} finally {
    await browser.close();
}
