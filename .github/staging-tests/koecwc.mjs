import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const run = process.env.QA_RUN;
assert.match(run,/^\d+-\d+$/);
const origin = 'https://staging.epathways.co.nz';
const source = readFileSync('.github/staging-tests/koecwc.php');
const hash = createHash('sha256').update(readFileSync('app/Models/EmailBranding.php')).digest('hex');

function fixture(mode) {
    const command = 'cd /var/www/epathways-staging && QA_MODE='+mode+' QA_RUN='+run+' QA_HASH='+hash+' php';
    for (let attempt = 1; ; attempt++) {
        try {
            return JSON.parse(execFileSync('ssh', [
                '-o','StrictHostKeyChecking=accept-new','-o','ConnectTimeout=20',
                process.env.STAGING_SSH_USER+'@'+process.env.STAGING_SSH_HOST,command,
            ],{input:source,encoding:'utf8',stdio:['pipe','pipe','inherit']}));
        } catch (error) {
            if (error.status !== 255 || attempt === 3) throw new Error('Staging fixture failed during '+mode);
        }
    }
}

let browser;
let ready = false;
let step = 'fixture';
try {
    const seed = fixture('setup');
    ready = true;
    mkdirSync('proof',{recursive:true});
    browser = await chromium.launch({channel:'chrome'});
    const page = await browser.newPage({viewport:{width:1570,height:1020}});
    step = 'sign in';
    await page.goto(origin+'/login');
    await page.getByLabel('Your Email').fill(seed.email);
    await page.locator('input[type=password]').fill(seed.password);
    await page.getByRole('button',{name:'Login',exact:true}).click();
    await page.waitForURL(url=>url.pathname!=='/login');
    const url = origin+'/portal/education/email-templates/'+seed.templateId;
    await page.goto(url);
    const branding = page.getByLabel('Branding');
    const preview = page.frameLocator('iframe[title="Email preview"]');
    const openPreview = () => page.getByRole('button',{name:'Preview',exact:true}).click();
    const closePreview = () => page.getByRole('heading',{name:'Email preview',exact:true}).locator('..').getByRole('button').click();
    const original = fixture('inspect');
    assert.equal(original.branding,'education');
    assert.equal(original.body,true);

    step = 'switch branding and check preview';
    await expect(branding).toHaveValue('education');
    await openPreview();
    await expect(preview.getByText('Synthetic email template check')).toBeVisible();
    const originalImageCount = await preview.locator('img').count();
    await closePreview();
    await branding.selectOption({label:'No branding'});
    await expect(branding).toHaveValue('none');
    await branding.scrollIntoViewIfNeeded();
    await page.screenshot({path:'proof/no-branding-setting.png'});
    await openPreview();
    await expect(preview.getByText('Synthetic email template check')).toBeVisible();
    await expect(preview.locator('img')).toHaveCount(0);
    await page.screenshot({path:'proof/no-branding-preview.png'});
    await closePreview();

    step = 'save, reopen, and verify actual email HTML';
    await page.getByRole('button',{name:'Save changes',exact:true}).click();
    await expect.poll(()=>fixture('inspect').branding).toBe('none');
    await page.goto(url);
    await expect(branding).toHaveValue('none');
    await openPreview();
    await expect(preview.getByText('Synthetic email template check')).toBeVisible();
    await expect(preview.locator('img')).toHaveCount(0);
    await closePreview();
    assert.deepEqual(fixture('inspect'),{branding:'none',body:true,banner:false,cta:false});

    step = 'check branded preview again';
    await branding.selectOption({label:'Default EP'});
    await openPreview();
    await expect(preview.locator('img')).not.toHaveCount(0);
    await closePreview();
    await branding.selectOption('education');
    await openPreview();
    await expect(preview.getByText('Synthetic email template check')).toBeVisible();
    await expect(preview.locator('img')).toHaveCount(originalImageCount);
    console.log('Verified No branding in Education Templates, save and reopen, live preview and rendered email. Confirmed Default EP and Education remain selectable.');
} catch(error) {
    throw new Error('Staging check failed at '+step,{cause:error});
} finally {
    try {await browser?.close();} finally {if (ready) fixture('cleanup');}
}
