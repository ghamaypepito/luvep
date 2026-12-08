import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const [fixtureFile, mode] = process.argv.slice(2);
const fixture = JSON.parse(await readFile(fixtureFile, 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1580, height: 990 }, timezoneId: 'Pacific/Auckland', locale: 'en-NZ' });
page.setDefaultTimeout(18000);
const shot = name => page.screenshot({ path: 'proof/TKT-5ZT3RF-' + name + '.png', animations: 'disabled' });
const subject = 'Your Agreement is ready — EP';
let step = 'sign in';
try {
    await page.goto(fixture.origin + '/login');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.origin === fixture.origin && url.pathname !== '/login');
    step = 'filter the Agreements list to the synthetic lead';
    await page.goto(fixture.origin + '/admin/leads/proposals-agreements');
    await expect(page.getByRole('heading', { name: 'Proposal & Agreements', exact: true }).last()).toBeVisible();
    await page.getByRole('button', { name: /^Agreements\s*\d*$/ }).click();
    await page.getByPlaceholder('Search name, email or LP ID…').fill(fixture.clientEmail);
    const standard = page.getByText('Standard · 100,000', { exact: true });
    const english = page.getByText('Onshore - English ($1,000)', { exact: true });
    const pending = page.getByText('For verification', { exact: true });
    const sent = page.getByText('Sent', { exact: true });
    await expect(standard).toBeVisible();
    await expect(english).toBeVisible();
    await expect(page.getByText('Php 125,000', { exact: true })).toBeVisible();
    await expect(page.getByText('NZ$ 1,000', { exact: true })).toBeVisible();

    if (mode === 'initial') {
        await expect(pending).toHaveCount(2);
        for (const key of ['standardKey', 'englishKey']) {
            const href = '/consultancy-verification?lead_id=' + fixture.leadId + '&review=' + fixture[key];
            await expect(page.locator('a[href="' + href + '"]').first()).toBeVisible();
        }
        await shot('01-two-pending-agreements');

        step = 'check the English dropdown and both Onshore previews';
        await page.getByRole('button', { name: 'New document', exact: true }).click();
        await expect(page.getByRole('heading', { name: 'New proposal or agreement' })).toBeVisible();
        await page.getByPlaceholder('Search name, email or LP ID…').last().fill(fixture.clientEmail);
        await page.getByRole('button', { name: new RegExp(fixture.name) }).click();
        await page.getByRole('combobox').nth(0).selectOption('english');
        const select = page.getByRole('combobox').nth(1);
        const options = await select.locator('option').allTextContents();
        for (const option of ['Onshore - English', 'Onshore - English ($1000)', 'Offshore - English', 'Offshore - English ($1000)']) {
            assert.ok(options.includes(option));
        }
        const frame = page.frameLocator('iframe[title="Document preview"]');
        for (const [type, fee, file] of [
            ['english_onshore', 'NZD $550', '02-onshore-english'],
            ['english_onshore_1000', 'NZD $1,000', '03-onshore-english-1000'],
        ]) {
            await select.selectOption(type);
            await page.getByRole('button', { name: 'Other', exact: true }).click();
            await page.getByPlaceholder('e.g. ANZ').fill('QA Test Bank');
            await page.getByPlaceholder('Account holder').fill('QA Example Account');
            await page.getByPlaceholder('00-0000-0000000-00').fill('TEST ACCOUNT');
            await expect(frame.getByText('QA Test Bank', { exact: true })).toBeVisible();
            await expect(frame.getByText('TEST ACCOUNT', { exact: true })).toBeVisible();
            await expect(frame.getByText(fee, { exact: true })).toBeVisible();
            if (type.endsWith('1000')) {
                await expect(frame.getByText('UNLIMITED mock test with assessment and feedback', { exact: true })).toBeVisible();
            }
            await expect(page.getByText('Rendering preview', { exact: true })).toBeHidden();
            await expect(page.getByRole('button', { name: 'Download PDF', exact: true })).toBeEnabled();
            await shot(file);
            const draft = await page.request.get(fixture.origin + '/admin/leads/' + fixture.leadId + '/generate/' + type + '/preview?download=pdf&currency=nzd');
            assert.ok(draft.ok());
            assert.match(draft.headers()['content-type'], /^application\/pdf/);
            assert.equal((await draft.body()).subarray(0, 5).toString(), '%PDF-');
        }
    } else if (mode === 'standard') {
        step = 'check Standard is sent while Onshore English stays pending';
        await expect(pending).toHaveCount(1);
        await expect(sent).toHaveCount(1);
        await expect(standard).toHaveAttribute('href', /\/admin\/documents\/\d+\/download/);
        await expect(english).toHaveJSProperty('tagName', 'SPAN');
        await shot('04-standard-approved-english-pending');
    } else {
        step = 'check the two issued records';
        await expect(pending).toHaveCount(0);
        await expect(sent).toHaveCount(2);
        const paths = [await standard.getAttribute('href'), await english.getAttribute('href')];
        assert.notEqual(paths[0], paths[1]);
        for (const path of paths) {
            const pdf = await page.request.get(fixture.origin + path);
            assert.ok(pdf.ok(), "Issued PDF download returned HTTP " + pdf.status());
            assert.equal((await pdf.body()).subarray(0, 5).toString(), '%PDF-');
        }
        await shot('05-both-agreements-issued');

        step = 'capture the isolated test inbox after both approvals';
        const inbox = 'http://127.0.0.1:8025';
        const response = await fetch(inbox + '/api/v1/messages');
        const { messages } = await response.json();
        assert.equal(messages.length, 2);
        assert.ok(messages.every(entry => entry.To[0].Address === fixture.clientEmail));
        await page.goto(inbox);
        await expect(page.getByText(subject, { exact: true })).toHaveCount(2);
        await shot('06-two-approval-emails');
    }
    console.log('Browser staging proof passed for ' + mode + '.');
} catch (error) {
    console.error('Staging browser check failed while trying to ' + step + ': ' + error.name);
    if (step !== 'sign in') console.error(error.message);
    process.exitCode = 1;
} finally {
    await browser.close();
}