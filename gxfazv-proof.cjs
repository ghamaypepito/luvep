const { chromium } = require('@playwright/test');
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const base = 'https://staging.epathways.co.nz';
const credentials = {
    email: 'gxfazv-' + process.env.GX_RUN + '@example.test',
    password: process.env.GX_PASSWORD,
};
const title = number => 'GXFAZV QA Programme ' + String(number).padStart(2, '0');
const heading = 'Best 10 New Zealand study programmes';

async function assertRoundRow(list) {
    const marks = await list.locator('img').evaluateAll(images => images.map(img => {
        const badge = img.parentElement;
        const { top, left, width, height } = badge.getBoundingClientRect();
        const style = getComputedStyle(badge);
        return { top, left, width, height, radius: style.borderTopLeftRadius, overflow: style.overflow };
    }));
    assert.equal(marks.length, 3);
    for (const [index, mark] of marks.entries()) {
        assert.equal(mark.width, 48);
        assert.equal(mark.height, mark.width);
        assert.ok(mark.radius === '50%' || parseFloat(mark.radius) >= mark.width / 2, mark.radius);
        assert.equal(mark.overflow, 'hidden');
        assert.ok(Math.abs(mark.top - marks[0].top) < 1);
        if (index > 0) assert.ok(mark.left >= marks[index - 1].left + mark.width);
    }
}

async function captureCarousel(section, filename) {
    const lists = section.getByRole('list', { name: 'Offering schools' });
    assert.equal(await lists.count(), 5);
    for (const list of await lists.all()) {
        const logos = await list.locator('img').all();
        assert.ok(logos.length >= 1);
        for (const logo of logos) {
            await logo.evaluate(async image => {
                await image.decode();
                if (!image.naturalWidth) throw new Error('School logo did not load');
            });
        }
    }
    await section.screenshot({ path: 'gxfazv-proof/' + filename, animations: 'disabled' });
}

async function login(page) {
    await page.goto(base + '/login');
    await page.locator('#email').fill(credentials.email);
    await page.locator('#password').fill(credentials.password);
    await Promise.all([
        page.waitForURL(url => !url.pathname.endsWith('/login')),
        page.locator('button[type=submit]').click(),
    ]);
}

