import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const { origin, staffEmail, clientEmail, soloEmail, password, primaryId, pendingId } =
    JSON.parse(readFileSync(process.argv[2], 'utf8'));
assert.equal(origin, 'https://staging.epathways.co.nz');
const browser = await chromium.launch({ channel: 'chromium' });

async function signIn(email) {
    const page = await browser.newPage({ baseURL: origin, viewport: { width: 1440, height: 920 } });
    await page.goto('/login');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');
    return page;
}

try {
    const client = await signIn(clientEmail);
    const verifyForms = async () => {
        await client.goto('/portal/lead/forms');
        await expect(client.getByText(/Visa Assessment.*Primary QA Example/)).toBeVisible();
        await expect(client.getByText(/Visa Assessment.*Approved QA Example/)).toBeVisible();
        await expect(client.getByText(/Visa Assessment.*Pending QA Example/)).toHaveCount(0);
        const response = await client.request.get(`/portal/lead/visa-assessment?case=${pendingId}`);
        assert.equal(response.status(), 404);
    };
    await verifyForms();

    const staff = await signIn(staffEmail);
    await staff.goto('/admin/portal-invitations');
    const reviewUrl = `/admin/leads/${primaryId}/portal-invitation/family-review`;
    const readReview = async () => {
        const response = await staff.request.get(reviewUrl, { headers: { Accept: 'application/json' } });
        assert.ok(response.ok());
        return response.json();
    };
    const before = await readReview();
    const review = async (name, email) => {
        await staff.getByPlaceholder('Search name, email, or lead ID…').fill(email);
        await staff.getByRole('button', { name: `Actions for ${name} QA Example`, exact: true }).click();
        await staff.getByRole('menu').getByRole('button', { name: 'Review family access' }).click();
        return staff.getByRole('dialog', { name: 'Review family access' });
    };
    const mixed = await review('Primary', clientEmail);
    await expect(mixed.getByText(/Primary login · Primary QA Example/)).toBeVisible();
    await expect(mixed.getByText('Approved · Can fill out assessment', { exact: true })).toBeVisible();
    await expect(mixed.getByRole('checkbox', { name: /Pending QA Example.*Needs approval/ })).not.toBeChecked();
    await expect(mixed.getByRole('checkbox')).toHaveCount(1);
    await expect(mixed.getByRole('button', { name: 'Approve family assessments' })).toBeDisabled();
    await mixed.screenshot({ path: 'proof/01-approved-and-needs-approval.png' });
    await mixed.getByRole('button', { name: 'Cancel', exact: true }).click();

    const empty = await review('Solo', soloEmail);
    await expect(empty.getByText('No other cases share this email.', { exact: true })).toBeVisible();
    await empty.screenshot({ path: 'proof/02-no-matching-cases.png' });
    await empty.getByRole('button', { name: 'Cancel', exact: true }).click();
    assert.deepEqual(await readReview(), before);
    await verifyForms();
    console.log('Verified approved and pending rows, empty state, and unchanged client access before and after review.');
} finally {
    await browser.close();
}
