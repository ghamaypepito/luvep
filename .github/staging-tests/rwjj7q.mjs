import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const { origin, staffEmail, password, cases } = JSON.parse(readFileSync(process.argv[2], 'utf8'));
assert.equal(origin, 'https://staging.epathways.co.nz');
const browser = await chromium.launch();

try {
    const page = await browser.newPage({ baseURL: origin, viewport: { width: 1500, height: 1200 } });
    page.setDefaultTimeout(15000);
    await page.goto('/login');
    await page.locator('#email').fill(staffEmail);
    await page.locator('#password').fill(password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');

    const nationality = page.getByRole('combobox', { name: /^Nationality/ });
    const residence = page.getByRole('combobox', { name: 'Country of residence', exact: true });
    const citizenship = page.getByRole('combobox', { name: 'Citizenship', exact: true });
    const passport = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Nationality & passport' }) });
    const openCase = async (id) => {
        await page.goto('/portal/immigration/cases/' + id + '/profile?tab=personal');
        await expect(nationality).toBeVisible();
    };
    const saved = async (action) => {
        const [response] = await Promise.all([
            page.waitForResponse(response => response.url().endsWith('/personal') && response.request().method() === 'POST'),
            action(),
        ]);
        assert.ok([302, 303].includes(response.status()), "Expected the Personal form to redirect after saving.");
        const version = response.request().headers()['x-inertia-version'];
        assert.ok(version, 'The form saves using Inertia asset versioning.');
        const result = await page.request.get(response.headers().location, {
            headers: { 'X-Inertia': 'true', 'X-Inertia-Version': version, Accept: 'text/html, application/xhtml+xml' },
        });
        assert.equal(result.status(), 200);
        const { props } = await result.json();
        assert.deepEqual(props.errors, {}, 'The Personal editor should save without validation errors.');
        return props.lead;
    };
    const option = (name) => page.getByRole('option', { name, exact: true });

    await openCase(cases[0]);
    await expect(nationality).toHaveValue('');
    await expect(residence).toHaveValue('');
    const nationalityArrow = passport.getByRole('button', { name: 'Toggle options' }).first();
    await nationalityArrow.click();
    await expect(nationality).toHaveAttribute('aria-expanded', 'true');
    await expect(option('Zimbabwean')).toHaveCount(1);
    await nationality.fill('ind');
    await expect(option('Indian')).toBeVisible();
    await passport.screenshot({ path: 'proof/01-nationality-dropdown.png' });
    const nationalitySaved = await saved(() => nationality.press('Enter'));
    assert.equal(nationalitySaved.citizenship, 'Indian');
    await expect(citizenship).toHaveValue('Indian');

    await residence.click();
    await expect(page.getByRole('listbox').getByRole('option')).toHaveCount(250);
    await residence.fill('new');
    await expect(option('New Zealand')).toBeVisible();
    await passport.screenshot({ path: 'proof/02-residence-dropdown.png' });
    const residenceSaved = await saved(() => option('New Zealand').click());
    assert.equal(residenceSaved.residence_country, 'New Zealand');

    await openCase(cases[0]);
    await expect(nationality).toHaveValue('Indian');
    await expect(residence).toHaveValue('New Zealand');
    await passport.screenshot({ path: 'proof/03-saved-selections.png' });
    await nationality.fill('Unlisted nationality');
    await expect(page.getByText('No matching options.', { exact: true })).toBeVisible();
    await nationality.press('Enter');
    await nationality.press('Escape');
    await expect(nationality).toHaveValue('Indian');
    console.log('Verified searchable dropdowns, keyboard and pointer selection, persistence, and no custom option.');

    await openCase(cases[1]);
    await expect(nationality).toHaveValue('Indian');
    await expect(residence).toHaveValue('New Zealand');
    const details = await saved(() => passport.getByPlaceholder('Not supplied').first().fill('QA-RECOGNIZED'));
    assert.equal(details.citizenship, 'Indian');
    assert.equal(details.residence_country, 'New Zealand');

    await openCase(cases[2]);
    await expect(nationality).toHaveValue('Legacy nationality');
    await expect(residence).toHaveValue('Undetermined');
    await expect(passport.getByText('Choose a standard option to replace the saved value.')).toHaveCount(2);
    await saved(() => passport.getByPlaceholder('Not supplied').first().fill('QA-LEGACY'));
    await openCase(cases[2]);
    await expect(nationality).toHaveValue('Legacy nationality');
    await expect(residence).toHaveValue('Undetermined');
    await passport.screenshot({ path: 'proof/04-preserved-legacy-values.png' });
    await nationality.fill('filipino');
    await saved(() => option('Filipino').click());
    await residence.click();
    await saved(() => option('Clear selection').click());
    await openCase(cases[2]);
    await expect(nationality).toHaveValue('Filipino');
    await expect(residence).toHaveValue('');
    console.log('Verified standard formatting for known saved variants and preservation, replacement, and clearing for legacy values.');
} finally {
    await browser.close();
}
