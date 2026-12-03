import assert from 'node:assert/strict';
import { mkdir, readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const f = JSON.parse(await readFile(process.argv[2], 'utf8'));
const preview = process.argv[3] === 'preview';
if (!preview) assert.equal(f.origin, 'https://staging.epathways.co.nz');
assert.equal(f.loopback, 'http://127.0.0.1:18643');
const browser = await chromium.launch();
const schedule = '/portal/accommodation/payment-schedule';
const property = '/portal/accommodation/properties/' + f.id;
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

async function buttonResponse(page, name, url, status) {
    const result = page.waitForResponse(response => response.url().endsWith(url) && response.request().method() === 'POST');
    await page.getByRole('button', { name, exact: true }).click();
    assert.equal((await result).status(), status, name + ' HTTP response');
}

try {
    await mkdir('proof', { recursive: true });
    if (!preview) {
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

    step = 'property details tab order and file upload';
    await page.goto(f.origin + property);
    await expect(page.getByRole('button', { name: 'Activity', exact: true })).toBeVisible();
    assert.equal(await page.getByRole('button', { name: 'Activity', exact: true }).evaluate(
        button => button.nextElementSibling?.textContent.trim()), 'Property Details');
    const details = page.getByRole('button', { name: 'Property Details', exact: true });
    await details.click();
    const healthy = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Healthy Homes Documents' }) });
    const safety = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Safety Records' }) });
    const review = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Review & Follow-Up' }) });
    await expect(healthy).toBeVisible();
    const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+X2tUAAAAASUVORK5CYII=', 'base64');
    await healthy.locator('input[type=file]').setInputFiles({ name: 'Sample Healthy Homes Assessment.png', mimeType: 'image/png', buffer: png });
    await buttonResponse(page, 'Upload document', property + '/details/documents', 201);
    const file = healthy.getByRole('link', { name: 'Open Sample Healthy Homes Assessment.png' });
    const fileUrl = f.origin + await file.getAttribute('href');
    const result = await page.request.get(fileUrl);
    assert.equal(result.status(), 200);
    assert.deepEqual(await result.body(), png);
    const anonymous = await browser.newContext();
    const anonymousResult = await anonymous.request.get(fileUrl, { maxRedirects: 0 });
    assert.ok([302, 401, 403].includes(anonymousResult.status()));
    await anonymous.close();

    step = 'safety record and review history';
    await safety.getByLabel('Title').fill('Smoke alarm check');
    await safety.getByLabel('Details', { exact: true }).fill('Test record: alarms checked in both rooms.');
    await buttonResponse(page, 'Add safety record', property + '/details/safety', 201);
    await expect(safety.getByText('Test record: alarms checked in both rooms.')).toBeVisible();
    const statuses = review.locator('select[name=status]');
    assert.deepEqual(await statuses.locator('option').allTextContents(),
        ['Awaiting documents', 'Ready for review', 'Follow-up required', 'Reviewed']);
    await expect(review.getByText('Current status Awaiting documents')).toBeVisible();
    await statuses.selectOption('ready_for_review');
    await buttonResponse(page, 'Save review update', property + '/details/reviews', 201);
    await expect(review.getByText('Current status Ready for review')).toBeVisible();
    await statuses.selectOption('follow_up_required');
    const follow = review.getByLabel('Outstanding follow-up');
    await follow.fill('Test follow-up: confirm the inspection date.');
    await buttonResponse(page, 'Save review update', property + '/details/reviews', 201);
    await expect(review.getByText('Current status Follow-up required')).toBeVisible();
    await statuses.selectOption('reviewed');
    await buttonResponse(page, 'Save review update', property + '/details/reviews', 422);
    await expect(review.getByRole('alert')).toContainText('Clear outstanding follow-up');
    await follow.clear();
    await buttonResponse(page, 'Save review update', property + '/details/reviews', 201);
    await page.reload();
    await details.click();
    await expect(review.getByText('Current status Reviewed')).toBeVisible();
    await expect(review.getByText(/Checked by Accommodation QA/).first()).toBeVisible();
    await expect(file).toBeVisible();
    await expect(safety.getByText('Test record: alarms checked in both rooms.')).toBeVisible();
    await details.scrollIntoViewIfNeeded();
    await page.screenshot({ path: 'proof/TKT-ISWOVC-01-property-details.png' });
    await shot(review, 'TKT-ISWOVC-02-review-history.png');
    await healthy.evaluate(node => {
        node.scrollIntoView({ block: 'start' });
        for (let container = node.parentElement; container; container = container.parentElement) {
            if (container.scrollTop > 0) {
                container.scrollTop -= 90;
                break;
            }
        }
    });
    await page.screenshot({ path: 'proof/TKT-ISWOVC-03-documents-and-safety.png' });
    console.log('PASS: Property Details follows Activity; private upload and open, safety record, all four review statuses, outstanding-follow-up validation, reviewer/date and reload persistence.');

    } else {
    step = 'editor browser instance login';
    const edit = await newPage();
    await login(edit, f.loopback);
    await edit.goto(f.loopback + schedule);
    const add = edit.getByRole('button', { name: 'Add entry', exact: true });
    await expect(add).toBeEnabled();
    await add.click();
    const editor = edit.getByRole('dialog');
    await editor.locator('select').first().selectOption(String(f.id));
    await editor.getByLabel('Property manager').fill('Test Property Manager');
    await editor.getByLabel('Phone', { exact: true }).fill('021 555 0100');
    await editor.getByLabel('Email', { exact: true }).fill('manager@example.test');
    await editor.locator('select').last().selectOption('Every Friday');
    await editor.getByRole('button', { name: 'Save entry' }).click();
    const row = edit.getByRole('row').filter({ hasText: f.code });
    await expect(row).toContainText('Every Friday');
    await expect(row).toContainText('manager@example.test');

    step = 'edit and persist payment schedule';
    await row.getByRole('button', { name: /Edit entry/ }).click();
    await editor.locator('select').last().selectOption('Every Tuesday');
    await editor.getByLabel('Email', { exact: true }).fill('updated-manager@example.test');
    await editor.getByRole('button', { name: 'Save entry' }).click();
    await expect(row).toContainText('Every Tuesday');
    await edit.reload();
    await expect(row).toContainText('updated-manager@example.test');

    await edit.screenshot({ path: 'proof/TKT-3YMALR-preview-01-schedule-controls.png' });
    await row.getByRole('button', { name: /Edit entry/ }).click();
    await shot(editor, 'TKT-3YMALR-preview-02-edit-entry.png');
    await editor.getByRole('button', { name: 'Cancel' }).click();

    step = 'cancel then confirm schedule delete';
    await row.getByRole('button', { name: /Delete entry/ }).click();
    const confirm = edit.getByRole('dialog');
    await shot(confirm.locator(':scope > div'), 'TKT-3YMALR-preview-03-delete-confirmation.png');
    await confirm.getByRole('button', { name: 'Cancel' }).click();
    await expect(row).toContainText('updated-manager@example.test');
    await row.getByRole('button', { name: /Delete entry/ }).click();
    await confirm.getByRole('button', { name: 'Delete entry', exact: true }).click();
    await expect(row).toHaveCount(0);
    await add.click();
    await expect(editor.locator('select').first().locator('option[value="' + f.id + '"]')).toHaveCount(1);
    await edit.goto(f.loopback + property);
    await expect(edit.getByRole('button', { name: 'Property Details', exact: true })).toBeVisible();
    }
    assert.deepEqual(errors, []);
    if (preview) console.log('PASS: isolated staging-build browser Add and Edit, save and reload, cancel and confirm Delete, property retained. No browser exceptions.');
} catch (error) {
    console.error('Accommodation staging test failed at ' + step + '.');
    console.error(String(error.message).split('\n').slice(0, 5).join('\n').replaceAll(f.email, '[QA login]'));
    process.exitCode = 1;
} finally {
    await browser.close();
}
