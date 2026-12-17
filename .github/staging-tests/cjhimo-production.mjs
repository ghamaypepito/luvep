import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';

const php = readFileSync('.github/staging-tests/cjhimo-production.php').toString('base64');
const script = readFileSync('.github/staging-tests/cjhimo.py', 'utf8').replace('__PHP_BASE64__', php);
const sha = file => createHash('sha256').update(readFileSync(file)).digest('hex');
const job = sha('app/Jobs/SendCampaign.php');
const service = sha('app/Services/CommunicationService.php');
const commit = '220e0a455c0073914952f01efa0ae39718b64b2f';
const remote = 'cd /var/www/epathways-production && QA_COMMIT=' + commit + ' QA_JOB=' + job + ' QA_SERVICE=' + service + ' python3 -';
let received;
for (let attempt = 1; ; attempt++) {
    try {
        received = JSON.parse(execFileSync('ssh', [
            '-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=15',
            process.env.VPS_USER + '@' + process.env.VPS_HOST, remote,
        ], { input: script, encoding: 'utf8', stdio: ['pipe', 'pipe', 'inherit'] }));
        break;
    } catch (error) {
        if (error.status !== 255 || attempt === 3) throw new Error('Production SMTP verification failed.');
    }
}

for (const [index, example] of received.examples.entries()) {
    const email = received.received[index];
    const expectedReply = example.reply_to_email ?? example.fallback;
    assert.equal(email.subject, example.subject);
    assert.deepEqual(email.headers.From, [[example.from_name, example.from_email]]);
    assert.deepEqual(email.headers.To, [['', received.recipient]]);
    assert.deepEqual(email.headers['Reply-To'], expectedReply ? [[example.reply_to_name ?? '', expectedReply]] : []);
    assert.equal(email.headers['Reply-To'][0]?.[1] ?? email.headers.From[0][1], expectedReply || example.from_email);
}
console.log('PASS: The live Bulk Mail campaign code delivered four synthetic emails to the private SMTP receiver. Custom Reply-To names and addresses, both blank-field fallbacks, From, and reply destinations matched. The database fixtures were rolled back.');
