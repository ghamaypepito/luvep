import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const origin = 'https://staging.epathways.co.nz';
assert.equal(fixture.origin, origin);
const browser = await chromium.launch();
const contextOptions = { viewport: { width: 1512, height: 1000 }, reducedMotion: 'reduce' };
const page = await browser.newPage(contextOptions);
const publicPage = await browser.newPage(contextOptions);
const appErrors = [];
for (const tab of [page, publicPage]) {
    tab.on('pageerror', error => appErrors.push(error.name));
    tab.on('response', response => {
        if (response.url().startsWith(origin + '/') && response.status() >= 500) appErrors.push(response.status());
    });
}

const path = '/portal/education/programs';
const button = (name, parent = page) => parent.getByRole('button', { name, exact: true });
const staffSearch = page.getByPlaceholder('Search by title or institution...');
const modal = (heading) => page.getByRole('heading', { name: heading, exact: true })
    .locator('xpath=ancestor::div[contains(@class,"inset-y-0")][1]');
const field = (parent, option) => parent.locator('select').filter({ has: page.locator('option[value="' + option + '"]') });
const row = (title) => page.getByRole('row').filter({ has: page.getByText(title, { exact: true }) });
const titleInput = (drawer) => drawer.getByPlaceholder('e.g. NZ Diploma in Enrolled Nursing');
const props = async (tab) => JSON.parse(await tab.locator('#app').getAttribute('data-page')).props;
const reopen = async (savedRow) => {
    await button('Actions', savedRow).click();
    const menu = page.getByRole('group', {name: 'Program actions'});
    await expect(menu.getByRole('link', {name: 'View Public'})).toHaveCount(0);
    await button('Edit', menu).click();
};
let check = 'sign in to the staging Education portal';

try {
    await page.goto(origin + '/login');
    await page.getByLabel('Your Email').fill(fixture.email);
    await page.locator('input[type=password]').fill(fixture.password);
    await button('Login').click();
    await page.waitForURL(url => url.pathname !== '/login');
    await page.goto(origin + path);

    check = 'select the new options in Create Program and save a draft';
    await button('Create Program').click();
    const create = modal('Create Program');
    await expect(create).toBeVisible();
    await titleInput(create).fill(fixture.title);
    await field(create, '10').selectOption('10');
    await field(create, 'doctorate').selectOption('doctorate');
    await expect(field(create, 'draft')).toHaveValue('draft');
    await create.screenshot({path: 'proof/01-create-level-10-doctorate.png', animations: 'disabled'});
    await button('Next: Details', create).click();
    await button('Create Program', create).click();
    await expect(create).toBeHidden();
    await page.reload();
    await staffSearch.fill(fixture.title);
    const draft = row(fixture.title);
    await expect(draft).toContainText(/Level\s*10/);
    await expect(draft.getByRole('cell', {name:'Doctorate',exact:true})).toBeVisible();
    await expect(draft).toContainText(/Draft/i);
    const created = (await props(page)).programs.find(program => program.title === fixture.title);
    assert.ok(created?.id && created.slug);
    assert.equal(Number(created.level), 10);
    assert.equal(created.category, 'doctorate');

    check = 'reopen the draft, edit the title and location, and save as Published';
    await reopen(draft);
    const edit = modal('Edit Program');
    await expect(field(edit,'10')).toHaveValue('10');
    await expect(field(edit,'doctorate')).toHaveValue('doctorate');
    await titleInput(edit).fill(fixture.revised);
    await edit.getByPlaceholder('e.g. Auckland').fill('Auckland QA');
    await field(edit, 'published').selectOption('published');
    await button('Next: Details', edit).click();
    await button('Update Program', edit).click();
    await expect(edit).toBeHidden();

    check = 'reload the staff list and verify the same record retained the edit';
    await page.reload();
    await staffSearch.fill(fixture.revised);
    const published = row(fixture.revised);
    await expect(published).toContainText(/Level\s*10/);
    await expect(published).toContainText(/Published/i);
    await expect(published).toContainText('Auckland QA');
    const saved = (await props(page)).programs.find(program => program.title === fixture.revised);
    assert.equal(saved.id, created.id);
    assert.equal(saved.category, 'doctorate');
    assert.equal(Number(saved.level), 10);
    assert.equal(saved.status, 'published');
    check = 'apply the Category and Level filters on the staff programme list';
    await page.locator('select').filter({ has: page.locator('option').filter({ hasText: /^Level: All$/ }) }).selectOption('10');
    await field(page, 'doctorate').selectOption('doctorate');
    await expect(published).toBeVisible();
    check = 'capture the published staff row and reopen the saved Doctorate';
    await page.screenshot({path: 'proof/02-staff-list-published-doctorate.png', animations: 'disabled'});
    await reopen(published);
    await expect(titleInput(edit)).toHaveValue(fixture.revised);
    await expect(field(edit, '10')).toHaveValue('10');
    await expect(field(edit, 'doctorate')).toHaveValue('doctorate');
    await expect(field(edit, 'published')).toHaveValue('published');
    await expect(edit.getByPlaceholder('e.g. Auckland')).toHaveValue('Auckland QA');
    await edit.screenshot({path: 'proof/03-edit-reopened-level-10-doctorate.png', animations: 'disabled'});
    await button('Cancel', edit).click();

    check = 'verify the public catalogue and direct programme overview as a signed-out visitor';
    const catalogue = await publicPage.goto(origin + '/programs-levels');
    assert.equal(catalogue.status(), 200);
    const catalogueData = (await props(publicPage)).programs;
    assert.ok(catalogueData.length);
    assert.ok(catalogueData.every(program => program.id !== saved.id && program.category !== 'doctorate'));
    const publicSearch = publicPage.getByPlaceholder('Search programs...');
    await publicSearch.fill(fixture.revised);
    const empty = publicPage.getByText('No programs found matching your criteria.', {exact:true});
    await expect(empty).toBeVisible();
    await publicSearch.locator('xpath=ancestor::section[1]').screenshot({path:'proof/04-public-catalogue-no-doctorate-result.png',animations:'disabled'});
    for (const slug of new Set([saved.slug, created.slug])) {
        const overview = await publicPage.goto(origin + '/program-details/' + slug);
        assert.equal(overview.status(), 404);
    }
    await publicPage.screenshot({path:'proof/05-direct-public-overview-unavailable.png',animations:'disabled'});
    const existing = catalogueData.find(program => program.category === 'masters' && program.slug);
    assert.ok(existing, 'Expected an existing public Masters programme as a control');
    assert.equal((await publicPage.goto(origin + '/program-details/' + existing.slug)).status(), 200);
    assert.deepEqual(appErrors, []);
    console.log('PASS: Created and edited a Level 10 Doctorate as Education staff; reloaded and verified the same published record and staff filters; confirmed absence from the signed-out catalogue and 404 for the direct overview, while an existing public Masters overview returned 200.');
} catch (error) {
    console.error('Staging failed while trying to ' + check + ' (' + error.name + ').');
    console.error(String(error.message).split('\n').slice(0, 8).join('\n'));
    process.exitCode = 1;
} finally {
    await browser.close();
}
