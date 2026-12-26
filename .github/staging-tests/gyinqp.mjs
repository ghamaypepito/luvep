import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
if (fixture.origin !== 'https://staging.epathways.co.nz') throw new Error('Unexpected test origin');
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1500, height: 1060 } });
const modal = page.locator('div.fixed.inset-0.z-50').filter({ has: page.getByPlaceholder('What needs doing?') }).locator(':scope > div').first();
const input = modal.locator('input[type=file]');

function pdf(name, megabytes) {
    const buffer = Buffer.alloc(megabytes * 1024 * 1024, 0x20);
    buffer.write('%PDF-1.4\n% Synthetic staging test document\n');
    buffer.write('\n%%EOF\n', buffer.length - 7);
    return { name, mimeType: 'application/pdf', buffer };
}

async function showTask(title) {
    await page.getByPlaceholder('Search tasks').fill(title);
    await page.getByText(title, { exact: true }).first().click();
    await expect(modal.getByPlaceholder('What needs doing?')).toHaveValue(title);
}

try {
    await page.goto(`${fixture.origin}/login`);
    await page.locator('#email').fill(fixture.email);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');
    await page.goto(`${fixture.origin}/admin/tasks`);
    await page.getByRole('button', { name: 'New Task', exact: true }).first().click();
    await modal.getByPlaceholder('What needs doing?').fill(fixture.createTitle);
    await modal.getByRole('button', { name: 'Tomorrow', exact: true }).click();

    if (fixture.candidate) {
        await input.setInputFiles(pdf('create-21mb.pdf', 21));
        const warning = modal.getByRole('alert');
        await expect(warning).toContainText('Exceeds the 20 MB per-file limit');
        await warning.scrollIntoViewIfNeeded();
        await modal.screenshot({ path: 'proof/create-over-limit.png' });
        await input.setInputFiles(pdf('create-20mb.pdf', 20));
        await modal.getByRole('button', { name: 'Create task', exact: true }).click();
        await expect(modal).toBeHidden({ timeout: 45000 });
        await showTask(fixture.createTitle);
        const created = modal.getByText('create-20mb.pdf', { exact: true });
        await expect(created).toBeVisible();
        await created.scrollIntoViewIfNeeded();
        await modal.screenshot({ path: 'proof/create-20mb-saved.png' });
    } else {
        await input.setInputFiles(pdf('create-15mb.pdf', 15));
        const csrf = (await page.context().cookies(fixture.origin)).find(cookie => cookie.name === 'XSRF-TOKEN');
        if (!csrf) throw new Error('Staging CSRF cookie missing');
        const response = await page.request.post(`${fixture.origin}/api/tasks`, {
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(csrf.value) },
            multipart: {
                task_type: 'dept', title: fixture.createTitle, category: 'General', department: 'admin',
                due_at: new Date(Date.now() + 3 * 86400000).toISOString(),
                'attachments[0]': { ...pdf('create-15mb.pdf', 15) },
            },
        });
        expect(response.status(), '15 MB create response').toBe(422);
        const error = (await response.json()).errors?.['attachments.0']?.[0];
        expect(error).toMatch(/10[, ]?240|10 MB/i);
        console.log(`Baseline creation rejected 15 MB: ${error}`);
        await modal.getByText('create-15mb.pdf', { exact: true }).scrollIntoViewIfNeeded();
        await modal.screenshot({ path: 'proof/baseline-create-15mb-selected.png' });
    }
    await modal.getByRole('button', { name: 'Close', exact: true }).click();

    await showTask(fixture.editTitle);
    if (fixture.candidate) {
        await input.setInputFiles(pdf('edit-21mb.pdf', 21));
        const warning = modal.getByRole('alert');
        await expect(warning).toContainText('Exceeds the 20 MB per-file limit');
        await warning.scrollIntoViewIfNeeded();
        await modal.screenshot({ path: 'proof/edit-over-limit.png' });
    }
    await input.setInputFiles(pdf('edit-20mb.pdf', 20));
    await modal.getByRole('button', { name: 'Save changes', exact: true }).click();
    await expect(modal).toBeHidden({ timeout: 45000 });
    await page.reload();
    await showTask(fixture.editTitle);
    const edited = modal.getByText('edit-20mb.pdf', { exact: true });
    await expect(edited).toBeVisible();
    await edited.scrollIntoViewIfNeeded();
    await modal.screenshot({ path: fixture.candidate ? 'proof/edit-20mb-saved.png' : 'proof/baseline-edit-20mb-saved.png' });
} finally {
    await browser.close();
}
