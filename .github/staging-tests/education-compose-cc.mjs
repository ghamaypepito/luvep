import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
const recipients = JSON.parse(process.env.STAGING_CC_TEST_EMAILS || '{}');
const validGmail = value => typeof value === 'string' && /^[a-z0-9.]+@gmail\.com$/i.test(value);
if (fixture.origin !== 'https://staging.epathways.co.nz' || !validGmail(recipients.to) || !validGmail(recipients.cc)
    || recipients.to.toLowerCase() === recipients.cc.toLowerCase()) {
    throw new Error('Staging origin or authorized recipient configuration is invalid');
}

const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1500, height: 950 } });
const compose = `${fixture.origin}/portal/education/compose`;
const body = 'Hi Kent, this is the staging test for CC in Education Emails → Compose. No client information is included.';
let step = 'sign in as temporary Education staff';

try {
    await page.goto(`${fixture.origin}/login`);
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(`${fixture.origin}/portal/education/**`);

    step = 'open the standalone composer and check validation';
    assert.equal((await page.goto(compose)).status(), 200);
    const cc = page.getByLabel('CC (optional)', { exact: true });
    await expect(cc).toBeVisible();
    const to = page.getByPlaceholder('Type a name to find a lead, or an email address…');
    await to.fill(recipients.to);
    await to.press('Enter');
    const subject = page.getByPlaceholder('Subject', { exact: true });
    const editor = page.locator('.tiptap-body[contenteditable="true"]');
    const send = page.getByRole('button', { name: 'Send', exact: true });
    await subject.fill(fixture.subject);
    await editor.fill(body);
    await cc.fill('invalid-address');
    await send.click();
    await expect(page.locator('#compose-cc-error')).toBeVisible();
    await expect(subject).toHaveValue(fixture.subject);
    await expect(editor).toContainText(body);
    await expect(cc).toHaveValue('invalid-address');
    console.log('Invalid CC was rejected and the subject, message and CC input stayed in the draft.');

    step = 'send the single approved test email';
    await cc.fill(recipients.cc);
    const [request] = await Promise.all([
        page.waitForRequest(req => req.url() === `${compose}/send` && req.method() === 'POST'),
        send.click(),
    ]);
    const payload = request.postDataBuffer()?.toString('utf8').toLowerCase() ?? '';
    if (!payload.includes(`name="emails[]"\r\n\r\n${recipients.to.toLowerCase()}\r\n`)
        || !payload.includes(`name="cc[]"\r\n\r\n${recipients.cc.toLowerCase()}\r\n`)) {
        throw new Error('The staging form did not place the test addresses in separate To and CC fields.');
    }
    console.log('The browser submitted the approved destination as To and the approved copy address as CC.');
    await expect(subject).toHaveValue('');
    await expect(cc).toHaveValue('');
    await expect(page.locator('aside').getByText(fixture.subject, { exact: true })).toBeVisible();
    console.log('Successful send cleared the draft and added the test message to the Sent history.');
} catch (error) {
    console.error(`Staging browser test stopped while trying to ${step} (${error.name}).`);
    process.exitCode = 1;
} finally {
    await browser.close();
}