async function main() {
    await fs.mkdir('gxfazv-proof', { recursive: true });
    const browser = await chromium.launch({ args: ['--no-sandbox'] });
    try {
        const staff = await browser.newPage({ viewport: { width: 1440, height: 950 } });
        const errors = [];
        staff.on('pageerror', error => errors.push(error.message));
        await login(staff);
        await staff.goto(base + '/portal/education/programs');
        await staff.getByRole('button', { name: 'Best 10', exact: true }).click();
        const editor = staff.getByRole('region', { name: 'Best 10 editor' });
        await editor.getByRole('textbox', { name: 'Find a programme' }).fill('GXFAZV QA');
        assert.equal(await editor.getByRole('button', { name: 'Publish Best 10' }).isEnabled(), false);
        for (let number = 1; number <= 10; number++) {
            await editor.getByRole('button', { name: new RegExp(title(number) + '.*Wintec') }).click();
        }
        await editor.getByRole('button', { name: 'Move ' + title(2) + ' up' }).click();
        assert.match(await editor.locator('ol > li').first().innerText(), /Programme 02/);
        await editor.scrollIntoViewIfNeeded();
        await staff.screenshot({ path: 'gxfazv-proof/education-editor.png' });
        await editor.getByRole('button', { name: 'Preview lineup' }).click();
        await editor.getByRole('heading', { name: heading }).waitFor();

        const publicPage = await browser.newPage({ viewport: { width: 1440, height: 950 } });
        publicPage.on('pageerror', error => errors.push(error.message));
        await publicPage.goto(base + '/education-journey');
        assert.equal(await publicPage.getByRole('heading', { name: title(2) }).count(), 0);

        await editor.getByRole('button', { name: 'Publish Best 10' }).click();
        await editor.getByText('Lineup published.', { exact: true }).waitFor();
        await publicPage.reload();
        const publicSection = publicPage.locator('section').filter({ has: publicPage.getByRole('heading', { name: heading }) });
        const first = publicSection.getByRole('heading', { level: 3 }).first();
        await first.waitFor();
        assert.equal(await first.innerText(), title(2));
        const logos = publicSection.getByRole('list', { name: 'Offering schools' }).first();
        const imageCount = await logos.locator('img').count();
        assert.equal(imageCount, 3);
        await logos.scrollIntoViewIfNeeded();
        for (const img of await logos.locator('img').all()) {
            assert.equal(await img.evaluate(async node => { await node.decode(); return node.naturalWidth > 0; }), true);
        }
        assert.match(await publicSection.getByRole('link', { name: 'Explore Programme' }).first().getAttribute('href'), /-2-wintec$/);
        const rowTops = await publicSection.getByRole('heading', { level: 3 }).evaluateAll(
            headings => headings.map(node => Math.round(node.closest('div.relative.flex-1').getBoundingClientRect().top)),
        );
        assert.equal(rowTops.length, 5);
        assert.equal(new Set(rowTops).size, 1);
        await publicSection.getByRole('heading', { name: heading }).scrollIntoViewIfNeeded();
        await assertRoundRow(logos);
        await publicPage.screenshot({ path: 'gxfazv-proof/public-desktop.png' });
        await logos.screenshot({ path: 'gxfazv-proof/circular-logos.png' });
        await captureCarousel(publicSection, 'best-10-cards-01-05.png');
        await publicSection.getByRole('button', { name: 'Next programmes' }).click();
        await publicSection.getByRole('heading', { name: title(10) }).waitFor();
        await captureCarousel(publicSection, 'best-10-cards-06-10.png');
        
        const mobile = await browser.newPage({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
        await mobile.goto(base + '/education-journey');
        const mobileCard = mobile.getByRole('heading', { name: title(2), exact: true });
        await mobileCard.scrollIntoViewIfNeeded();
        const mobileList = mobile.getByRole('list', { name: 'Offering schools' }).first();
        const mobileLogos = mobileList.locator('img');
        assert.equal(await mobileLogos.count(), 3);
        for (const img of await mobileLogos.all()) {
            assert.equal(await img.evaluate(async node => { await node.decode(); return node.naturalWidth > 0; }), true);
        }
        await assertRoundRow(mobileList);
        await mobile.screenshot({ path: 'gxfazv-proof/public-mobile.png' });
        await editor.getByRole('button', { name: 'Remove ' + title(1), exact: true }).click();
        await editor.getByRole('button', { name: new RegExp(title(11) + '.*Wintec') }).click();
        await publicPage.reload();
        await publicSection.getByRole('heading', { name: title(1), exact: true }).waitFor();
        await editor.getByRole('button', { name: 'Publish Best 10' }).click();
        await editor.getByText('Lineup published.', { exact: true }).waitFor();
        await staff.reload();
        await staff.getByRole('button', { name: 'Best 10', exact: true }).click();
        await editor.getByRole('button', { name: 'Remove ' + title(11), exact: true }).waitFor();
        await publicPage.reload();
        assert.equal(await publicSection.getByRole('heading', { name: title(1), exact: true }).count(), 0);
        await publicSection.getByRole('button', { name: 'Next programmes' }).click();
        await publicSection.getByRole('heading', { name: title(11), exact: true }).waitFor();

        assert.deepEqual(errors, []);
        console.log('Education staff selected, reordered, previewed, published and replaced programmes; the previous lineup stayed live until publication. Carousel, three decoded logos and mobile layout verified.');
    } finally {
        await browser.close();
    }
}
main().catch(error => { console.error(error); process.exitCode = 1; });
