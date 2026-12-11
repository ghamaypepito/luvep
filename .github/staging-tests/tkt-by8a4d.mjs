import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {mkdirSync, readFileSync} from 'node:fs';
import {chromium, expect} from '@playwright/test';

const f = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const broker = (mode) => execFileSync('bash', [process.argv[3], mode], {encoding: 'utf8', timeout: 65000});
const browser = await chromium.launch();
const staff = await browser.newPage({viewport: {width: 1500, height: 1150}});
const client = await browser.newPage({viewport: {width: 1400, height: 1050}});
const button = (page, name) => page.getByRole('button', {name, exact: true});
const view = (page, name) => page.getByRole('heading', {name, exact: true});
const screenshot = (locator, name) => locator.screenshot({path:'proof/'+name+'.png', animations:'disabled'});
mkdirSync('proof', {recursive:true});

try {
    await staff.goto(f.origin+'/login');
    await staff.getByLabel('Your Email').fill(f.email);
    await staff.locator('input[type=password]').fill(f.password);
    await button(staff,'Login').click();
    await staff.waitForURL(url => url.pathname !== '/login');
    await staff.goto(f.origin+'/admin/programs');
    await button(staff,'Create Program').click();
    await staff.getByPlaceholder('e.g. NZ Diploma in Enrolled Nursing').fill(f.title);
    await staff.locator('select').filter({has:staff.locator('option[value="published"]')}).last().selectOption('published');
    await staff.locator('select').filter({has:staff.locator('option', {hasText:'Level 7'})}).last().selectOption('7');
    await staff.locator('select').filter({has:staff.locator('option[value="bachelors"]')}).last().selectOption('bachelors');
    const fees=['26900','24890','49860'];
    const intakes=['February, July','April, October','September'];
    const campuses=['Dunedin QA','South Campus QA','City Campus QA'];
    const specializations=['Blueprinting QA','Building Methods QA',''];
    for (let index=0; index<3; index++) {
        await button(staff,'Add school').click();
        const row = staff.getByRole('group',{name:'School '+(index+1),exact:true});
        await row.locator('select').selectOption(String(f.schoolIds[index]));
        for (const [label,value] of [['Tuition (NZD)',fees[index]],['Intake',intakes[index]],['Campus / location',campuses[index]],['Specialization (optional)',specializations[index]]]) {
            await row.getByLabel(label,{exact:true}).fill(value);
        }
    }
    await button(staff,'Next: Details').click();
    await button(staff,'Create Program').last().click();
    const search=staff.getByPlaceholder('Search by title or institution...');
    await expect(search).toBeVisible();
    await search.fill(f.title);
    const programRow=staff.getByRole('row').filter({hasText:f.title});
    for (const school of f.schools) await expect(programRow).toContainText(school);
    await screenshot(programRow,'01-programme-list');
    await button(programRow,'Actions').click();
    await button(staff,'Edit').click();
    await expect(view(staff,'Edit Program')).toBeVisible();
    for (let index=0;index<3;index++) {
        const row=staff.getByRole('group',{name:'School '+(index+1),exact:true});
        await expect(row.locator('select')).toHaveValue(String(f.schoolIds[index]));
        await expect(row.getByLabel('Tuition (NZD)',{exact:true})).toHaveValue(new RegExp('^'+fees[index]+'(?:\\.00)?$'));
        await expect(row.getByLabel('Intake',{exact:true})).toHaveValue(intakes[index]);
        await expect(row.getByLabel('Campus / location',{exact:true})).toHaveValue(campuses[index]);
        await expect(row.getByLabel('Specialization (optional)',{exact:true})).toHaveValue(specializations[index]);
    }
    const editor = staff.getByRole('group',{name:'Schools',exact:true});
    await expect(editor.getByText('Primary school',{exact:true})).toHaveCount(0);
    await screenshot(editor,'02-three-saved-school-offerings');

    const pending=JSON.parse(broker('pending'));
    await client.goto(f.origin+'/program-details/'+pending.slug);
    for (const school of f.schools) await expect(client.getByText(school,{exact:true}).first()).toBeVisible();
    const offer = (name) => client.locator('section').filter({has:client.getByRole('heading',{name,exact:true})});
    for (let index=0;index<3;index++) {
        const details=offer(f.schools[index]);
        await expect(details).toContainText(new Intl.NumberFormat('en-NZ').format(Number(fees[index])));
        await expect(details).toContainText(intakes[index]);
        await expect(details).toContainText(campuses[index]);
        if (specializations[index]) await expect(details).toContainText(specializations[index]);
        else await expect(details).not.toContainText('Specialization');
    }
    await screenshot(offer(f.schools[0]).locator('..'),'03-public-programme-overview');

    await staff.goto(f.origin+'/admin/leads/proposals-agreements');
    await button(staff,'New document').click();
    const modal=staff.locator('div.fixed.inset-0').filter({has:view(staff,'New proposal or agreement')});
    await modal.getByPlaceholder('Search name, email or LP ID…').fill(process.env.QA_RUN);
    await modal.getByRole('button',{name:/Synthetic Programme QA/}).filter({hasText:process.env.QA_RUN}).click();
    await modal.locator('select').filter({has:staff.locator('option[value="proposal"]')}).selectOption('proposal');
    const pickerSearch=modal.getByPlaceholder('Search title, school, location or level…');
    await pickerSearch.fill(f.schools[2]);
    const card=modal.getByRole('button').filter({has:staff.getByText(f.title,{exact:true})});
    for (let index=0;index<3;index++) {
        await expect(card).toContainText(f.schools[index]+' – '+campuses[index]);
    }
    await expect(card).not.toContainText(/26900|26,900|Blueprinting|February/);
    await screenshot(card,'04-new-proposal-picker');

    const verifyPath='/program-verification?lead_id='+pending.leadId;
    await staff.goto(f.origin+verifyPath);
    const proposalRow=staff.getByRole('row').filter({hasText:f.title});
    for (let index=0;index<3;index++) {
        await expect(proposalRow.getByRole('cell').first()).toContainText(f.schools[index]);
        await expect(proposalRow.getByRole('cell').nth(1)).toContainText(f.schools[index]+' · '+intakes[index]);
    }
    await expect(proposalRow).not.toContainText(/26900|26,900|Blueprinting|City Campus/);
    await screenshot(proposalRow,'05-pending-proposal-verification');
    await button(staff,'Client preview').click();
    const preview=staff.locator('div.rounded-xl').filter({hasText:f.title}).filter({hasText:f.schools[2]}).last();
    for (let index=0;index<3;index++) {
        await expect(preview).toContainText(f.schools[index]);
        await expect(preview).toContainText(intakes[index]);
    }
    await expect(preview).not.toContainText(/26900|26,900|Blueprinting|City Campus/);
    await screenshot(preview,'06-client-preview');
    await client.goto(f.origin+'/track/'+pending.trackingCode);
    await expect(client.getByText(f.title,{exact:true})).toHaveCount(0);

    const csrf = await staff.locator('meta[name="csrf-token"]').getAttribute('content');
    const response = await staff.request.post(f.origin+'/program-verification/'+pending.leadId+'/approve', {
        headers:{'X-CSRF-TOKEN':csrf, Referer:f.origin+verifyPath}, data:{verify_all:true,send_email:false}, maxRedirects:0,
    });
    assert.equal(response.status(),302);
    await client.reload();
    const single=client.locator('article').filter({hasText:f.singleTitle});
    await expect(single).toBeVisible();
    await expect(single).toContainText(f.schools[0]);
    await screenshot(single,'07-single-school-proposal');
    const mail = await browser.newPage({viewport:{width:900,height:1050}});
    await mail.setContent(broker('email'),{waitUntil:'domcontentloaded'});
    for (const school of f.schools) await expect(mail.getByText(school,{exact:false})).toHaveCount(0);
    await mail.screenshot({path:'proof/08-captured-proposal-email.png',animations:'disabled'});
    console.log('Staging verified the saved school fields, public overview, compact proposal picker and verification, and compatibility with the existing tracker and email.');
} catch(error) {
    console.error(String(error.message).replace(/https?:\/\/[^\s"'<>]+/g,'[URL omitted]').slice(0,1700));
    process.exitCode=1;
} finally {
    await browser.close();
}
