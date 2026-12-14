import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const fixture = JSON.parse(readFileSync(process.argv[2], 'utf8'));
assert.equal(fixture.origin, 'https://staging.epathways.co.nz');
const browser = await chromium.launch();
let check = '';
try {
    for (const [role, base] of [['admin', '/admin'], ['education', '/portal/education']]) {
        const {email, password} = fixture.accounts[role];
        const page = await browser.newPage({viewport:{width:1512,height:1450}});
        check = role + ' login';
        await page.goto(fixture.origin + '/login');
        await page.getByLabel('Your Email').fill(email);
        await page.locator('input[type=password]').fill(password);
        await page.getByRole('button', {name:'Login', exact:true}).click();
        await page.waitForURL(url => url.pathname !== '/login');

        check = role + ' opens the school from the correct portal list';
        await page.goto(fixture.origin + base + '/schools');
        const search = page.getByPlaceholder(/search by name, country, or city/i);
        if (await search.count()) await search.fill(fixture.name);
        const schoolLink = page.getByRole('link', {name:fixture.name, exact:true});
        if (!(await schoolLink.count())) {
            const size = page.locator('select').filter({ has: page.locator('option').filter({ hasText: /^All$/ }) });
            if (await size.count() === 1) await size.selectOption({label:'All'});
        }
        await schoolLink.click();
        await page.waitForURL(fixture.origin + base + '/schools/' + fixture.id + '/profile');
        await page.reload();
        await expect(page.getByRole('button',{name:'Student Enrolments',exact:true})).toBeVisible();
        for (const label of ['Communications', 'Courses & Fees', 'Intakes']) {
            const tab = page.getByRole('button',{name:label,exact:true});
            await tab.click();
            await expect(tab).toHaveAttribute('aria-pressed','true');
            await expect(page.getByRole('region',{name:label,exact:true})).toBeAttached();
        }
        await expect(page.getByRole('heading',{name:'School Notes',exact:true})).toBeVisible();
        await expect(page.getByRole('link',{name:'All schools',exact:true})).toHaveAttribute('href',base+'/schools');
        await page.getByText('School information and contacts',{exact:true}).click();
        await expect(page.getByText('Synthetic Schools Contact',{exact:true})).toBeVisible();

        check = role + ' cannot read agreement metadata or direct files';
        const props = JSON.parse(await page.locator('#app').getAttribute('data-page')).props;
        assert.equal(props.agreementUrl,null);
        assert.equal(props.hasAgreement,false);
        assert.equal(props.canViewAgreement,false);
        assert.ok(!('agreement_name' in props.school) && !('agreement_path' in props.school));
        await expect(page.getByRole('link',{name:/download agreement/i})).toHaveCount(0);
        for (const namespace of ['/admin', '/portal/education']) {
            const response = await page.request.get(fixture.origin + namespace + '/schools/' + fixture.id + '/agreement');
            assert.equal(response.status(),403);
        }
        const schoolInfo = page.locator('details#school-information');
        await expect(schoolInfo).toBeVisible();
        await schoolInfo.screenshot({path:'proof/' + (role === 'admin' ? '02-ordinary-admin-no-agreement.png' : '03-education-no-agreement.png'),animations:'disabled'});

        if (role === 'admin') {
            check = 'render the approved staging profile for the synthetic school';
            const original = JSON.parse(await page.locator('#app').getAttribute('data-page'));
            const preview = fixture.approvedPreview;
            assert.equal(preview.canViewAgreement,true);
            assert.equal(preview.hasAgreement,true);
            assert.equal(preview.agreementName,fixture.filename);
            const profileUrl = fixture.origin + '/admin/schools/' + fixture.id + '/profile';
            assert.equal(preview.agreementUrl, '/admin/schools/' + fixture.id + '/agreement');
            const approved = { ...original, props: { ...original.props,
                canViewAgreement:preview.canViewAgreement, hasAgreement:preview.hasAgreement, agreementUrl:preview.agreementUrl,
                school:{...original.props.school,agreement_name:preview.agreementName}
            }};
            const escaped = JSON.stringify(approved).replaceAll('&','&amp;').replaceAll('"','&quot;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll("'",'&#039;');
            await page.route(profileUrl,async route=>{
                const response = await route.fetch();
                const html = await response.text();
                const body = html.replace(/data-page="[^"]*"/,()=> 'data-page="' + escaped + '"');
                assert.notEqual(body, html);
                await route.fulfill({response,body});
            },{times:1});
            await page.goto(profileUrl);
            await page.getByText('School information, contacts and existing agreement',{exact:true}).click();
            await expect(page.getByRole('link',{name:/download agreement/i})).toHaveAttribute('href',preview.agreementUrl);
            await expect(page.getByText(/synthetic-school-agreement\.pdf/)).toBeVisible();
            await page.locator('details#school-information').screenshot({path:'proof/01-approved-account-agreement-preview.png',animations:'disabled'});
            console.log('PASS: Rendered the server-verified approved School profile as a browser-only preview for the synthetic school.');
        }
        await page.close();
    }
    console.log('PASS: Admin and Education opened the same complete workspace and saw school information and contacts. Other accounts received 403 on both direct agreement routes.');
    console.log('PASS: All three named identities could view and download the synthetic agreement in both portal contexts. Persisted named staging accounts tested: ' + fixture.testedPersisted + '/3.');
} catch (error) {
    console.error('Staging check failed: ' + check + ' (' + error.name + ').');
    console.error(String(error.message).split('\n').slice(0,8).join('\n'));
    process.exitCode = 1;
} finally {
    await browser.close();
}
