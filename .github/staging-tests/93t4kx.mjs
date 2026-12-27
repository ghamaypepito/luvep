import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
if (fixture.origin !== 'https://luvep.com') throw new Error('Expected production');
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

    console.log('Verified live year and month totals and linked Education progress without counting an unconfirmed enrolment.');
} finally {
    await browser.close();
}
