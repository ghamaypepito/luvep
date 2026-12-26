import { execFileSync } from 'node:child_process';
import { readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
const production = process.env.QA_TARGET === 'production';
const expectedOrigin = production ? 'https://luvep.com' : process.env.QA_TARGET === 'runner' ? 'http://127.0.0.1:18419' : 'https://staging.epathways.co.nz';
if (fixture.origin !== expectedOrigin) throw new Error('Unexpected test origin');
const browser = await chromium.launch();
const browserContext = () => browser.newContext({ viewport: { width: 1320, height: 1120 } });
const context = await browserContext();
const page = await context.newPage();
const path = '/portal/hr/equipment';
page.on('pageerror', (error) => console.log('Browser error:', error.message));

async function login(page, email, password) {
    await page.goto(fixture.origin + '/login');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL((url) => url.pathname !== '/login');
}

function acknowledgement(index) {
    return page.locator('details').filter({
        has: page.locator('summary').filter({ hasText: fixture.tags[index] }),
    });
}

async function captureDetails(record, file) {
    await record.scrollIntoViewIfNeeded();
    await record.screenshot({ path: 'proof/' + file + '.png' });
}

async function download(record, method, tag, expectedName, expectedAccessory) {
    const file = 'proof/' + method + '-signed.pdf';
    const download = page.waitForEvent('download');
    await record.getByRole('link', { name: 'Download signed PDF' }).click();
    await (await download).saveAs(file);
    const parsed = execFileSync('pdftotext', [file, '-'], { encoding: 'utf8' }).replace(/\s+/g, ' ');
    const metadata = execFileSync('pdfinfo', [file], { encoding: 'utf8' });
    if (!/^Pages:\s+1$/m.test(metadata)) throw new Error('Expected one page for the synthetic ' + method + ' PDF');
    for (const expected of [method === 'typed' ? 'Typed full legal name' : 'Drawn signature', tag, expectedName, expectedAccessory,
        'remains company property', 'intend to sign this acknowledgement electronically']) {
        if (!parsed.includes(expected)) throw new Error('Signed PDF is missing ' + expected);
    }
    execFileSync('pdftoppm', ['-png', '-r', '120', file, 'proof/' + method + '-signed']);
}

try {
    const anonymous = await browser.newContext();
    const publicResponse = await anonymous.request.get(fixture.origin + path + '/issuances/' + fixture.pdfId + '/pdf', { maxRedirects: 0 });
    if (![302, 401, 403].includes(publicResponse.status())) throw new Error('Unexpected public signed PDF response');
    await anonymous.close();

    await login(page, fixture.email, fixture.password);
    const equipment = await page.goto(fixture.origin + path + '?scope=mine');
    console.log('Equipment route:', equipment.status(), new URL(page.url()).pathname);
    if (!equipment.ok()) {
        for (const route of ['/portal/hr/equipment', '/portal/hr/dashboard', '/admin/dashboard']) {
            const probe = await context.request.get(fixture.origin + route, { maxRedirects: 0 });
            const body = await probe.text();
            console.log('Route probe:', route, probe.status(), body.match(/<title>([^<]*)<\/title>/i)?.[1] ?? 'no HTML title');
        }
    }
    await expect(page.getByRole('heading', { name: 'Equipment acknowledgements' })).toBeVisible({ timeout: 15_000 });

    const typed = acknowledgement(0);
    await typed.locator(':scope > summary').click();
    await typed.getByLabel('Full legal name', { exact: true }).fill('Jamie Taylor Morgan QA');
    await typed.getByRole('checkbox', { name: /I have read and accept/ }).check();
    await captureDetails(typed, 'typed-signing');
    await typed.getByRole('button', { name: 'Sign acknowledgement' }).click();
    await expect(typed.locator(':scope > summary')).toContainText('Signed');
    await typed.locator(':scope > summary').click();
    await download(typed, 'typed', fixture.tags[0], 'Jamie Taylor Morgan QA', 'USB-C charger and carry bag');

    const drawn = acknowledgement(1);
    await drawn.locator(':scope > summary').click();
    await drawn.getByLabel('Draw my signature').check();
    const canvas = drawn.getByLabel('Draw your signature');
    await canvas.scrollIntoViewIfNeeded();
    const bounds = await canvas.boundingBox();
    const points = [[.10, .60], [.18, .28], [.14, .74], [.25, .46], [.28, .71], [.38, .39], [.43, .61], [.51, .35], [.58, .55], [.71, .42], [.85, .48]];
    await page.mouse.move(bounds.x + bounds.width * points[0][0], bounds.y + bounds.height * points[0][1]);
    await page.mouse.down();
    for (const [x, y] of points.slice(1)) {
        await page.mouse.move(bounds.x + bounds.width * x, bounds.y + bounds.height * y, { steps: 4 });
    }
    await page.mouse.up();
    await drawn.getByRole('checkbox', { name: /I have read and accept/ }).check();
    await captureDetails(drawn, 'drawn-signing');
    await drawn.getByRole('button', { name: 'Sign acknowledgement' }).click();
    await expect(drawn.locator(':scope > summary')).toContainText('Signed');
    await drawn.locator(':scope > summary').click();
    await download(drawn, 'drawn', fixture.tags[1], 'Jamie Morgan QA', 'USB receiver');

    if (production) {
        const guest = await browser.newContext();
        for (const id of [fixture.pdfId, fixture.drawnPdfId]) {
            const response = await guest.request.get(fixture.origin + path + '/issuances/' + id + '/pdf', { maxRedirects: 0 });
            if (![302, 401, 403].includes(response.status())) throw new Error('Signed PDF was not access restricted');
        }
        await guest.close();
    } else {
    const adminContext = await browserContext();
    const admin = await adminContext.newPage();
    await login(admin, fixture.adminEmail, fixture.adminPassword);
    await admin.goto(fixture.origin + path);
    await expect(admin.getByRole('heading', { name: 'Equipment Issued' })).toBeVisible();
    await admin.getByLabel('Search equipment or employee').fill(fixture.tags[0].split('-').slice(-2).join('-'));
    const heading = admin.getByRole('heading', { name: 'Equipment acknowledgements' });
    const section = heading.locator('..');
    await expect(section.locator('summary').filter({ hasText: fixture.tags[0] })).toContainText('Signed');
    await expect(section.locator('summary').filter({ hasText: fixture.tags[1] })).toContainText('Signed');
    await section.screenshot({ path: 'proof/hr-signed-records.png' });
    await adminContext.close();
    }
} finally {
    await browser.close();
}
