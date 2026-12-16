import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const origin = 'https://staging.epathways.co.nz';
assert.equal(fixture.origin, origin);
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1480, height: 1080 } });
page.setDefaultTimeout(12000);
const errors = [];
page.on('pageerror', error => errors.push(error.name));
const root = '/portal/accommodation';
const renewalPath = root + '/renewals';
const movePath = root + '/move-out';
const dashboard = root + '/dashboard';
const tenantPath = tenant => root + '/tenants/' + tenant.id;
const [renewalTenant, moveTenant] = fixture.tenants;
const renewalStages = ['Send pre-tenancy form', 'Send agreement', 'Send fully signed agreement'];
const moveStages = ['Send move-out information', 'Send 1-week move-out reminder', 'Room inspection', 'Inspection feedback', 'Bond refunded and thank you message'];
const loaded = async path => assert.equal((await page.goto(origin + path)).status(), 200);
const stages = async selector => {
    await selector.waitFor({ state: 'visible' });
    return (await selector.locator('option').allTextContents()).filter(label => label !== 'All stages');
};
const total = async path => {
    await loaded(path);
    return JSON.parse(await page.locator('#app').getAttribute('data-page')).props.records.total;
};
const count = async (label, path) => {
    const card = page.getByRole('link', { name: new RegExp('^' + label + ' ') });
    assert.equal(await card.getAttribute('href'), path);
    return Number(await card.locator('.ai-metric-value').textContent());
};
const counts = async () => {
    await loaded(dashboard);
    return [await count('Tenant Renewals', renewalPath), await count('Tenant Move-Outs', movePath)];
};
const query = name => 'search=' + encodeURIComponent(name);
const record = (name) => page.getByRole('row').filter({ hasText: name });
const choose = async (tenant, pathway, expected) => {
    await loaded(tenantPath(tenant));
    await page.getByRole('button', { name: /Set renewal or move-out pathway|Change pathway/ }).click();
    const form = page.locator('form').filter({ has: page.getByRole('button', { name: 'Confirm pathway' }) });
    const pathwayControl = form.getByRole('combobox').filter({ has: page.locator('option[value=renewal]') });
    await pathwayControl.selectOption(pathway);
    assert.deepEqual(await stages(form.getByRole('combobox').filter({ hasNot: page.locator('option[value=renewal]') })), expected);
};
const confirm = async () => {
    const response = page.waitForResponse(r => r.url().endsWith('/pathway') && r.request().method() === 'PUT');
    await page.getByRole('button', { name: 'Confirm pathway' }).click();
    assert.ok((await response).status() < 400);
    await expect(page.getByRole('region', { name: 'Active tenancy pathway' })).toBeVisible();
};
const save = async (selector, next) => {
    const response = page.waitForResponse(r => r.url().endsWith('/stage') && r.request().method() === 'PATCH');
    await selector.selectOption(next);
    assert.ok((await response).status() < 400);
    await expect(selector).toBeEnabled();
};

let step = 'sign in as Accommodation staff';
try {
    await loaded('/login');
    await page.getByLabel('Your Email').fill(fixture.email);
    await page.locator('input[type=password]').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');

    step = 'reconcile dashboard cards and layout';
    const baseline = await counts();
    const cards = page.locator('.ai-pipeline-summary > a');
    await expect(cards).toHaveCount(9);
    assert.deepEqual(await cards.evaluateAll(nodes => [...new Set(nodes.map(n => n.getBoundingClientRect().top))].map(top => nodes.filter(n => n.getBoundingClientRect().top === top).length)), [3, 3, 3]);
    await page.setViewportSize({ width: 630, height: 900 });
    assert.deepEqual(await cards.evaluateAll(nodes => [...new Set(nodes.map(n => n.getBoundingClientRect().top))].map(top => nodes.filter(n => n.getBoundingClientRect().top === top).length)), [2, 2, 2, 2, 1]);
    await page.setViewportSize({ width: 1480, height: 1080 });
    assert.deepEqual([await total(renewalPath), await total(movePath)], baseline);

    step = 'check cancel and activate both types from the profiles';
    await choose(renewalTenant, 'renewal', renewalStages);
    await page.getByRole('button', { name: 'Cancel', exact: true }).click();
    await loaded(tenantPath(renewalTenant));
    await expect(page.getByRole('region', { name: 'Active tenancy pathway' })).toHaveCount(0);
    await choose(renewalTenant, 'renewal', renewalStages);
    await confirm();
    await choose(moveTenant, 'move_out', moveStages);
    await confirm();

    step = 'verify exclusive lists and save stages from list and tenant profile';
    await loaded(renewalPath + '?view=table&' + query(renewalTenant.name));
    assert.deepEqual(await stages(page.getByLabel('Stage', { exact: true })), renewalStages);
    await expect(record(renewalTenant.name)).toHaveCount(1);
    await expect(record(moveTenant.name)).toHaveCount(0);
    await save(record(renewalTenant.name).getByRole('combobox', { name: 'Stage for ' + renewalTenant.name }), 'agreement');
    await loaded(tenantPath(renewalTenant));
    await expect(page.getByLabel('Pipeline stage')).toHaveValue('agreement');
    await save(page.getByLabel('Pipeline stage'), 'signed_agreement');
    await loaded(renewalPath + '?view=table&stage=signed_agreement&' + query(renewalTenant.name));
    await expect(record(renewalTenant.name)).toHaveCount(1);
    await loaded(movePath + '?' + query(moveTenant.name));
    assert.deepEqual(await stages(page.getByLabel('Stage', { exact: true })), moveStages);
    await expect(record(moveTenant.name)).toHaveCount(1);
    await expect(record(renewalTenant.name)).toHaveCount(0);
    assert.deepEqual(await counts(), baseline.map(value => value + 1));

    step = 'switch pathways and confirm the earlier records remain readable';
    await choose(renewalTenant, 'move_out', moveStages);
    await confirm();
    const expected = [baseline[0], baseline[1] + 2];
    assert.deepEqual(await counts(), expected);
    assert.deepEqual([await total(renewalPath), await total(movePath)], expected);
    await loaded(movePath + '?' + query(renewalTenant.name));
    await expect(record(renewalTenant.name)).toHaveCount(1);
    await loaded(renewalPath + '?scope=history&view=table&' + query(renewalTenant.name));
    await expect(record(renewalTenant.name)).toContainText('Closed');
    await record(renewalTenant.name).getByRole('link', { name: /View move-out record/ }).click();
    await expect(page.getByText(/^Pathway closed after switch\s*·/)).toBeVisible();
    await loaded(movePath + '/' + fixture.historyId + '?renewals=pipeline');
    await expect(page.getByText('Synthetic historical action', { exact: false })).toBeVisible();
    assert.deepEqual(errors, []);
    console.log('Pathway-specific stages, cancel, both save surfaces, switch history, old history, dashboard totals, links and desktop/mobile layout passed.');
} catch (error) {
    console.error('Staging check failed during ' + step + ' (' + error.name + ').');
    console.error(error.message.replaceAll(fixture.password, '[redacted]').slice(0, 2000));
    process.exitCode = 1;
} finally {
    await browser.close();
}
