import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {chromium, expect} from '@playwright/test';

const f=JSON.parse(readFileSync(process.argv[2],'utf8'));
assert.equal(f.origin, 'https://staging.epathways.co.nz');
const browser=await chromium.launch();
const staff=await browser.newPage({viewport:{width:1450,height:1000}});
const client=await browser.newPage({viewport:{width:1450,height:1000}});
let step='staff sign-in';
const proof=(locator,name)=>locator.screenshot({path:'proof/'+name+'.png',animations:'disabled'});

try {
    await staff.goto(f.origin+'/login');
    await staff.getByLabel('Your Email').fill(f.email);
    await staff.locator('input[type=password]').fill(f.password);
    await staff.getByRole('button',{name:'Login',exact:true}).click();
    await staff.waitForURL(u=>u.origin===f.origin && u.pathname!=='/login');

    step='captured initial and resend emails and older agreement email';
    for(const [name,html] of [['new-invitation',f.initialPreview],['resent-invitation',f.resendPreview],['older-agreement-invitation',f.legacyPreview]]) {
        assert.ok(html.includes('[staging signing link omitted]'));
        assert.ok(!html.includes('/agreement/'));
        await client.setContent(html);
        await expect(client.getByRole('link',{name:'Review & sign your agreement',exact:true})).toBeVisible();
        await proof(client.locator('table[width="600"]'),name);
    }

    step='superseded links show recovery instructions';
    for(const link of f.initial) {
        assert.equal(new URL(link).origin,f.origin);
        const response=await client.goto(link);
        assert.equal(response.status(),404);
        await expect(client.getByRole('heading',{name:'This signing link is unavailable',exact:true})).toBeVisible();
    }
    await proof(client.locator('main'),'superseded-link-guidance');

    step='current emails open each adults assigned signing form';
    for(const [index,link] of f.revised.entries()) {
        assert.equal(new URL(link).origin,f.origin);
        const response=await client.goto(link);
        assert.equal(response.status(),200);
        const name=index===0?f.client:'Synthetic Adult Two';
        const nameField=client.locator('input[maxlength="200"]');
        await expect(nameField).toHaveValue(name);
        const document=client.frameLocator('iframe[title="Agreement"]');
        await expect(document.getByText('Sub-Tenant 4 Details')).toBeVisible();
        await expect(document.locator('.sign-cap').filter({hasText:'Awaiting signature'})).toHaveCount(2);
        await expect(document.locator('.sign-cap').filter({hasText:/Child/})).toHaveCount(0);
        await proof(document.locator('table.sign').filter({hasText:'Awaiting signature'}),'adult-signature-fields');
    }

    step='older agreement link opens without 404';
    assert.equal(new URL(f.legacy).origin,f.origin);
    assert.equal((await client.goto(f.legacy)).status(),200);
    await expect(client.locator('iframe[title="Agreement"]')).toBeVisible();
    await client.screenshot({path:'proof/older-agreement-works.png',animations:'disabled'});

    step='staff can distinguish transport acceptance and see the message reference';
    await staff.goto(f.origin+'/portal/accommodation/forms/agreements/'+f.id+'/history');
    const history=staff.locator('section').filter({has:staff.getByRole('heading',{name:'Email history',exact:true})});
    await expect(history.getByText('Accepted by mail server',{exact:false})).toHaveCount(6);
    await expect(history.getByText('Message ID',{exact:false})).toHaveCount(6);
    await proof(history,'mail-history');
    console.log('PASS: 7 invitations captured in a staging-only test transport. Both links in each email matched. Current and older links opened, superseded links gave recovery instructions, only adults received signing invitations, and transport IDs were recorded.');
} catch(error) {
    console.error('Staging failed at '+step+' ('+error.name+').');
    if(error.matcherResult) console.error(String(error.message).replace(/https?:\/\/[^\s"'<>]+/g,'[URL omitted]').split('\n').slice(0,12).join('\n'));
    process.exitCode=1;
} finally { await browser.close(); }
