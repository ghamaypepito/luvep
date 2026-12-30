import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const { origin, staffEmail, password, primaryName, otherName, caseId, learnerName } = JSON.parse(readFileSync(process.argv[2], 'utf8'));
assert.equal(origin, 'https://staging.epathways.co.nz');
const browser = await chromium.launch({ channel: 'chromium' });
try {
    const page = await browser.newPage({ baseURL: origin, viewport: { width: 1440, height: 1040 } });
    await page.goto('/login');
    await page.locator('#email').fill(staffEmail);
    await page.locator('#password').fill(password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');
    await page.goto('/portal/english/learners');
    await page.getByRole('button', { name: 'Add learner', exact: true }).click();
    const learnerForm = page.getByRole('dialog', { name: 'Add learner' });
    await learnerForm.getByRole('textbox', { name: 'Given names', exact: true }).fill(learnerName);
    for (const label of ['Family name', 'Email', 'Phone']) {
        await expect(learnerForm.getByRole('textbox', { name: label, exact: true })).toHaveValue('');
    }
    await learnerForm.screenshot({ path: 'proof/00-name-only-learner.png' });
    await learnerForm.getByRole('button', { name: 'Save learner', exact: true }).click();
    await page.waitForURL(/\/portal\/english\/leads\/\d+$/);
    await expect(page.getByRole('heading', { name: learnerName, exact: true })).toBeVisible();

    await page.goto('/portal/immigration/visa-types');

    const open = async (name) => {
        await page.getByRole('row').filter({ hasText: name }).getByRole('button', { name: 'Edit', exact: true }).click();
        await page.getByRole('button', { name: /^Visa checklist/ }).click();
    };
    const handle = (label) => page.getByRole('button', { name: `Reorder ${label}`, exact: true });
    const drag = async (from, to) => {
        const source = await handle(from).boundingBox();
        const target = await handle(to).boundingBox();
        assert.ok(source && target);
        await page.mouse.move(source.x + source.width / 2, source.y + source.height / 2);
        await page.mouse.down();
        await page.mouse.move(target.x + target.width + 26, target.y + target.height / 2, { steps: 18 });
        await page.mouse.move(target.x + target.width + 32, target.y + target.height / 2, { steps: 3 });
        await page.mouse.up();
    };
    const identitySection = page.getByRole('button', { name: /^Identity 3 documents/ }).locator('..');
    const checkOrder = async (labels) => {
        await expect(identitySection.getByRole('button', { name: /^Reorder QA / })).toHaveCount(3);
        for (const [index, label] of labels.entries()) {
            const row = identitySection.getByRole('button', { name: /^Reorder QA / }).nth(index);
            await expect(row).toHaveAccessibleName(`Reorder ${label}`);
            await expect(row.locator('..').getByText(`0${index + 1}`, { exact: true })).toBeVisible();
        }
        const employment = page.getByRole('button', { name: /^04 QA Employment Letter/ });
        await expect(employment).toBeVisible();
    };
    const original = ['QA Passport', 'QA Biographical Page', 'QA Face Photo'];
    const saved = ['QA Face Photo', 'QA Biographical Page', 'QA Passport'];
    await open(primaryName);
    await checkOrder(original);
    await identitySection.screenshot({ path: 'proof/01-original-order.png' });

    await drag('QA Face Photo', 'QA Passport');
    await checkOrder(['QA Face Photo', 'QA Passport', 'QA Biographical Page']);
    await identitySection.screenshot({ path: 'proof/02-dragged-up-and-renumbered.png' });

    await drag('QA Passport', 'QA Biographical Page');
    await checkOrder(saved);
    await identitySection.screenshot({ path: 'proof/03-dragged-down-and-renumbered.png' });
    await page.getByRole('button', { name: '+ Add document to Employment', exact: true }).click();
    await page.getByRole('textbox', { name: 'Label the client sees', exact: true }).fill('QA New Work Document');
    const guide = 'https://example.test/visa-document-guide';
    const hint = 'QA helper text. '.repeat(100).slice(0, 999 - guide.length) + ' ' + guide;
    const helper = page.getByRole('textbox', { name: 'Helper text', exact: true });
    await expect(helper).toHaveAttribute('maxlength', '1000');
    await helper.fill(hint);
    await page.getByRole('button', { name: 'Done', exact: true }).click();
    const saveRequest = page.waitForRequest(request => request.method() === 'POST' && /\/visa-types\/\d+$/.test(new URL(request.url()).pathname));
    const saveResult = page.waitForResponse(response => response.request().method() === 'GET' && new URL(response.url()).pathname === '/portal/immigration/visa-types');
    await page.getByRole('button', { name: 'Save checklist', exact: true }).click();
    const posted = (await saveRequest).postDataJSON();
    assert.deepEqual(posted.checklist_items.map(item => item.key),
        ['qa_photo', 'qa_bio', 'qa_passport', 'qa_employment', 'qa_new_work_document']);
    assert.equal(posted.checklist_items[4].hint, hint);
    const result = await (await saveResult).json();
    assert.deepEqual(result.props.errors, {}, 'Save returned validation errors for the synthetic visa');
    await expect(page.getByText('Edit visa type', { exact: true })).toHaveCount(0);

    await page.reload();
    await open(otherName);
    await checkOrder(original);
    await handle('QA Face Photo').focus();
    await page.keyboard.press('ArrowUp');
    await checkOrder(['QA Passport', 'QA Face Photo', 'QA Biographical Page']);
    await expect(handle('QA Face Photo')).toBeFocused();
    await page.getByRole('button', { name: 'Cancel', exact: true }).click();

    await open(primaryName);
    await checkOrder(saved);
    await page.getByRole('button', { name: /^05 QA New Work Document/ }).click();
    await expect(helper).toHaveValue(hint);
    await helper.screenshot({ path: 'proof/05-saved-helper-text.png' });
    await identitySection.screenshot({ path: 'proof/04-saved-order-after-reopen.png' });

    await page.goto(`/portal/immigration/cases/${caseId}/profile?tab=documents`);
    const holder = page.getByText('QA New Work Document', { exact: true });
    await expect(holder).toBeVisible();
    await holder.scrollIntoViewIfNeeded();
    await page.screenshot({ path: 'proof/06-new-holder-in-case-documents.png' });
    console.log('Verified name-only learner creation, drag and reorder, saved 1,000-character helper text with a URL, and the new holder in Case Documents.');
} finally {
    await browser.close();
}
