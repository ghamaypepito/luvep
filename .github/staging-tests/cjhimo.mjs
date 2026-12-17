import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { chromium } from '@playwright/test';

const php = readFileSync('.github/staging-tests/cjhimo.php').toString('base64');
const script = readFileSync('.github/staging-tests/cjhimo.py', 'utf8').replace('__PHP_BASE64__', php);
const sha = file => createHash('sha256').update(readFileSync(file)).digest('hex');
const job = sha('app/Jobs/SendCampaign.php');
const service = sha('app/Services/CommunicationService.php');
const remote = 'cd /var/www/epathways-staging && QA_JOB=' + job + ' QA_SERVICE=' + service + ' python3 -';
let received;
for (let attempt = 1; ; attempt++) {
    try {
        received = JSON.parse(execFileSync('ssh', [
            '-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=15',
            process.env.VPS_USER + '@' + process.env.VPS_HOST, remote,
        ], { input: script, encoding: 'utf8', stdio: ['pipe', 'pipe', 'inherit'] }));
        break;
    } catch (error) {
        if (error.status !== 255 || attempt === 3) throw new Error('Staging SMTP verification failed.');
    }
}

const escape = value => String(value).replace(/[&<>"']/g, char => (
    { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char]
));
const mailbox = addresses => addresses.map(([name, email]) => name ? name + ' <' + email + '>' : email).join(', ') || 'Absent';
const cards = [];
const names = ['holiday-example', 'second-template', 'blank-reply-to', 'shared-inbox-fallback'];
mkdirSync('proof', { recursive: true });
for (const [index, example] of received.examples.entries()) {
    const email = received.received[index];
    const expectedReply = example.reply_to_email ?? example.fallback;
    const expectedName = example.reply_to_name ?? '';
    assert.equal(email.subject, example.subject);
    assert.deepEqual(email.headers.From, [[example.from_name, example.from_email]]);
    assert.deepEqual(email.headers.To, [['', received.recipient]]);
    assert.deepEqual(email.headers['Reply-To'], expectedReply ? [[expectedName, expectedReply]] : []);
    const replyDestination = email.headers['Reply-To'][0]?.[1] ?? email.headers.From[0][1];
    assert.equal(replyDestination, expectedReply || example.from_email);

    const fields = {
        Subject: email.subject,
        From: mailbox(email.headers.From),
        'Reply-To': mailbox(email.headers['Reply-To']),
        To: mailbox(email.headers.To),
        'Reply destination': replyDestination,
    };
    const cells = Object.entries(fields).map(([key, value]) => '<dt>' + escape(key) + '</dt><dd>' + escape(value) + '</dd>').join('');
    const sendType = example.scheduled ? 'Scheduled campaign job' : 'Send now';
    cards.push('<section><header><h2>' + escape(example.label) + '</h2><span>' + sendType + '</span></header><dl>' + cells + '</dl></section>');
    writeFileSync('proof/' + names[index] + '-headers.txt', Buffer.from(email.source, 'base64'));
}

const html = content => '<!doctype html><meta charset="utf-8"><style>' +
    'body{margin:32px auto;width:1040px;background:#f3f6f5;color:#192b27;font:17px system-ui,sans-serif}' +
    'h1{font-size:32px;margin:0 0 7px}p{margin:0 0 22px;color:#49655e}' +
    'section{background:#fff;border:1px solid #d6e1de;border-radius:12px;margin:15px 0;padding:18px 22px}' +
    'header{display:flex;justify-content:space-between;align-items:center;gap:16px;border-bottom:1px solid #e6eeec;padding-bottom:12px}' +
    'h2{font-size:20px;margin:0}header span{color:#1f5b49;font-size:15px}' +
    'dl{display:grid;grid-template-columns:155px 1fr;gap:8px 10px;margin:15px 0 0}' +
    'dt{color:#47615b}dd{margin:0;overflow-wrap:anywhere}dd:nth-of-type(3){font-weight:650;color:#165943}</style>' +
    '<h1>Bulk Mail received headers</h1><p>TKT-CJHIMO · Staging SMTP test inbox</p>' + content;

const browser = await chromium.launch();
try {
    const page = await browser.newPage({ viewport: { width: 1120, height: 950 } });
    await page.setContent(html(cards.join('')));
    await page.screenshot({ path: 'proof/received-headers.png', fullPage: true });
    for (const [index, card] of cards.entries()) {
        await page.setContent(html(card));
        await page.locator('section').screenshot({ path: 'proof/' + names[index] + '.png' });
    }
} finally {
    await browser.close();
}

console.log('PASS: Staging SMTP received all four Bulk Mail messages. Both custom Reply-To settings, both blank-field fallbacks, From, recipient, and reply routing matched expectations.');
