import assert from 'node:assert/strict';
import { mkdir, readFile } from 'node:fs/promises';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(await readFile(process.argv[2], 'utf8'));
const origin = 'https://staging.epathways.co.nz';
assert.equal(fixture.origin, origin);
const path = '/admin/content-calendar';
const publicPath = '/articles/' + fixture.slug;
const browser = await chromium.launch();
const errors = [];
let step = 'initialization';

async function login(role) {
    const page = await browser.newPage({ viewport: { width: 1400, height: 1050 } });
    page.setDefaultTimeout(18000);
    page.on('pageerror', error => errors.push(error.name));
    await page.goto(origin + '/login');
    await page.locator('#email').fill(fixture.users[role].email);
    await page.locator('#password').fill(fixture.users[role].password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.origin === origin && !url.pathname.startsWith('/login'));
    return page;
}

try {
    step = 'confirm the public staging page still shows the old revision';
    const visitor = await browser.newPage();
    await visitor.goto(origin + publicPath);
    await expect(visitor.getByRole('heading', { name: fixture.priorTitle, exact: true })).toBeVisible();

    step = 'open the in-review article as a regular Admin';
    const admin = await login('admin');
    await admin.goto(origin + path + '?month=' + fixture.month);
    await admin.getByRole('button', { name: fixture.title + ', Article, in review', exact: true }).click();
    const adminEditor = admin.getByRole('dialog', { name: 'Edit article' });
    await expect(adminEditor.getByText(/An authorized article reviewer needs to approve this revision/)).toBeVisible();
    await expect(adminEditor.getByRole('button', { name: 'Approve', exact: true })).toHaveCount(0);
    await expect(adminEditor.getByRole('button', { name: 'Publish', exact: true })).toHaveCount(0);
    const link = await adminEditor.getByRole('link', { name: 'article review link' }).getAttribute('href');
    assert.equal(link, path + '?article=' + fixture.id + '&month=' + fixture.month);
    await mkdir('proof', { recursive: true });
    await adminEditor.screenshot({ path: 'proof/TKT-TQPMHO-01-article-review-handoff.png' });

    step = 'verify the delegated reviewer can approve and cannot publish';
    const delegated = await login('delegated');
    await delegated.goto(origin + link);
    const delegatedEditor = delegated.getByRole('dialog', { name: 'Edit article' });
    await expect(delegatedEditor.getByRole('button', { name: 'Approve', exact: true })).toBeVisible();
    await expect(delegatedEditor.getByRole('button', { name: 'Publish', exact: true })).toHaveCount(0);
    await expect(delegatedEditor.getByText(/An authorized article reviewer needs to approve/)).toHaveCount(0);
    step = 'approve the exact revision through the shared link as a Super Admin';
    const reviewer = await login('super_admin');
    await reviewer.goto(origin + link);
    const review = reviewer.getByRole('dialog', { name: 'Edit article' });
    await expect(review.getByLabel('Title', { exact: true })).toHaveValue(fixture.title);
    await expect(review.getByText('Revision 2', { exact: true })).toBeVisible();
    await review.getByRole('button', { name: 'Approve', exact: true }).click();
    await expect(review.getByText('Approved', { exact: true })).toBeVisible();
    await review.getByRole('button', { name: 'Publish', exact: true }).click();
    await expect(review.getByRole('button', { name: 'Confirm publish', exact: true })).toBeVisible();
    await expect(review.getByText(/Publish approved revision 2/)).toBeVisible();
    await expect(review.getByText(/also queues a share/)).toHaveCount(0);
    await review.screenshot({ path: 'proof/TKT-TQPMHO-02-super-admin-publish-review.png' });

    step = 'check cancel and confirm the approved revision on the staging article';
    await review.getByRole('button', { name: 'Cancel', exact: true }).click();
    await expect(review.getByText('Approved', { exact: true })).toBeVisible();
    await visitor.reload();
    await expect(visitor.getByRole('heading', { name: fixture.priorTitle, exact: true })).toBeVisible();
    await review.getByRole('button', { name: 'Publish', exact: true }).click();
    await review.getByRole('button', { name: 'Confirm publish', exact: true }).click();
    await expect(review.getByText('Published', { exact: true })).toBeVisible();
    await visitor.reload();
    await expect(visitor.getByRole('heading', { name: fixture.title, exact: true })).toBeVisible();
    assert.deepEqual(errors, []);
    console.log('Passed Admin guidance, exact review link, Super Admin approval, cancel, confirmed publication, and the anonymous staging article.');
} catch (error) {
    console.error('Article staging verification failed at:', step, '-', error.name);
    if (error.name === 'AssertionError') console.error(String(error.message).split('\n')[0]);
    process.exitCode = 1;
} finally {
    await browser.close();
}
