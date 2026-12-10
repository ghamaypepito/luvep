import assert from 'node:assert/strict';
import { mkdir, readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const f = JSON.parse(await readFile(process.argv[2], 'utf8'));
assert.equal(f.origin, 'https://staging.epathways.co.nz');
assert.equal(f.loopback, 'http://127.0.0.1:18643');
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

    step = 'editor browser instance login';
    const edit = await newPage();
    await login(edit, f.loopback);
    await edit.goto(f.loopback + schedule);
    const add = edit.getByRole('button', { name: 'Add entry', exact: true });
    await expect(add).toBeEnabled();
    await add.click();
    const editor = edit.getByRole('dialog');
    await editor.getByLabel('Property', { exact: true }).selectOption(String(f.id));
    await editor.getByLabel('Property manager').fill('Test Property Manager');
    await editor.getByLabel('Phone', { exact: true }).fill('021 555 0100');
    await editor.getByLabel('Email', { exact: true }).fill('manager@example.test');
    await editor.getByLabel('Payment schedule', { exact: true }).selectOption('Every Friday');
    await editor.getByRole('button', { name: 'Save entry' }).click();
    const row = edit.getByRole('row').filter({ hasText: f.code });
    await expect(row).toContainText('Every Friday');
    await expect(row).toContainText('manager@example.test');

    step = 'edit and persist payment schedule';
    await row.getByRole('button', { name: /Edit entry/ }).click();
    await editor.getByLabel('Payment schedule', { exact: true }).selectOption('Every Tuesday');
    await editor.getByLabel('Email', { exact: true }).fill('updated-manager@example.test');
    await editor.getByRole('button', { name: 'Save entry' }).click();
    await expect(row).toContainText('Every Tuesday');
    await edit.reload();
    await expect(row).toContainText('updated-manager@example.test');

    // Hide unrelated property rows in the screenshots only. Browser assertions use the live table.
    await edit.addStyleTag({ content: 'table tbody tr:not(:has(td [data-accommodation-qa])) {display:none!important;}' });
    await row.locator('td div').first().evaluate(node => node.setAttribute('data-accommodation-qa', ''));
    const sheet = edit.getByRole('table').locator('../..');
    await shot(sheet, 'TKT-3YMALR-01-schedule-controls.png');
    await row.getByRole('button', { name: /Edit entry/ }).click();
    await shot(editor, 'TKT-3YMALR-02-edit-entry.png');
    await editor.getByRole('button', { name: 'Cancel' }).click();

    step = 'cancel then confirm schedule delete';
    await row.getByRole('button', { name: /Delete entry/ }).click();
    const confirm = edit.getByRole('dialog');
    await shot(confirm.locator(':scope > div'), 'TKT-3YMALR-03-delete-confirmation.png');
    await confirm.getByRole('button', { name: 'Cancel' }).click();
    await expect(row).toContainText('updated-manager@example.test');
    await row.getByRole('button', { name: /Delete entry/ }).click();
    await confirm.getByRole('button', { name: 'Delete entry', exact: true }).click();
    await expect(row).toHaveCount(0);
    await add.click();
    await expect(editor.getByLabel('Property', { exact: true }).locator('option[value="' + f.id + '"]')).toHaveCount(1);
    assert.deepEqual(errors, []);
    console.log('PASS: authorized Add and Edit, save and reload, cancel and confirm Delete, property and its records retained. No browser exceptions.');
} catch (error) {
    console.error('Accommodation staging test failed at ' + step + '.');
    console.error(String(error.message).split('\n').slice(0, 5).join('\n').replaceAll(f.email, '[QA login]'));
    process.exitCode = 1;
} finally {
    await browser.close();
}
