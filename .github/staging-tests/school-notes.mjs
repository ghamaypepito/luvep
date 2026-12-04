import assert from 'node:assert/strict';
import { mkdir, readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
const origin = 'https://staging.epathways.co.nz';
assert.equal(fixture.origin, origin);
const paths = Object.fromEntries(Object.entries(fixture.schools).map(([key, school]) => [key, '/portal/education/schools/' + school.id]));
const firstNote = 'Meeting outcome: The school will share its updated programme information.';
const secondNote = 'Follow-up reminder: Check the next intake dates at our next meeting.';
const errors = [];
const browser = await chromium.launch();
let step = 'initialization';

async function login(role) {
    const page = await browser.newPage({ viewport: { width: 1400, height: 1280 } });
    page.setDefaultTimeout(15000);
    page.on('pageerror', error => errors.push(error.name));
    await page.goto(origin + '/login');
    await page.locator('#email').fill(fixture.users[role].email);
    await page.locator('#password').fill(fixture.users[role].password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.origin === origin && !url.pathname.startsWith('/login'));
    return page;
}

try {
    step = 'open the first school as Education staff';
    const page = await login('education');
    const profile = origin + paths.first + '/profile';
    await page.goto(profile);
    const title = page.getByRole('heading', { name: fixture.schools.first.name, exact: true });
    const notes = page.getByRole('region', { name: 'School Notes' });
    const tabs = page.getByRole('navigation', { name: 'School sections' });
    await expect(title).toBeVisible();
    await expect(notes.getByText('No school notes yet.')).toBeVisible();
    const placement = await notes.evaluate(node => ({
        previous: node.previousElementSibling.textContent,
        next: node.nextElementSibling.getAttribute('aria-label'),
    }));
    assert.match(placement.previous, /Pending follow-ups/);
    assert.equal(placement.next, 'School sections');

    step = 'save two notes on the first school';
    const field = notes.getByLabel('Internal note');
    const add = notes.getByRole('button', { name: 'Add note', exact: true });
    await expect(add).toBeDisabled();
    for (const body of [firstNote, secondNote]) {
        await field.fill(body);
        const response = page.waitForResponse(result => result.url() === origin + paths.first + '/management-notes' && result.request().method() === 'POST');
        await add.click();
        assert.ok([302, 303].includes((await response).status()), 'The server accepted the note');
        await expect(notes.getByText(body, { exact: true })).toBeVisible();
        await expect(field).toHaveValue('');
    }

    step = 'confirm persistence, order, timestamps, and existing tabs';
    await page.reload();
    const rows = notes.getByRole('listitem');
    await expect(rows).toHaveCount(2);
    await expect(rows.nth(0)).toContainText(secondNote);
    await expect(rows.nth(1)).toContainText(firstNote);
    for (const row of await rows.all()) {
        await expect(row.getByText('Education QA', { exact: true })).toBeVisible();
        assert.ok(Number.isFinite(Date.parse(await row.locator('time').getAttribute('datetime'))));
    }
    for (const name of ['Communications', 'Courses & Fees', 'Intakes', 'Student Enrolments']) {
        const tab = tabs.getByRole('button', { name, exact: true });
        await tab.click();
        await expect(tab).toHaveAttribute('aria-pressed', 'true');
        await expect(notes.getByText(secondNote, { exact: true })).toBeVisible();
    }

    step = 'verify that notes stay on the first school';
    await page.goto(origin + paths.second + '/profile');
    await expect(page.getByRole('heading', { name: fixture.schools.second.name, exact: true })).toBeVisible();
    await expect(notes.getByText('No school notes yet.')).toBeVisible();
    await expect(page.getByText(secondNote, { exact: true })).toHaveCount(0);
    await page.goto(profile);
    await expect(rows.nth(0)).toContainText(secondNote);

    step = 'verify a non-Education account with portal access cannot read notes';
    const restricted = await login('sales');
    await restricted.goto(profile);
    await expect(restricted.getByRole('heading', { name: 'School Notes', exact: true })).toHaveCount(0);
    await expect(restricted.getByText(secondNote, { exact: true })).toHaveCount(0);
    const forbidden = await restricted.request.get(origin + paths.first + '/management', { headers: { Accept: 'application/json' } });
    assert.equal(forbidden.status(), 403);

    step = 'capture a shareable screenshot of the sample school';
    assert.deepEqual(errors, []);
    await page.evaluate(() => document.querySelector('#school-notes-heading').closest('main').querySelector('h1').scrollIntoView({ block: 'center' }));
    const titleBox = await title.boundingBox();
    if (titleBox.y !== 112) await page.mouse.wheel(0, Math.round(titleBox.y - 112));
    await expect.poll(async () => (await title.boundingBox()).y).toBeLessThan(180);
    const titleView = await title.boundingBox();
    const panel = await notes.boundingBox();
    const bottom = await tabs.boundingBox();
    const y = Math.max(0, Math.floor(titleView.y - 12));
    const clip = {
        x: Math.max(0, Math.floor(panel.x - 12)), y,
        width: Math.ceil(panel.width + 24),
        height: Math.ceil(bottom.y + bottom.height + 12 - y),
    };
    assert.ok(clip.y + clip.height <= 1280, 'The complete school header, notes, and tabs fit in the screenshot');
    await mkdir('proof', { recursive: true });
    await page.screenshot({ path: 'proof/TKT-RF7VLQ-School-Notes-Staging.png', clip, animations: 'disabled' });
    console.log('Passed: placement, save, reload/reopen, author and timestamp, newest first, school isolation, access restrictions, and existing tabs. No browser errors.');
} catch (error) {
    console.error('Staging check failed at:', step, '-', error.name);
    if (error.name === 'AssertionError') console.error(String(error.message).split('\n')[0]);
    process.exitCode = 1;
} finally {
    await browser.close();
}
