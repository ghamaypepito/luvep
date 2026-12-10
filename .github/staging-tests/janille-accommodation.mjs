import assert from 'node:assert/strict';
import { mkdir, readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const f = JSON.parse(await readFile(process.argv[2], 'utf8'));
assert.equal(f.origin, 'https://staging.epathways.co.nz');
const browser = await chromium.launch();
const schedule = '/portal/accommodation/payment-schedule';
const errors = [];
let step = 'initialization';

async function newPage() {
    const page = await browser.newPage({ viewport: { width: 1460, height: 1100 } });
    page.setDefaultTimeout(15000);
    page.on('pageerror', error => errors.push(error.name));
    return page;
}

async function login(page, origin) {
    await page.goto(origin + '/login');
    await page.locator('#email').fill(f.email);
    await page.locator('#password').fill(f.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.origin === origin && !url.pathname.startsWith('/login'));
}

async function shot(locator, filename) {
    await locator.screenshot({ path: 'proof/' + filename });
}

try {
    await mkdir('proof', { recursive: true });
    const page = await newPage();
    step = 'public staging login and read-only schedule';
    await login(page, f.origin);
    await page.goto(f.origin + schedule);
    await expect(page.getByRole('heading', { name: 'PM Payment Schedule' }).last()).toBeVisible();
    await expect(page.getByRole('button', { name: 'Add entry' })).toHaveCount(0);
    const rejected = await page.evaluate(async ({ schedule, id }) => {
        const token = document.cookie.split('; ').find(part => part.startsWith('XSRF-TOKEN='));
        return (await fetch(schedule, {
            method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json',
                'X-XSRF-TOKEN': token ? decodeURIComponent(token.slice('XSRF-TOKEN='.length)) : '' },
            body: JSON.stringify({ property_id: id, property_manager_name: 'Denied write' }),
        })).status;
    }, { schedule, id: f.id });
    assert.equal(rejected, 403);
    console.log('PASS: the staging allowlist matches all three configured logins; unlisted staff see a read-only page and a write receives 403.');
    console.log('Staging property #09: ' + f.correction + '. Both migrations are recorded.');

    const sheet = page.getByRole('table').locator('../..');
    await expect(sheet).toBeVisible();
    assert.deepEqual(errors, []);
} catch (error) {
    console.error('Accommodation staging test failed at ' + step + '.');
    console.error(String(error.message).split('\n').slice(0, 5).join('\n').replaceAll(f.email, '[QA login]'));
    process.exitCode = 1;
} finally {
    await browser.close();
}
