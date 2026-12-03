import assert from 'node:assert/strict';
import { mkdir } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const browser = await chromium.launch();
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1040 } });
    await page.addInitScript(() => localStorage.setItem('epathways_resident_intake_draft', JSON.stringify({
        step: 8, data: {}, savedAt: Date.now(),
    })));
    assert.equal((await page.goto('http://127.0.0.1:8000/resident-interest')).status(), 200);
    const applicant = page.getByRole('region', { name: 'Applicant supporting documents', exact: true });
    const partner = page.getByRole('region', { name: 'Partner supporting documents', exact: true });
    await expect(applicant.locator('input[type=file]')).toHaveCount(9);
    await expect(partner.locator('input[type=file]')).toHaveCount(7);
    const declaration = applicant.getByLabel('Attach Resident Visa Declaration (INZ 1242)', { exact: true });
    const partnerPhoto = partner.getByLabel('Attach Partner photo', { exact: true });
    await expect(declaration).toHaveAttribute('accept', 'application/pdf,.pdf');
    await expect(partnerPhoto).toHaveAttribute('accept', 'image/jpeg,.jpg,.jpeg');
    await declaration.setInputFiles({ name: 'qa-declaration.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4') });
    await partnerPhoto.setInputFiles({ name: 'qa-partner.jpg', mimeType: 'image/jpeg', buffer: Buffer.from([255, 216, 255, 217]) });
    await expect(applicant.getByText('qa-declaration.pdf', { exact: true })).toBeVisible();
    await expect(partner.getByText('qa-partner.jpg', { exact: true })).toBeVisible();
    await expect(applicant.getByText('qa-partner.jpg', { exact: true })).toHaveCount(0);
    await expect(page.getByText('Other supporting documents', { exact: true })).toBeVisible();

    await mkdir('proof', { recursive: true });
    await applicant.screenshot({ path: 'proof/TKT-WIXWDK-smc-applicant-local-preview.png' });
    await partner.screenshot({ path: 'proof/TKT-WIXWDK-smc-partner-local-preview.png' });
    await partnerPhoto.setInputFiles({ name: 'wrong.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4') });
    await expect(partner.getByRole('alert')).toContainText('only JPEG photos are accepted');
    console.log('PASS: nine applicant and seven partner upload slots, independent file chips, JPEG validation and the Other bucket.');
} finally {
    await browser.close();
}
