import assert from 'node:assert/strict';
import { mkdirSync, readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const { origin, option, email, password } = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const suffix = '/visa-application-process';
const portal = option === 'A' ? '/portal/education' : '/portal/lead';
const route = option === 'C' ? '/education' + suffix : portal + suffix;
const title = 'Visa Application Process';
const expected = [
    'Pre-screening', 'Evaluation & assessment', 'Goal setting', 'School enrolment',
    'Visa application process', 'Visa outcome', 'Settlement in NZ',
];
const evidence = process.env.QA_EVIDENCE;
mkdirSync(evidence, { recursive: true });

const browser = await chromium.launch();
const guest = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
guest.setDefaultTimeout(15000);
const visit = async (page, path) => assert.equal((await page.goto(origin + path)).status(), 200, 'Response at ' + path);

async function checkGuide(page) {
    const section = page.getByRole('region', { name: title, exact: true });
    await expect(section).toBeVisible();
    await expect(section.locator('ol > li')).toHaveCount(7);
    if (option === 'A') {
        const blocks = await section.locator(':scope > *').evaluateAll(nodes => nodes.map(node => node.tagName));
        assert.deepEqual(blocks, ['OL'], 'The staff guide must contain only the seven-step list');
        await expect(page.getByRole('heading', { name: title, exact: true })).toHaveCount(1);
    }
    const labels = await section.locator('ol > li').evaluateAll(rows => rows.map(row =>
        row.textContent.trim().replace(/^\d+\s*/, '').replace(/\s*Current step$/, '').trim()
    ));
    assert.deepEqual(labels, expected);
    const current = section.locator('[aria-current="step"]');
    await expect(current).toHaveCount(option === 'D' ? 1 : 0);
    if (option === 'D') {
        await expect(current).toContainText('School enrolment');
    }
    assert.ok(await section.locator('ol').evaluate(list =>
        [...list.children].every(item => item.getBoundingClientRect().right <= document.documentElement.clientWidth + 1)
    ), 'The guide has a horizontally clipped step');
}

try {
    let page = guest;
    const browserErrors = [];
    if (option !== 'C') {
        await guest.goto(origin + route);
        await guest.waitForURL(url => url.pathname === '/login');

        page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
        page.setDefaultTimeout(15000);
        await visit(page, '/login');
        await page.getByLabel('Your Email').fill(email);
        await page.locator('input[type=password]').fill(password);
        await page.getByRole('button', { name: 'Login', exact: true }).click();
        await page.waitForURL(url => url.pathname !== '/login');
        await visit(page, portal + '/dashboard');
        page.on('pageerror', error => browserErrors.push(error.name));
        await page.getByRole('link', { name: title, exact: true }).click();
        await page.waitForURL(url => url.pathname === route);
    } else {
        page.on('pageerror', error => browserErrors.push(error.name));
        await visit(page, route);
    }

    await checkGuide(page);
    await page.screenshot({ path: evidence + '/' + option + '-desktop.png', animations: 'disabled', caret: 'hide' });

    await page.setViewportSize({ width: 420, height: 1380 });
    await checkGuide(page);
    assert.ok(await page.getByRole('region', { name: title }).locator('ol > li').last().evaluate(row => row.getBoundingClientRect().bottom <= window.innerHeight), 'The last step is outside the mobile screenshot');
    await page.screenshot({ path: evidence + '/' + option + '-mobile.png', animations: 'disabled', caret: 'hide', fullPage: true });
    assert.deepEqual(browserErrors, []);
    console.log('Option ' + option + ' passed its access check, seven labels in order, current-step check, and both viewport checks.');
} catch (error) {
    console.error('Option ' + option + ' failed: ' + error.message.replaceAll(password, '[redacted]').slice(0, 1800));
    process.exitCode = 1;
} finally {
    await browser.close();
}
