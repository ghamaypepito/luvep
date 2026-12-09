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
        const file = page.getByText(fixture.number + suffix, { exact: true }).first();
        await expect(file).toBeAttached();
        await expect(page.getByText(fixture.number + '-invoice.pdf', { exact: true }).first()).toBeAttached();
        if (!await file.isVisible()) {
            const group = file.locator('xpath=ancestor::*[contains(concat(" ", normalize-space(@class), " "), " dropdown ")][1]');
            const toggle = group.locator('[data-bs-toggle="dropdown"], [aria-expanded="false"]').first();
            if (await toggle.count() && await toggle.isVisible()) {
                await toggle.click();
            } else {
                const attachments = page.getByRole('button', { name: /attachment/i }).first();
                if (await attachments.count() && await attachments.isVisible()) await attachments.click();
            }
        }
        await page.screenshot({ path: 'proof/TKT-TGMBWL-' + proof + '.png', animations: 'disabled' });
    }
} finally {
    await browser.close();
}
