import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {mkdirSync, readFileSync} from 'node:fs';
import {chromium, expect} from '@playwright/test';

const f = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const browser = await chromium.launch();
const staff = await browser.newPage({ viewport: {width: 1536, height: 950} });
const adults = await Promise.all([browser.newPage({viewport: {width: 1450, height: 950}}),
    browser.newPage({viewport: {width: 1450, height: 950}})]);
mkdirSync('proof', {recursive: true});
const base = f.origin + '/portal/accommodation/forms/agreements';
const privateState = () => JSON.parse(execFileSync('bash', [process.argv[3], 'state'], {encoding: 'utf8', timeout: 25000}));
const proof = (locator, name) => locator.screenshot({path: 'proof/'+name+'.png', animations: 'disabled'});
const safePage = (page, name) => page.screenshot({path: 'proof/'+name+'.png', animations: 'disabled'});
const adultNames = [f.client, 'Synthetic Adult Two'];

try {
    await staff.goto(f.origin+'/login');
    await staff.getByLabel('Your Email').fill(f.email);
    await staff.locator('input[type=password]').fill(f.password);
    await staff.getByRole('button', {name: 'Login', exact: true}).click();
    await staff.waitForURL(url => url.origin === f.origin && url.pathname !== '/login');
    await staff.goto(base);
    await staff.getByRole('button', {name:'Select a client…'}).click();
    await staff.getByPlaceholder('Search clients…').fill(f.client);
    await staff.getByRole('button', {name:new RegExp(f.client)}).click();
    await staff.getByRole('button', {name:'Transient Flatmate'}).click();
    await staff.getByLabel('Property address').selectOption(String(f.property));
    for (let i = 0; i < 3; i++) await staff.getByRole('button', {name:'Add sub-tenant'}).click();
    const people = [
        ['Agreement QA '+f.client.split(' ')[2], 'Adult One', '1980-02-03', f.recipients[0]],
        ['Synthetic', 'Adult Two', '1983-06-07', f.recipients[1]],
        ['Synthetic', 'Child One', '2014-08-09', ''],
        ['Synthetic', 'Child Two', '2018-10-11', ''],
    ];
    for (let i = 0; i < people.length; i++) {
        const group = staff.getByRole('group', {name:'Sub-Tenant '+(i+1),exact:true});
        for (const [j, field] of ['First name','Last name','Date of birth','Email'].entries()) {
            await group.getByLabel(field,{exact:true}).fill(people[i][j]);
        }
    }
    await staff.getByLabel('Commence date').fill('2027-01-11');
    await staff.getByLabel('Move-in date',{exact:true}).fill('2027-01-11');
    await staff.getByLabel('Duration',{exact:true}).fill('2');
    await staff.getByLabel('Duration unit').selectOption('weeks');
    await staff.getByLabel('Weekly rent including utilities').fill('350');
    await staff.getByLabel('Notes / Special Conditions').fill('STAGING QA ONLY. Synthetic record without legal effect.');
    await expect(staff.getByRole('button',{name:'Generate & send'})).toBeEnabled();
    await staff.getByRole('button',{name:'Generate & send'}).click();
    const row = staff.locator('div.flex.flex-wrap.items-center.justify-between').filter({has: staff.getByRole('button',{name:'Edit & resend'})}).filter({hasText:f.client});
    await expect(row).toContainText(adultNames[1]+' · Pending');
    await expect(row).not.toContainText('Child');
    await proof(row,'01-two-adult-signers');

    let current = privateState();
    assert.deepEqual(current.indexes,[0,1]);
    assert.equal(current.version,1);
    const oldLinks = current.links;
    assert.notEqual(oldLinks[0],oldLinks[1]);
    for (let i = 0; i < oldLinks.length; i++) {
        const response = await adults[i].goto(oldLinks[i]);
        assert.equal(response.status(),200);
        await expect(adults[i].locator('input[maxlength="200"]')).toHaveValue(adultNames[i]);
        const frame = adults[i].frameLocator('iframe[title="Agreement"]');
        await expect(frame.getByText('Sub-Tenant 4 Details')).toBeVisible();
        await expect(frame.locator('.sign-cap').filter({hasText:'Awaiting signature'})).toHaveCount(2);
        await expect(frame.locator('.sign-cap').filter({hasText:/Child/})).toHaveCount(0);
    }
    const originalFrame = adults[0].frameLocator('iframe[title="Agreement"]');
    await proof(originalFrame.locator('table.sign').filter({hasText:'Awaiting signature'}),'02-agreement-signature-lines');

    await adults[0].getByRole('checkbox').check();
    await adults[0].getByRole('button',{name:'Sign agreement'}).click();
    await expect(adults[0].getByRole('status').filter({hasText:'Your signature was recorded'})).toBeVisible();
    await staff.reload();
    await expect(row).toContainText(adultNames[0]+' · Signed');
    await expect(row).toContainText(adultNames[1]+' · Pending');
    await proof(row,'03-first-adult-signed');

    await row.getByRole('button',{name:'Edit & resend'}).click();
    await staff.getByLabel('Notes / Special Conditions').fill('STAGING QA ONLY. Revised test agreement.');
    const sendRevision = staff.getByRole('button',{name:'Send revision'});
    await expect(sendRevision).toBeEnabled();
    staff.once('dialog', dialog => dialog.accept());
    await sendRevision.click();
    await expect(row).toContainText('Version 2');
    await expect(row).toContainText(adultNames[0]+' · Pending');
    await expect(row).toContainText(adultNames[1]+' · Pending');
    await proof(row,'04-revision-resets-signatures');

    current=privateState();
    assert.equal(current.historicalVersions,1);
    assert.equal(current.previousSigners[0].signed,true);
    assert.equal(current.version,2);
    for (let i = 0; i < oldLinks.length; i++) {
        assert.notEqual(current.links[i],oldLinks[i]);
        const response = await adults[i].goto(oldLinks[i]);
        assert.equal(response.status(),404);
        await safePage(adults[i],'05-old-link-adult-'+(i+1)+'-expired');
        const revised = await adults[i].goto(current.links[i]);
        assert.equal(revised.status(),200);
        await expect(adults[i].locator('input[maxlength="200"]')).toHaveValue(adultNames[i]);
        await expect(adults[i].frameLocator('iframe[title="Agreement"]').getByText('STAGING QA ONLY. Revised test agreement.')).toBeVisible();
    }
    await row.getByRole('link',{name:'History'}).click();
    await expect(staff.getByRole('heading',{name:'Previous versions'})).toBeVisible();
    await proof(staff.locator('section').filter({has:staff.getByRole('heading',{name:'Previous versions'})}),'06-version-history');

    for (let attempt=0;attempt<24;attempt++) {
        current=privateState();
        assert.equal(current.mailEvents.length,4);
        if (current.mailEvents.includes('failed')) throw new Error('Staging email transport reported a failure.');
        if (current.mailEvents.every(status=>status==='sent')) break;
        await new Promise(resolve=>setTimeout(resolve,5000));
    }
    assert.deepEqual(current.mailEvents,['sent','sent','sent','sent']);
    await staff.reload();
    await proof(staff.locator('section').filter({has:staff.getByRole('heading',{name:'Email history'})}),'07-staging-mail-history');
    console.log('Staging verified: two signer slots, two initial and two revision sends, partial-signature reset, both old links return 404 and both revised links open.');
} catch (error) {
    // Avoid exporting a browser error containing a signed URL or sensitive credentials.
    console.error(String(error.message).replace(/https?:\/\/[^\s"'<>]+/g,'[URL omitted]'));
    process.exitCode=1;
} finally {
    await browser.close();
}
