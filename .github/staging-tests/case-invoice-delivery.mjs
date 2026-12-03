import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { readFile } from 'node:fs/promises';
import { chromium } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
const origin = 'https://staging.epathways.co.nz';
assert.equal(fixture.origin, origin);
const browser = await chromium.launch();
const page = await browser.newPage();
try {
    await page.goto(origin + '/login');
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', {name:'Login',exact:true}).click();
    await page.waitForURL(origin + '/portal/immigration/**');
    const document = await page.request.get(origin + '/admin/documents/' + fixture.documentId + '/download');
    assert.equal(document.status(), 200);
    const hash = createHash('sha256').update(await document.body()).digest('hex');
    assert.equal(hash, 'b3802b98ac603adc50d7edf39f0fcaeb880f8ad3f437604e48f8f648b5246833');
    console.log('PASS: Downloaded the issued invoice and matched its SHA-256 to the PDF reviewed in the browser.');
    const token = (await page.context().cookies()).find(cookie => cookie.name === 'XSRF-TOKEN').value;
    const replay = await page.request.post(origin + '/admin/leads/' + fixture.leadId + '/invoice/drafts/' + fixture.draftKey + '/send', {
        data: { review: 'already-confirmed' },
        headers: { 'X-XSRF-TOKEN': decodeURIComponent(token), Accept: 'application/json' },
    });
    assert.equal(replay.status(), 422);
    assert.match(JSON.stringify(await replay.json()), /already been emailed/);
    console.log('PASS: Another attempt to confirm the same draft was rejected.');
} finally {
    await browser.close();
}
