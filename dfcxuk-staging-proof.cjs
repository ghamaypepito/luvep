const { chromium } = require('@playwright/test');
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');

const url = 'https://staging.epathways.co.nz/programs-levels';
const card = (page, slug) => page.locator('a[href="/program-details/dfcxuk-qa-' + slug + '"]');
const search = (page) => page.locator('input[placeholder*="earch"]').last();

async function loadedLogo(cardLink) {
    const logo = cardLink.locator('img');
    await logo.scrollIntoViewIfNeeded();
    await logo.evaluate((node) => node.decode());
    assert.ok(await logo.evaluate((node) => node.naturalWidth > 0));
    return logo.getAttribute('src');
}

async function run() {
    await fs.mkdir('dfcxuk-proof', { recursive: true });
    const browser = await chromium.launch({ args: ['--no-sandbox'] });
    try {
        const desktop = await browser.newPage({ viewport: { width: 1440, height: 950 }, reducedMotion: 'reduce' });
        const errors = [];
        desktop.on('pageerror', (error) => errors.push(error.message));
        const response = await desktop.goto(url, { waitUntil: 'domcontentloaded' });
        assert.equal(response.status(), 200);

        const assets = await fs.readdir('public/images/school-logos');
        for (const file of assets) {
            const image = await desktop.request.get(new URL('/images/school-logos/' + file, url).href);
            assert.equal(image.status(), 200, file);
            assert.match(image.headers()['content-type'], /^image\/webp/, file);
        }

        await search(desktop).fill('DFCXUK QA');
        const animation = await loadedLogo(card(desktop, 'animation'));
        assert.match(animation, /yoobee-colleges\.webp$/);
        assert.equal(await loadedLogo(card(desktop, 'software')), animation);
        assert.match(await loadedLogo(card(desktop, 'nursing')), /wintec\.webp$/);
        const fallback = card(desktop, 'fallback');
        assert.equal(await fallback.locator('img').count(), 0);
        assert.match(await fallback.innerText(), /DFCXUK QA Provider/);
        const bachelorRow = desktop.locator('h3').filter({ hasText: /^Bachelor$/ }).locator('../..');
        await bachelorRow.scrollIntoViewIfNeeded();
        await desktop.screenshot({ path: 'dfcxuk-proof/desktop-carousel.png' });

        await search(desktop).fill('Yoobee');
        await card(desktop, 'nursing').waitFor({ state: 'detached' });
        await bachelorRow.getByRole('button', { name: 'See More >' }).click();
        await desktop.getByRole('button', { name: 'All Programmes', exact: true }).waitFor();
        assert.equal(await loadedLogo(card(desktop, 'animation')), animation);
        assert.equal(await loadedLogo(card(desktop, 'software')), animation);
        assert.equal(await card(desktop, 'nursing').count(), 0);
        await card(desktop, 'animation').scrollIntoViewIfNeeded();
        await desktop.screenshot({ path: 'dfcxuk-proof/desktop-see-more.png' });
        await card(desktop, 'animation').click();
        await desktop.waitForURL('**/program-details/dfcxuk-qa-animation');
        assert.deepEqual(errors, [], 'Unexpected page errors during catalog and detail navigation');

        const mobile = await browser.newPage({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, reducedMotion: 'reduce' });
        await mobile.goto(url, { waitUntil: 'domcontentloaded' });
        await search(mobile).fill('Yoobee');
        assert.equal(await loadedLogo(card(mobile, 'animation')), animation);
        assert.equal(await mobile.evaluate(() => document.documentElement.scrollWidth), 390);
        await card(mobile, 'animation').first().scrollIntoViewIfNeeded();
        await mobile.screenshot({ path: 'dfcxuk-proof/mobile-yoobee.png' });
        console.log('All ' + assets.length + ' official assets served. Desktop and mobile logos, shared logo, search, See More, provider fallback and program details passed.');
    } finally {
        await browser.close();
    }
}
run().catch((error) => { console.error(error); process.exitCode = 1; });
