import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const data = JSON.parse(readFileSync(process.argv[2], 'utf8'));
assert.equal(data.origin, 'https://luvep.com');
const browser = await chromium.launch();
const base = '/portal/immigration/employers';
const profile = base + '/' + data.ids[0];
const originalName = 'QA Aroha Produce Ltd';

try {
    const page = await browser.newPage({ baseURL: data.origin, viewport: { width: 1440, height: 1180 }, acceptDownloads: true });
    page.setDefaultTimeout(15000);
    page.on('dialog', dialog => dialog.message() === 'Archive QA Harbour Hospitality Ltd?' ? dialog.accept() : dialog.dismiss());
    await page.goto('/login');
    await page.locator('#email').fill(data.staffEmail);
    await page.locator('#password').fill(data.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');

    const tab = label => page.getByRole('navigation', { name: 'Employer profile sections' }).getByRole('link', { name: label, exact: true });
    const nameLink = label => page.getByRole('link', { name: label, exact: true });
    const directory = page.getByRole('region', { name: 'Employer directory' });
    const search = page.getByRole('searchbox', { name: 'Search employer name or identifier' });
    const scopedDirectory = base + '?search=' + data.key;
    const records = () => directory.locator('tbody tr');
    const waitForSave = async (path, method, action) => {
        const [response] = await Promise.all([
            page.waitForResponse(response => new URL(response.url()).pathname === path && response.request().method() === method),
            action(),
        ]);
        assert.ok([302, 303].includes(response.status()));
    };
    await page.goto(scopedDirectory);
    await expect(records()).toHaveCount(3);
    await expect(directory.getByRole('button', { name: 'Active employers 3' })).toBeVisible();
    await expect(directory.getByRole('button', { name: 'Archived employers 1' })).toBeVisible();
    await page.screenshot({ path: 'proof/01-employer-directory.png' });

    await directory.getByRole('combobox', { name: 'Stage', exact: true }).selectOption('approved_job_check');
    await expect(records()).toHaveCount(2);
    await directory.getByRole('combobox', { name: 'Priority', exact: true }).selectOption('high');
    await expect(records()).toHaveCount(1);
    await directory.getByRole('combobox', { name: 'Assigned staff', exact: true }).selectOption('mine');
    await expect(directory.getByRole('button', { name: 'Archived employers 0' })).toBeVisible();
    await expect(nameLink(originalName)).toBeVisible();
    await directory.screenshot({ path: 'proof/02-combined-filters.png' });
    await directory.getByRole('combobox', { name: 'Assigned staff', exact: true }).selectOption('');
    await directory.getByRole('button', { name: 'Archived employers 1' }).click();
    await expect(nameLink('QA Westhaven Services Ltd')).toBeVisible();
    await expect(records()).toHaveCount(1);
    await directory.getByRole('button', { name: 'Clear filters', exact: true }).click();
    await expect(search).toHaveValue('');
    await expect(directory.getByRole('combobox', { name: 'Stage', exact: true })).toHaveValue('');
    await expect(directory.getByRole('combobox', { name: 'Priority', exact: true })).toHaveValue('');
    await expect(directory.getByRole('combobox', { name: 'Assigned staff', exact: true })).toHaveValue('');

    await page.goto(scopedDirectory);
    await search.fill('QA Orchard ' + data.key);
    await page.getByRole('button', { name: 'Search', exact: true }).click();
    await expect(records()).toHaveCount(1);
    await expect(nameLink(originalName)).toBeVisible();
    await page.goto(scopedDirectory);
    await directory.getByRole('button', { name: 'Employer', exact: true }).click();
    await expect(records().first()).toContainText('QA Southern Freight Ltd');
    await nameLink(originalName).click();
    await expect(tab('Overview')).toHaveAttribute('aria-current', 'page');
    await expect(page.getByRole('heading', { name: originalName, exact: true })).toBeVisible();
    await page.locator('main').filter({ has: page.getByRole('navigation', { name: 'Employer profile sections' }) }).last()
        .screenshot({ path: 'proof/03-employer-profile.png' });

    await tab('Company Details').click();
    await expect(page.locator('p').filter({ hasText: /^Pack and distribute fresh produce\.$/ })).toBeVisible();
    await page.getByRole('link', { name: 'Edit employer', exact: true }).click();
    await page.getByLabel('Trading name', { exact: true }).fill('Aroha Produce Trading');
    await waitForSave('/portal/immigration/employer-job-checks/employers/' + data.ids[0], 'PATCH',
        () => page.getByRole('button', { name: 'Save employer', exact: true }).click());
    await expect(page.getByText('Aroha Produce Trading', { exact: true }).first()).toBeVisible();
    await tab('Contacts').click();
    await expect(page.getByText('QA Employer Contact', { exact: true })).toBeVisible();
    await waitForSave(profile + '/request-access', 'POST',
        () => page.getByRole('button', { name: 'Request portal access', exact: true }).click());
    await expect(page.getByText('Portal access requested', { exact: true }).first()).toBeVisible();
    await tab('Documents').click();
    await expect(page.getByText('No documents uploaded.', { exact: true })).toBeVisible();
    await page.locator('input[type=file]').setInputFiles({
        name: 'QA accreditation.pdf', mimeType: 'application/pdf',
        buffer: Buffer.from('%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n'),
    });
    await waitForSave(profile + '/documents', 'POST',
        () => page.getByRole('button', { name: 'Upload document', exact: true }).click());
    const download = page.getByRole('link', { name: 'Download QA accreditation.pdf', exact: true });
    await expect(download).toBeVisible();
    const response = await page.request.get(await download.getAttribute('href'));
    assert.equal(response.status(), 200);
    assert.match(response.headers()['content-disposition'], /attachment/);
    await nameLink('File history').click();
    await expect(download).toBeVisible();
    await page.getByRole('heading', { name: 'File history', exact: true }).locator('..').locator('..')
        .screenshot({ path: 'proof/04-employer-documents.png' });

    await tab('Job Checks').click();
    await expect(nameLink('Orchard Supervisor')).toHaveAttribute('href', base + '/job-checks/' + data.jobId);
    await nameLink('Orchard Supervisor').click();
    await expect(page).toHaveURL(new RegExp('/job-checks/' + data.jobId + '$'));
    await page.goto(profile + '?tab=activity');
    await expect(page.getByText('Synthetic QA record. Accreditation confirmed with the employer.', { exact: true })).toBeVisible();
    await expect(page.getByText('Accreditation document added', { exact: true })).toBeVisible();
    await expect(page.getByText('Employer details updated', { exact: true })).toBeVisible();
    await page.locator('main').filter({ has: page.getByRole('navigation', { name: 'Employer profile sections' }) }).last()
        .screenshot({ path: 'proof/05-notes-and-activity.png' });
    await page.goto(base + '/' + data.ids[1] + '?tab=job-checks');
    await expect(page.getByText('No Job Checks to display.', { exact: true })).toBeVisible();

    await page.goto(scopedDirectory);
    await page.context().grantPermissions(['clipboard-read', 'clipboard-write']);
    await directory.getByRole('button', { name: 'Actions for QA Aroha Produce Ltd', exact: true }).click();
    await page.getByRole('menu').getByRole('button', { name: 'Copy tracking link' }).click();
    await expect.poll(() => page.evaluate(() => navigator.clipboard.readText()))
        .toBe(data.origin + '/portal/employer/track/' + data.ids[0]);
    await directory.getByRole('button', { name: 'Actions for QA Harbour Hospitality Ltd', exact: true }).click();
    await page.getByRole('menu').getByRole('button', { name: 'Claim / assign' }).click();
    await page.getByRole('dialog').getByRole('combobox').selectOption(String(data.staffId));
    await waitForSave(base + '/' + data.ids[1] + '/referral', 'PATCH',
        () => page.getByRole('button', { name: 'Save referral', exact: true }).click());
    await expect(records().filter({ hasText: 'QA Harbour Hospitality Ltd' })).toContainText('Employer QA Administrator');
    await directory.getByRole('button', { name: 'Actions for QA Harbour Hospitality Ltd', exact: true }).click();
    await waitForSave(base + '/' + data.ids[1] + '/archive', 'PATCH',
        () => page.getByRole('menu').getByRole('button', { name: 'Archive employer' }).click());
    await expect(nameLink('QA Harbour Hospitality Ltd')).toHaveCount(0);
    await directory.getByRole('button', { name: 'Archived employers 2' }).click();
    await directory.getByRole('button', { name: 'Actions for QA Harbour Hospitality Ltd', exact: true }).click();
    await waitForSave(base + '/' + data.ids[1] + '/archive', 'PATCH',
        () => page.getByRole('menu').getByRole('button', { name: 'Restore employer' }).click());
    await expect(nameLink('QA Harbour Hospitality Ltd')).toHaveCount(0);
    await directory.getByRole('button', { name: 'Active employers 3' }).click();
    await page.getByRole('button', { name: 'Add employer', exact: true }).click();
    await page.getByLabel('Legal company name', { exact: true }).fill('QA New Employer');
    await page.getByLabel('NZBN or INZ employer ID', { exact: true }).fill(data.key + '-added');
    await waitForSave('/portal/immigration/employer-job-checks/employers', 'POST',
        () => page.getByRole('button', { name: 'Add employer', exact: true }).click());
    await expect(nameLink('QA New Employer')).toBeVisible();
    console.log('Verified combined and cleared filters, status counts, sorting, employer tabs, and existing staff actions.');

    await page.setViewportSize({ width: 390, height: 900 });
    await page.goto(scopedDirectory);
    await expect(directory).toBeVisible();
    for (const panel of [directory, page.getByRole('region', { name: 'Employer stage distribution' }), page.getByRole('button', { name: /^High/ })]) {
        const box = await panel.boundingBox();
        assert.ok(box && box.x + box.width <= 390, 'The Employer directory panels and priority cards fit the viewport.');
    }
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth === window.innerWidth), 'The document must not scroll sideways.');
    await page.screenshot({ path: 'proof/06-mobile-directory-summary.png' });
    await directory.getByRole('combobox', { name: 'Stage', exact: true }).scrollIntoViewIfNeeded();
    await directory.getByRole('combobox', { name: 'Stage', exact: true }).selectOption('approved_job_check');
    await expect(records()).toHaveCount(2);
    await directory.getByRole('combobox', { name: 'Priority', exact: true }).selectOption('high');
    await expect(records()).toHaveCount(1);
    await expect(nameLink(originalName)).toBeVisible();
    await page.screenshot({ path: 'proof/06-mobile-directory.png' });
    await nameLink(originalName).click();
    await tab('Contacts').click();
    await expect(tab('Contacts')).toHaveAttribute('aria-current', 'page');
    await expect(page.getByRole('heading', { name: 'Contacts', exact: true })).toBeVisible();
    await page.screenshot({ path: 'proof/07-mobile-profile-header.png' });
    await tab('Contacts').scrollIntoViewIfNeeded();
    await page.getByRole('heading', { name: 'Contacts', exact: true }).scrollIntoViewIfNeeded();
    await page.screenshot({ path: 'proof/07-mobile-profile.png' });
    await nameLink('Edit contact details').click();
    await page.getByLabel('Employer contact', { exact: true }).fill('QA Contact Updated on Mobile');
    await waitForSave('/portal/immigration/employer-job-checks/employers/' + data.ids[0], 'PATCH',
        () => page.getByRole('button', { name: 'Save employer', exact: true }).click());
    await tab('Contacts').click();
    await expect(page.getByText('QA Contact Updated on Mobile', { exact: true })).toBeVisible();
    console.log('Verified mobile layout, combined filters, profile navigation, and saving contact details.');
} finally {
    await browser.close();
}
