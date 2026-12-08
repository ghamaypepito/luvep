import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const profile = fixture.origin + '/portal/education/leads/' + fixture.leadId + '?nav=students';
const browser = await chromium.launch();
let step = 'save a synthetic public draft four times';

try {
    const applicant = await browser.newPage();
    await applicant.goto(fixture.origin + '/student-interest');
    const token = await applicant.locator('meta[name="csrf-token"]').getAttribute('content');
    for (let attempt = 0; attempt < 4; attempt++) {
        const response = await applicant.request.post(fixture.origin + '/visa-interest/student/draft', {
            data: {
                first_name: 'Draft', family_name: 'Activity QA', email: fixture.studentEmail,
                school_name: 'Example School',
            },
            headers: { 'X-CSRF-TOKEN': token, Accept: 'application/json' },
        });
        assert.equal(response.status(), 200, 'Student draft save should succeed');
        assert.equal((await response.json()).draft_saved, true);
    }
    await applicant.close();
    console.log('Four repeated saves succeeded through the staging student draft endpoint.');

    step = 'sign in';
    const page = await browser.newPage({ viewport: { width: 1460, height: 960 }, timezoneId: 'Pacific/Auckland' });
    page.setDefaultTimeout(18000);
    await page.goto(fixture.origin + '/login');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(fixture.origin + '/portal/education/**');
    await page.goto(profile);
    await expect(page.getByRole('heading', { name: fixture.name, exact: true })).toBeVisible();

    const recent = page.getByRole('region', { name: 'Recent Activity' });
    await expect(recent).toBeVisible();
    const draft = recent.locator('li').filter({ hasText: 'Student visa draft saved' });
    const activity = await page.locator('[data-page]').getAttribute('data-page');
    const summaries = JSON.parse(activity).props.activity ?? [];
    console.log('Rendered feed entries: ' + await recent.locator('li').count()
        + '; server draft rows: ' + summaries.filter(row => row.title === 'Student visa draft saved').length
        + '; server legacy draft rows: ' + summaries.filter(row => row.title === 'student-interest').length);
    const screenshot = name => recent.screenshot({ path: 'proof/TKT-IVF5KB-' + name + '.png', animations: 'disabled' });
    step = 'confirm repeated saves display once';
    await expect(draft).toHaveCount(1);
    assert.equal(summaries.filter(row => row.kind === 'source.resubmit' && row.title === 'student-interest').length, 0,
        'Routine drafts must have no additional resubmit rows');

    step = 'post two regular internal notes';
    for (const note of fixture.notes) {
        await recent.getByRole('button', { name: 'Add note', exact: true }).click();
        await recent.getByRole('textbox', { name: 'Internal note' }).fill(note);
        await recent.getByRole('button', { name: 'Post', exact: true }).click();
        await expect(recent.getByText(note, { exact: true })).toBeVisible();
    }

    step = 'save an Education stage change and reload';
    const stage = page.getByTitle(/^(Change Education stage|Click to change stage)$/);
    await stage.click();
    await page.getByRole('option', { name: 'On Hold', exact: true }).click();
    await expect(stage).toHaveText(/On Hold/i);
    await page.reload();
    await expect(stage).toHaveText(/On Hold/i);
    await expect(draft).toHaveCount(1);
    const updates = recent.locator('li').filter({ hasText: /Updated lead|Stage updated/i })
        .filter({ hasText: 'Education Staging QA' });
    await expect(updates.first()).toBeVisible();
    for (const note of fixture.notes) {
        await expect(recent.getByText(note, { exact: true })).toHaveCount(1);
    }
    await screenshot('01-all-recent-activity');

    step = 'check Notes and Other filters';
    await recent.getByRole('button', { name: 'Notes', exact: true }).click();
    await expect(draft).toHaveCount(0);
    for (const note of fixture.notes) {
        await expect(recent.getByText(note, { exact: true })).toBeVisible();
    }
    await screenshot('02-notes-filter');

    await recent.getByRole('button', { name: 'Other', exact: true }).click();
    await expect(draft).toHaveCount(1);
    await expect(updates.first()).toBeVisible();
    for (const note of fixture.notes) {
        await expect(recent.getByText(note, { exact: true })).toHaveCount(0);
    }
    await screenshot('03-draft-and-regular-update');
    console.log('Verified one draft row, both notes, and the staff update after reload and under the activity filters.');
} catch (error) {
    console.error('Staging verification failed during ' + step + ': ' + error.name);
    if (step !== 'sign in') console.error(error.message);
    process.exitCode = 1;
} finally {
    await browser.close();
}
