import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
const inbox = 'http://127.0.0.1:8025';
const subject = 'Job Check engagement and invoice - ' + fixture.number;
const browser = await chromium.launch();

try {
    const page = await browser.newPage({ viewport: { width: 1260, height: 850 } });
    const subjects = page.getByText(subject, { exact: true });
    for (const [index, suffix, proof] of [
        [0, '-engagement-signed.pdf', '02-signed-agreement-and-invoice'],
        [1, '-engagement.pdf', '01-issued-agreement-and-invoice'],
    ]) {
        await page.goto(inbox);
        await expect(subjects).toHaveCount(2);
        await subjects.nth(index).click();
        await expect(page.getByText(fixture.number + suffix, { exact: false }).first()).toBeVisible();
        await expect(page.getByText(fixture.number + '-invoice.pdf', { exact: false }).first()).toBeVisible();
        await page.screenshot({ path: 'proof/TKT-TGMBWL-' + proof + '.png', animations: 'disabled' });
    }
} finally {
    await browser.close();
}
