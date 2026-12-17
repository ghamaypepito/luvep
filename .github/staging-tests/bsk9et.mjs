import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync } from 'node:fs';
import { chromium, expect } from '@playwright/test';

const run = process.env.QA_RUN;
assert.match(run, /^\d+-\d+$/);
const origin = 'https://staging.epathways.co.nz';
const path = '/portal/education/compose';
const source = readFileSync('.github/staging-tests/bsk9et.php');
const hash = (file) => createHash('sha256').update(readFileSync(file)).digest('hex');
const revisions = {
    QA_CONTROLLER: hash('app/Http/Controllers/ComposeController.php'),
    QA_SENDER: hash('app/Services/CommunicationService.php'),
    QA_LISTENER: hash('app/Listeners/MarkMessageLogSent.php'),
    QA_VIEW: hash('resources/js/components/email/ComposeView.jsx'),
};

function fixture(mode, withCopy = false) {
    const vars = Object.entries(revisions).map(([name, value]) => name + '=' + value).join(' ');
    const command = 'cd /var/www/epathways-staging && QA_RUN=' + run + ' QA_MODE=' + mode
        + ' QA_COPY=' + (withCopy ? '1' : '0') + ' ' + vars + ' php';
    for (let attempt = 1; ; attempt++) {
        try {
            const output = execFileSync('ssh', [
                '-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=15',
                process.env.STAGING_SSH_USER + '@' + process.env.STAGING_SSH_HOST, command,
            ], { input: source, encoding: 'utf8', stdio: ['pipe', 'pipe', 'inherit'] });
            return JSON.parse(output);
        } catch (error) {
            if (error.status !== 255 || attempt === 3) throw new Error('Staging fixture failed during ' + mode);
        }
    }
}

let browser;
let step = 'setup';
try {
    const setup = fixture('setup');
    assert.equal(setup.origin, origin);
    mkdirSync('proof', { recursive: true });
    browser = await chromium.launch();
    const page = await browser.newPage({ viewport: { width: 1460, height: 960 } });
    const proof = await browser.newPage({ viewport: { width: 900, height: 960 } });
    step = 'Education login';
    await page.goto(origin + '/login');
    await page.getByLabel('Your Email').fill(setup.email);
    await page.locator('input[type=password]').fill(setup.password);
    await page.getByRole('button', { name: 'Login', exact: true }).click();
    await page.waitForURL(url => url.pathname !== '/login');

    for (const withCopy of [false, true]) {
        const variant = withCopy ? 'with-cc' : 'blank-cc';
        step = variant + ' draft';
        await page.goto(origin + path);
        const recipient = page.getByPlaceholder('Type a name to find a lead, or an email address…');
        await recipient.fill(setup.recipient);
        await recipient.press('Enter');
        const ccField = page.getByPlaceholder('Separate email addresses with commas');
        if (withCopy) await ccField.fill(setup.copy);
        await page.locator('main select').filter({ has: page.locator('option[value="' + setup.template + '"]') })
            .selectOption(String(setup.template));
        await expect(page.getByPlaceholder('Subject', { exact: true })).toHaveValue(setup.subject);
        await page.screenshot({
            path: 'proof/compose-' + variant + '.png',
            maskColor: '#eef1f3',
            mask: [page.locator('aside button').filter({ hasNotText: /^New$/ }).filter({ has: page.locator('p') })],
        });

        step = variant + ' submission payload';
        const posted = page.waitForRequest(origin + path + '/send');
        // Capture the actual browser payload. The staging controller test below uses an isolated mail transport.
        await page.route(origin + path + '/send', route => route.abort());
        await page.getByRole('button', { name: 'Send', exact: true }).click();
        const request = await posted;
        const form = await new Response(request.postDataBuffer(), {
            headers: { 'Content-Type': request.headers()['content-type'] },
        }).formData();
        assert.deepEqual(form.getAll('emails[]'), [setup.recipient]);
        assert.deepEqual(form.getAll('cc[]'), withCopy ? [setup.copy] : []);
        assert.equal(form.get('template_id'), String(setup.template));
        await page.unroute(origin + path + '/send');

        step = variant + ' rendered mail';
        const mail = fixture('mail', withCopy);
        assert.deepEqual(mail.to, [setup.recipient]);
        assert.deepEqual(mail.cc, withCopy ? [setup.copy] : []);
        await proof.setContent(mail.html);
        await proof.evaluate(({ subject, to, cc }) => {
            const header = document.createElement('div');
            header.style.cssText = 'box-sizing:border-box;width:600px;margin:20px auto 0;background:white;border:1px solid #d7dedb;padding:16px 20px;font:14px/1.55 system-ui;color:#20342a;border-radius:8px';
            for (const value of ['STAGING · EDUCATION COMPOSE', subject, 'To: ' + to.join(', '), 'CC: ' + (cc.join(', ') || '(blank)')]) {
                const line = document.createElement('div');
                line.textContent = value;
                header.append(line);
            }
            document.body.prepend(header);
        }, mail);
        for (const name of ['EP', 'Book your free consultation with EP']) {
            const img = proof.getByAltText(name, { exact: true });
            await expect(img).toBeVisible();
            await expect.poll(() => img.evaluate(node => node.naturalWidth)).toBeGreaterThan(0);
        }
        await proof.screenshot({ path: 'proof/rendered-email-' + variant + '.png', fullPage: true });
    }
    console.log('PASS: Education Composer payloads, staging mail envelopes, banner, CTA, and transport acceptance with and without CC.');
} catch (error) {
    console.error('Staging check failed during ' + step + ': ' + error.name);
    process.exitCode = 1;
} finally {
    await browser?.close();
    try {
        fixture('cleanup');
    } catch {
        console.error('Staging QA cleanup failed.');
        process.exitCode = 1;
    }
}
