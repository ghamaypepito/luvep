import assert from 'node:assert/strict';
import { readFile, mkdir } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const f = JSON.parse(await readFile(process.argv[2], 'utf8'));
const origin = 'https://staging.epathways.co.nz';
assert.equal(f.origin, origin);
const path = '/portal/accommodation/compose';
await mkdir('proof', { recursive: true });
const browser = await chromium.launch({ executablePath: '/usr/bin/brave-browser' });
let sentAttempts = 0;
const viewportSizes = [[1920, 950], [1280, 800], [1000, 720]];
try {
    const page = await browser.newPage({ viewport: { width: 1920, height: 950 } });
    page.setDefaultTimeout(14000);
    await page.route('**/portal/accommodation/compose/send', async route => {
        sentAttempts++;
        await route.abort();
    });
    await page.goto(origin + '/login');
    await page.locator('#email').fill(f.email);
    await page.locator('#password').fill(f.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.origin === origin && !url.pathname.startsWith('/login'));
    for (const [width, height] of viewportSizes) {
        await page.setViewportSize({ width, height });
        await page.goto(origin + path);
        await expect(page.getByText(/Viewing as Accommodation Portal.*admin access/)).toBeVisible();
        const originalEmpty = await page.getByText('No emails sent yet.', { exact: true }).isVisible();
        if (!originalEmpty) {
            await page.getByRole('searchbox', { name: 'Search sent emails by recipient or subject' })
                .fill('staging-compose-237-no-matching-emails@example.test');
            await expect(page.getByText('No matching emails.', { exact: true })).toBeVisible();
        }
        const newEmail = page.getByRole('button', { name: 'New email', exact: true });
        const to = page.getByRole('textbox', { name: 'Search accommodation contacts', exact: true });
        const heading = page.getByRole('heading', { name: 'Compose email', exact: true });
        const subject = page.getByPlaceholder('Subject', { exact: true });
        await newEmail.click();
        await expect(to).toBeFocused();
        const layout = await newEmail.evaluate(button => {
            const sent = button.closest('aside');
            const wrapper = sent.parentElement;
            const composer = wrapper.querySelector(':scope > main');
            const input = composer.querySelector('input[aria-label="Search accommodation contacts"]');
            const el = node => {
                const box = node.getBoundingClientRect();
                const css = getComputedStyle(node);
                return { x: Math.round(box.x), y: Math.round(box.y), width: Math.round(box.width),
                    height: Math.round(box.height), flexDirection: css.flexDirection, overflowX: css.overflowX };
            };
            return { wrapper: el(wrapper), sent: el(sent), composer: el(composer), to: el(input) };
        });
        console.log('Browser layout after New email at ' + width + '×' + height + ' (' +
            (originalEmpty ? 'unfiltered empty Sent' : 'filtered empty Sent') + '): ' + JSON.stringify(layout));
        assert.ok(layout.composer.width >= 360, 'Composer should have room for its fields');
        if (width >= 1280) {
            assert.ok(layout.sent.x + layout.sent.width <= layout.composer.x, 'Sent and composer should fit side by side');
        } else {
            assert.ok(layout.sent.y + layout.sent.height <= layout.composer.y, 'Sent and composer should stack on narrow screens');
        }
        await expect(to).toBeInViewport({ ratio: 0.95 });
        await expect(subject).toBeVisible();
        await expect(heading).toBeInViewport();
        await expect(subject).toHaveValue('');
        if (width === 1000) {
            const titleBox = await heading.boundingBox();
            const inputBox = await to.boundingBox();
            const left = Math.max(0, Math.min(titleBox.x, inputBox.x) - 12);
            const top = Math.max(0, titleBox.y - 8);
            const right = Math.min(width, inputBox.x + inputBox.width + 10);
            const bottom = Math.min(height, inputBox.y + inputBox.height + 2);
            await page.screenshot({ path: 'proof/TKT-YYW7IE-PR237-staging-Brave.png',
                clip: { x: left, y: top, width: right - left, height: bottom - top } });
        }
        await to.fill('compose-qa@example.test');
        await to.press('Enter');
        await expect(page.getByText('compose-qa@example.test', { exact: true })).toBeVisible();
        await subject.fill('Synthetic unsent draft');
        await newEmail.click();
        await expect(to).toBeFocused();
        await expect(to).toBeInViewport({ ratio: 0.95 });
        await expect(subject).toHaveValue('');
        await expect(page.getByText('compose-qa@example.test', { exact: true })).toHaveCount(0);
        console.log('PASS: Brave admin-view ' + width + '×' + height + ' (' +
            (originalEmpty ? 'unfiltered empty Sent' : 'filtered empty Sent') +
            '), New opens an in-view composer, focuses To, and resets the unsent draft.');
    }
    assert.equal(sentAttempts, 0);
} catch (e) {
    console.error(String(e.message).split('\n').slice(0,12).join('\n'));
    process.exitCode = 1;
} finally {
    await browser.close();
}
