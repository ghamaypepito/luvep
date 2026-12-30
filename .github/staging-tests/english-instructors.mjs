import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const {
    origin, emails, password, learnerName, instructorName, instructorEmail,
    legacyName, legacyInstructor, className, otherClassName,
} = JSON.parse(readFileSync(process.argv[2], 'utf8'));
assert.equal(origin, 'https://staging.epathways.co.nz');
const browser = await chromium.launch({ channel: 'chromium' });
const exact = { exact: true };
const path = '/portal/english';

async function signedIn(role) {
    const page = await browser.newPage({ baseURL: origin, viewport: { width: 1440, height: 1040 } });
    await page.goto('/login');
    await page.locator('#email').fill(emails[role]);
    await page.locator('#password').fill(password);
    await page.getByRole('button', { name: 'Login', ...exact }).click();
    await page.waitForURL(url => url.pathname !== '/login');
    return page;
}

function stageSelector(page) {
    return page.getByRole('combobox', { name: `Stage for ${learnerName}`, ...exact });
}

async function changeStage(page, label, value) {
    const selector = stageSelector(page);
    const saved = page.waitForResponse(response => response.request().method() === 'PATCH'
        && /\/learners\/\d+\/stage$/.test(new URL(response.url()).pathname));
    await selector.selectOption({ label });
    assert.ok((await saved).status() < 400);
    await expect(selector).toBeEnabled();
    await expect(selector).toHaveValue(value);
}

try {
    const staff = await signedIn('english');
    const learnersUrl = `${path}/learners?search=${encodeURIComponent(learnerName)}`;
    await staff.goto(learnersUrl);
    const stages = stageSelector(staff);
    await expect(stages.locator('option')).toHaveText(['DIY Review', 'PTE Review', 'PTE Mocktest', 'PTE Test']);
    await changeStage(staff, 'PTE Review', 'PTE Review');
    await changeStage(staff, 'PTE Mocktest', 'For PTE Mocktest');
    await staff.reload();
    await expect(stages).toHaveValue('For PTE Mocktest');
    await staff.getByRole('combobox', { name: 'Filter by stage', ...exact }).selectOption({ label: 'PTE Mocktest' });
    await staff.waitForURL(url => url.searchParams.get('stage') === 'For PTE Mocktest');
    await staff.getByRole('table').filter({ has: stages }).screenshot({ path: 'proof/01-learner-stage.png' });

    await staff.getByRole('link', { name: 'Instructors', ...exact }).click();
    await staff.getByRole('button', { name: 'Add instructor', ...exact }).click();
    const form = staff.getByRole('dialog', { name: 'Add instructor', ...exact });
    await form.getByRole('textbox', { name: 'Name', ...exact }).fill(instructorName);
    await form.getByRole('textbox', { name: 'Email', ...exact }).fill(instructorEmail);
    await form.getByRole('textbox', { name: 'Phone', ...exact }).fill('021 555 0100');
    await form.screenshot({ path: 'proof/02-add-instructor.png' });
    await form.getByRole('button', { name: 'Save instructor', ...exact }).click();
    await staff.waitForURL(/\/instructors\/\d+$/);
    const profileUrl = staff.url();
    await expect(staff.getByRole('heading', { name: instructorName, ...exact })).toBeVisible();
    await expect(staff.getByText(instructorEmail, exact)).toBeVisible();
    await expect(staff.getByText('021 555 0100', exact)).toBeVisible();
    await expect(staff.getByText('No classes assigned.', exact)).toBeVisible();

    await staff.goto(`${path}/classes`);
    const legacyRow = staff.getByRole('row').filter({ hasText: legacyName });
    await legacyRow.getByRole('button', { name: 'Edit', ...exact }).click();
    await expect(staff.getByRole('combobox', { name: 'Instructor', ...exact })).toHaveValue('keep-previous');
    await staff.getByRole('button', { name: 'Save changes', ...exact }).click();
    await expect(staff.getByRole('heading', { name: 'Edit class', ...exact })).toHaveCount(0);
    await expect(legacyRow.getByRole('cell', { name: legacyInstructor, ...exact })).toBeVisible();

    await staff.getByRole('button', { name: 'New class', ...exact }).click();
    const classForm = staff.getByRole('heading', { name: 'New class', ...exact }).locator('../..');
    await classForm.getByRole('textbox', { name: 'Name', ...exact }).fill(className);
    const instructor = classForm.getByRole('combobox', { name: 'Instructor', ...exact });
    const instructorOptions = await instructor.locator('option').allTextContents();
    assert.ok(instructorOptions.includes('Unassigned') && instructorOptions.includes(instructorName));
    assert.ok(!instructorOptions.includes(legacyInstructor) && instructorOptions.every(name => !/\((?:super_)?admin\)/.test(name)));
    await instructor.selectOption({ label: instructorName });
    await classForm.screenshot({ path: 'proof/03-new-class-instructor.png' });
    await classForm.getByRole('button', { name: 'Create class', ...exact }).click();
    const newClass = staff.getByRole('row').filter({ hasText: className });
    await expect(newClass.getByRole('link', { name: instructorName, ...exact })).toBeVisible();
    await newClass.getByText(className, exact).click();
    const enroll = staff.getByRole('button', { name: 'Enroll', ...exact });
    await staff.getByPlaceholder('Filter learners…').fill(learnerName);
    const learnerOption = enroll.locator('..').getByRole('option', { name: learnerName });
    await enroll.locator('..').getByRole('combobox').selectOption(await learnerOption.getAttribute('value'));
    await enroll.click();
    await expect(staff.getByText(learnerName, exact)).toBeVisible();

    await staff.goto(profileUrl);
    const roster = staff.getByRole('region', { name: 'Classes and learners', ...exact });
    await expect(roster.getByRole('link', { name: className, ...exact })).toBeVisible();
    await expect(roster.getByRole('link', { name: learnerName, ...exact })).toBeVisible();
    await expect(roster.getByRole('link', { name: otherClassName, ...exact })).toHaveCount(0);
    const profile = staff.getByRole('heading', { name: instructorName, ...exact }).locator('../../..');
    await profile.screenshot({ path: 'proof/04-instructor-profile.png' });
    await staff.setViewportSize({ width: 390, height: 844 });
    await expect(roster.getByRole('link', { name: learnerName, ...exact })).toBeVisible();
    await profile.screenshot({ path: 'proof/05-instructor-profile-mobile.png' });

    const admin = await signedIn('admin');
    await admin.goto(learnersUrl);
    await changeStage(admin, 'PTE Test', 'For PTE Exam');
    await admin.reload();
    await expect(stageSelector(admin)).toHaveValue('For PTE Exam');
    const sales = await signedIn('sales');
    assert.equal((await sales.goto(profileUrl)).status(), 403);
    assert.equal((await sales.goto(learnersUrl)).status(), 403);
    console.log('Browser verified staff and admin stage changes, saved filters, directory-only instructor selection, class enrollment, desktop and mobile rosters, and restricted access.');
} finally {
    await browser.close();
}
