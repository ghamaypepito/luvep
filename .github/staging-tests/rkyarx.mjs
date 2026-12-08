import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const inbox = 'http://127.0.0.1:8025';
const subject = 'Education programme completion reminder';
const browser = await chromium.launch();
try {
    const page = await browser.newPage({ timezoneId: 'Pacific/Auckland', locale: 'en-NZ', viewport: { width: 1460, height: 1000 } });
    await page.goto(fixture.origin + '/login');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(fixture.origin + '/portal/education/**');
    await page.goto(fixture.origin + '/portal/education/leads/' + fixture.leadId + '?nav=students');
    const name = page.getByRole('heading', { name: 'Taylor QA Student', exact: true });
    const enrolment = page.getByRole('region', { name: 'School enrolment', exact: true });
    await expect(name).toBeVisible();
    await expect(page.getByTitle('Change Education stage')).toHaveText('Started Course');
    await expect(enrolment).toContainText(fixture.endLabel);
    await expect(enrolment).toContainText(fixture.programmeName);
    await expect(enrolment).toContainText(fixture.schoolName);
    await name.scrollIntoViewIfNeeded();
    const header = await name.boundingBox();
    const card = await enrolment.boundingBox();
    const top = Math.max(0, Math.floor(header.y) - 18);
    const left = Math.max(0, Math.floor(card.x) - 8);
    await page.screenshot({ path: 'proof/TKT-RKYARX-01-started-course.png', animations: 'disabled',
        clip: { x: left, y: top, width: Math.ceil(card.width) + 16, height: Math.ceil(card.y + card.height) - top + 10 } });

    const response = await fetch(inbox + '/api/v1/messages');
    assert.ok(response.ok);
    const { messages } = await response.json();
    assert.equal(messages.length, 3);
    assert.deepEqual(messages.map(message => message.To[0].Address).sort(), [...fixture.recipientList].sort());
    for (const message of messages) {
        assert.equal(message.Subject, subject);
        assert.equal(message.To.length, 1);
        const detail = await fetch(inbox + '/api/v1/message/' + message.ID).then(result => result.json());
        assert.match(detail.HTML, /Taylor QA Student/);
        assert.match(detail.HTML, /QA Master of Management/);
        assert.ok(detail.HTML.includes('/portal/education/leads/' + fixture.leadId + '?nav=students'));
    }
    await page.goto(inbox);
    const reminders = page.getByText(subject, { exact: true });
    await expect(reminders).toHaveCount(3);
    await page.screenshot({ path: 'proof/TKT-RKYARX-02-test-inboxes-after-repeat.png', animations: 'disabled' });
    await reminders.first().click();
    await expect.poll(async () => {
        for (const frame of page.frames()) {
            if (await frame.getByText(/Taylor QA Student is due to finish/).count()) return true;
        }
        return false;
    }).toBe(true);
    await page.screenshot({ path: 'proof/TKT-RKYARX-03-reminder-email.png', animations: 'disabled' });
    console.log('Captured staging profile, three test inbox receipts after repeat run, and a reminder email preview.');
} finally {
    await browser.close();
}