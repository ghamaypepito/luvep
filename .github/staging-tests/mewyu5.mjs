import { chromium, expect } from '@playwright/test';
import { mkdir, readFile } from 'node:fs/promises';
import assert from 'node:assert/strict';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
const { origin, title, slug, email, password, providers: [primary, additional] } = fixture;
assert.equal(origin, 'https://staging.epathways.co.nz');
const editorUrl = origin + '/portal/education/programs';
const detailsPath = '/program-details/' + slug;
const school = { primary: 'Primary school', additional: 'Additional school 1' };
const intake = { primary: 'February, July', additional: 'April, October' };
const tuition = { primary: '18500', additional: '21200' };
const exact = true;
let step = 'Open staging';
await mkdir('proof', { recursive: true });
const browser = await chromium.launch();
try {
    const editor = await browser.newPage({ viewport: { width: 1440, height: 1100 }, reducedMotion: 'reduce' });
    await editor.goto(origin + '/login');
    await editor.locator('#email').fill(email);
    await editor.locator('#password').fill(password);
    await editor.getByRole('button', { name: 'Login', exact }).click();
    await editor.waitForURL(url => url.origin === origin && !url.pathname.startsWith('/login'));

    step = 'Create programme in Education portal';
    await editor.goto(editorUrl);
    await editor.getByRole('button', { name: 'Create Program', exact }).click();
    await editor.getByPlaceholder('e.g. NZ Diploma in Enrolled Nursing').fill(title);
    const drawer = editor.getByRole('heading', { name: 'Create Program', exact }).locator('../../..');
    for (const [value, label] of [['7', 'Level 7'], ['bachelors', 'Bachelors'], ['published', 'Published']]) {
        await drawer.locator('select').filter({ has: editor.locator('option', { hasText: new RegExp('^' + label + '$') }) }).selectOption(value);
    }
    await editor.getByLabel(school.primary, { exact }).selectOption(primary.id);
    await editor.getByLabel('Primary intake', { exact }).fill(intake.primary);
    await editor.getByRole('button', { name: 'Add school', exact }).click();
    await editor.getByLabel(school.additional, { exact }).selectOption(additional.id);
    await editor.getByLabel('Tuition for additional school 1', { exact }).fill(tuition.additional);
    await editor.getByLabel('Intake for additional school 1', { exact }).fill(intake.additional);
    await editor.getByRole('button', { name: 'Next: Details' }).click();
    await editor.getByPlaceholder('Year 1', { exact }).fill('Tuition');
    await editor.getByPlaceholder('33075.00', { exact }).fill(tuition.primary);
    await editor.getByPlaceholder('e.g. IELTS 6.0 overall, no band less than 5.5').fill('Synthetic QA entry for the English requirements row.');
    await drawer.getByRole('button', { name: 'Create Program', exact }).click();
    await expect(editor.getByRole('heading', { name: 'Create Program', exact })).toHaveCount(0);

    step = 'Reload and reopen the saved programme';
    await editor.reload();
    await editor.getByPlaceholder('Search by title or institution...').fill(title);
    await editor.getByRole('row').filter({ hasText: title }).getByRole('button', { name: 'Actions' }).click();
    await editor.getByRole('button', { name: 'Edit', exact }).click();
    await expect(editor.getByLabel(school.primary, { exact })).toHaveValue(primary.id);
    await expect(editor.getByLabel(school.additional, { exact })).toHaveValue(additional.id);
    await expect(editor.getByLabel('Primary intake', { exact })).toHaveValue(intake.primary);
    await expect(editor.getByLabel('Intake for additional school 1', { exact })).toHaveValue(intake.additional);
    await expect(editor.getByLabel('Tuition for additional school 1', { exact })).toHaveValue(/^21200(?:\.00)?$/);
    await editor.getByRole('group', { name: 'Schools' }).screenshot({ path: 'proof/reopened-schools.png' });
    await editor.getByRole('button', { name: 'Next: Details' }).click();
    await expect(editor.getByPlaceholder('33075.00', { exact })).toHaveValue(/^18500(?:\.00)?$/);
    console.log('PASS: Both school selections, fees and intakes persisted after reopening.');

    step = 'Verify both school logos in the public catalogue';
    const visitor = await browser.newPage({ viewport: { width: 1440, height: 1000 }, reducedMotion: 'reduce' });
    assert.equal((await visitor.goto(origin + '/programs-levels')).status(), 200);
    await visitor.locator('input[placeholder*="earch"]').last().fill(title);
    const card = visitor.locator('a[href="' + detailsPath + '"]').first();
    const brands = card.getByRole('list', { name: 'Offering schools' });
    const logos = [];
    for (const { name } of [primary, additional]) {
        const brand = brands.getByRole('listitem').filter({ hasText: name });
        const logo = brand.locator('img');
        await logo.scrollIntoViewIfNeeded();
        logos.push(await logo.evaluate(async image => {
            await image.decode();
            if (!image.naturalWidth) throw new Error('School logo is missing.');
            return image.currentSrc;
        }));
    }
    assert.notEqual(logos[0], logos[1]);
    await expect(brands.locator('img')).toHaveCount(2);
    await card.screenshot({ path: 'proof/programme-card-two-logos.png' });
    console.log('PASS: Both distinct school logos loaded on the public programme card.');

    step = 'Verify public Programme Details';
    await card.click();
    await visitor.waitForURL(origin + detailsPath);
    const feeGuide = visitor.getByRole('heading', { name: 'Fee Guide', exact }).locator('..');
    const publicIntakes = feeGuide.locator('section').filter({ has: visitor.getByRole('heading', { name: 'Intakes', exact }) });
    for (const [name, amount, months] of [
        [primary.name, '18,500.00', intake.primary],
        [additional.name, '21,200.00', intake.additional],
    ]) {
        await expect(feeGuide.getByRole('heading', { name, exact }).locator('..')).toContainText(amount);
        await expect(publicIntakes.getByText(name, { exact }).locator('..')).toContainText(months);
    }
    await feeGuide.screenshot({ path: 'proof/programme-details-fees-and-intakes.png' });
    const info = visitor.getByRole('region', { name: 'Programme information' });
    for (const name of ['Entry Requirements', 'English Requirements', 'Employment Outcomes', 'Post Study']) {
        await expect(info.getByText(name, { exact })).toBeVisible();
    }
    await info.screenshot({ path: 'proof/programme-details-information.png' });

    step = 'Verify mobile Programme Details';
    const mobile = await browser.newPage({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
    await mobile.goto(origin + detailsPath);
    const mobileInfo = mobile.getByRole('region', { name: 'Programme information' });
    await expect(mobileInfo).toBeVisible();
    assert.equal(await mobile.evaluate(() => document.documentElement.scrollWidth), 390);
    await mobileInfo.screenshot({ path: 'proof/programme-details-mobile.png' });
    console.log('PASS: Public details pair each school with its fee and intake. All four information rows display and fit on mobile.');
} catch (error) {
    const message = String(error.message).replaceAll(email, '[QA login]').replaceAll(password, '[redacted]');
    console.error(step + '\n' + message);
    process.exitCode = 1;
} finally {
    await browser.close();
}
