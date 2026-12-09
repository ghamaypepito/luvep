import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const browser = await chromium.launch();
let step = 'sign in as temporary Education staff';

try {
    const page = await browser.newPage({ viewport: { width: 1500, height: 960 }, timezoneId: 'Pacific/Auckland' });
    page.setDefaultTimeout(18000);
    await page.goto(fixture.origin + '/login');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(fixture.origin + '/portal/education/**');

    const profile = id => fixture.origin + '/portal/education/leads/' + id;
    const shortlistLabel = page.getByText('Programs shortlisted', { exact: true });
    const shortlistTile = shortlistLabel.locator('..');
    const lastContact = shortlistTile.locator('xpath=following-sibling::*[1]');
    const header = shortlistTile.locator('../../../..');
    const titles = page.getByRole('list', { name: 'Shortlisted programs' }).getByRole('listitem');
    const open = async (id, name) => {
        await page.goto(profile(id) + '?nav=students');
        await expect(page.getByRole('heading', { name, exact: true })).toBeVisible();
        await expect(lastContact.getByText('Last contact', { exact: true })).toBeVisible();
    };
    const screenshot = filename => header.screenshot({
        path: 'proof/TKT-SO2FCS-' + filename + '.png', animations: 'disabled',
    });

    step = 'verify full shortlist names and placement';
    await open(fixture.studentId, 'Shortlist QA Student');
    assert.equal(fixture.names.length, 5);
    await expect(titles).toHaveCount(5);
    await expect(titles).toHaveText(fixture.names);
    await expect(lastContact.locator('time')).toBeVisible();
    await expect(lastContact.getByText(/Today|1 day ago/)).toBeVisible();
    await expect(shortlistTile).not.toContainText('Example Enrolled School');
    await expect(shortlistTile).not.toContainText('Not sent');
    for (const name of await titles.all()) {
        assert.equal(await name.evaluate(node => node.scrollWidth <= node.clientWidth && node.scrollHeight <= node.clientHeight), true);
    }
    const shortlistBox = await shortlistTile.boundingBox();
    const contactBox = await lastContact.boundingBox();
    assert.ok(shortlistBox && contactBox && contactBox.x >= shortlistBox.x + shortlistBox.width - 1);
    assert.ok(Math.abs(contactBox.y - shortlistBox.y) < 1);
    await screenshot('five-programs-beside-last-contact');
    console.log('Verified five full, ordered titles beside Last Contact on the staging student profile.');
} catch (error) {
    console.error('Staging browser failed while attempting to ' + step + ' (' + error.name + ').');
    process.exitCode = 1;
} finally {
    await browser.close();
}
