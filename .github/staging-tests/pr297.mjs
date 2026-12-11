import { chromium, expect } from '@playwright/test';
import { mkdir, readFile } from 'node:fs/promises';
import assert from 'node:assert/strict';

const { origin, prefix, slugs, fallbackLineup } = JSON.parse(await readFile(process.argv[2], 'utf8'));
assert.equal(origin, 'https://staging.epathways.co.nz');
await mkdir('proof', { recursive: true });
const browser = await chromium.launch();
const errors = [];
function monitor(page) {
    page.on('pageerror', error => errors.push(error.message));
}
async function open(page, pathname) {
    const response = await page.goto(origin + pathname, { waitUntil: 'domcontentloaded' });
    assert.equal(response?.status(), 200);
    assert.equal(new URL(page.url()).origin, origin);
}
async function checkArtwork(card, title, photo, expectedLogos) {
    await expect(card).toBeVisible();
    await card.scrollIntoViewIfNeeded();
    const banner = card.getByRole('img', { name: title, exact: true });
    if (photo) {
        await expect(banner).toHaveAttribute('src', new RegExp('/' + prefix + '/' + photo));
        await expect.poll(() => banner.evaluate(img => img.complete && img.naturalWidth > 0)).toBe(true);
    } else {
        await expect(card.getByText('Programme photo unavailable', { exact: true })).toBeVisible();
        await expect(banner).toHaveCount(0);
    }
    const list = card.getByRole('list', { name: 'Offering schools' });
    await expect(list.getByRole('img')).toHaveCount(expectedLogos);
    const explore = card.getByText('Explore Programme', { exact: true });
    await expect(explore).toBeVisible();
    const listBox = await list.boundingBox();
    const linkBox = await explore.boundingBox();
    assert.ok(listBox && linkBox && listBox.y + listBox.height <= linkBox.y, 'logos sit above Explore Programme');
    if (photo) {
        const bannerBox = await banner.boundingBox();
        assert.ok(bannerBox && bannerBox.y + bannerBox.height <= listBox.y, 'photo sits above the school row');
    }
    for (const image of await list.getByRole('img').all()) {
        await expect.poll(() => image.evaluate(img => img.complete && img.naturalWidth > 0)).toBe(true);
        const badge = await image.evaluate(img => {
            const parent = img.parentElement;
            const { width, height } = parent.getBoundingClientRect();
            return [width, height, getComputedStyle(parent).borderTopLeftRadius];
        });
        assert.equal(badge[0], 64);
        assert.equal(badge[1], 64);
        assert.ok(parseFloat(badge[2]) >= 32);
    }
    if (expectedLogos === 2) {
        const [first, second] = await Promise.all((await list.getByRole('img').all()).map(img => img.boundingBox()));
        assert.equal(first.y, second.y, 'both logos are side by side');
        assert.ok(first.x < second.x);
    }
}
try {
    const desktop = await browser.newPage({ viewport: { width: 1600, height: 1100 }, reducedMotion: 'reduce' });
    monitor(desktop);
    const [multi, single, missing] = slugs.map(slug => '/program-details/' + slug);
    const card = (page, href) => page.locator('a[href="' + href + '"]');
    await open(desktop, '/programs-levels');
    await checkArtwork(card(desktop, multi), 'Master of Teaching and Learning · QA', 'education.png', 2);
    await card(desktop, multi).screenshot({ path: 'proof/01-catalogue-two-schools.png', animations: 'disabled' });
    await checkArtwork(card(desktop, single), 'Master of Nursing Practice · QA', 'settlement.png', 1);
    await card(desktop, single).screenshot({ path: 'proof/02-catalogue-one-school.png', animations: 'disabled' });
    await checkArtwork(card(desktop, missing), 'Programme without a photo · QA', null, 0);
    await expect(card(desktop, missing).getByText('Example School', { exact: true })).toBeVisible();
    await card(desktop, multi).click();
    await expect(desktop).toHaveURL(origin + multi);
    await expect(desktop.locator('img[src*="/' + prefix + '/education.png"]')).toBeVisible();
    await open(desktop, '/education-journey');
    assert.ok(fallbackLineup, 'Staging had a saved lineup. No changes made to that lineup.');
    const featuredLink = desktop.locator('a[href="' + multi + '"]').filter({ hasText: 'Explore Programme' });
    const featuredCard = featuredLink.locator('../..');
    await checkArtwork(featuredCard, 'Master of Teaching and Learning', 'education.png', 2);
    const featuredSection = desktop.getByRole('heading', { name: /Best 10 New Zealand study programs/ }).locator('xpath=ancestor::section[1]');
    for (const photo of await featuredSection.locator('img[loading="lazy"]').all()) {
        await photo.scrollIntoViewIfNeeded();
        await expect.poll(() => photo.evaluate(img => img.complete && img.naturalWidth > 0)).toBe(true);
    }
    await featuredSection.screenshot({ path: 'proof/03-best-10.png', animations: 'disabled' });
    const next = featuredSection.getByRole('button', { name: /next/i }).first();
    await next.click();
    await expect(featuredSection.getByRole('heading', { name: /Rank 6\./ })).toBeVisible();
    const mobile = await browser.newPage({ viewport: { width: 390, height: 844 }, isMobile: true, deviceScaleFactor: 1, reducedMotion: 'reduce' });
    monitor(mobile);
    await open(mobile, '/programs-levels');
    await checkArtwork(card(mobile, multi), 'Master of Teaching and Learning · QA', 'education.png', 2);
    assert.ok(await card(mobile, multi).evaluate(e => e.scrollWidth <= e.clientWidth), 'mobile card has no horizontal overflow');
    await card(mobile, multi).screenshot({ path: 'proof/04-catalogue-mobile.png', animations: 'disabled' });
    assert.deepEqual(errors, []);
    console.log('PASS: catalogue photos, school badges and fallbacks, details link and photo, Best 10 badges and next page, mobile layout.');
} finally {
    await browser.close();
}
