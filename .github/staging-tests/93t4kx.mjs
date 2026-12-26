import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
if (fixture.origin !== 'https://staging.epathways.co.nz') throw new Error('Expected staging');
const browser = await chromium.launch();
try {
    const page = await browser.newPage({ viewport: { width: 1520, height: 1140 } });
    await page.goto(fixture.origin + '/login');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');
    await page.goto(fixture.origin + '/portal/education/schools/' + fixture.schoolId + '/profile');
    const heading = page.getByRole('heading', { name: fixture.schoolName, exact: true });
    await expect(heading).toBeVisible();
    const dashboard = heading.locator('..');
    const year = dashboard.getByRole('combobox', { name: 'Intake year' });
    const month = dashboard.getByRole('combobox', { name: 'Intake month' });
    const roster = dashboard.getByRole('region', { name: 'Student Enrolments', exact: true });
    const enrolled = dashboard.getByText('Enrolled students', { exact: true }).locator('..');
    await year.selectOption('2027');
    await expect(enrolled).toHaveText(/2Enrolled students/);
    await expect(roster.getByRole('link', { name: 'February QA Student' })).toBeVisible();
    await expect(roster.getByRole('link', { name: 'July QA Student' })).toBeVisible();
    await dashboard.screenshot({ path: 'proof/yearly-enrolments.png' });

    await month.selectOption('02');
    await expect(enrolled).toHaveText(/1Enrolled students/);
    await expect(roster.getByRole('link', { name: 'February QA Student' })).toBeVisible();
    await expect(roster.getByRole('link', { name: 'July QA Student' })).toHaveCount(0);
    await dashboard.screenshot({ path: 'proof/monthly-confirmed-enrolments.png' });

    await month.selectOption('03');
    await expect(enrolled).toHaveText(/0Enrolled students/);
    await expect(roster.getByRole('link', { name: 'March QA Student' })).toBeVisible();
    await expect(roster.getByText('Education stage: Course Ongoing')).toBeVisible();
    await expect(roster.getByText(/Enrolment to verify/)).toBeVisible();
    await dashboard.screenshot({ path: 'proof/linked-student-progress.png' });

    await dashboard.getByRole('button', { name: 'Intakes', exact: true }).click();
    await expect(dashboard.getByRole('region', { name: 'Intakes', exact: true })).toContainText('QA Business · February, July');
    await dashboard.getByRole('button', { name: 'Communications', exact: true }).click();
    await dashboard.getByRole('button', { name: 'New email', exact: true }).click();
    await expect(dashboard.getByRole('combobox', { name: 'To', exact: true })).toHaveValue('school-collaboration@example.test');
    await expect(dashboard.getByRole('textbox', { name: 'CC (optional)' })).toBeVisible();
    await dashboard.getByRole('button', { name: 'Cancel', exact: true }).click();
    console.log('Verified year and month counts, linked Education progress, catalogue intake display and the school composer. No email sent.');
} finally {
    await browser.close();
}
