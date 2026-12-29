import React, { useState } from 'react';
import { Head, Link } from '@inertiajs/react';
import axios from 'axios';

const field = 'w-full rounded-lg border border-gray-300 px-3 py-3 text-sm focus:outline-none focus:ring-2 focus:ring-[#436235]';
export default function GhlConnectors({ connection: initial, unifiedCrm }) {
    const [connection, setConnection] = useState(initial);
    const [token, setToken] = useState('');
    const [remove, setRemove] = useState(false);
    const [busy, setBusy] = useState('');
    const [message, setMessage] = useState(null);
    const [accounts, setAccounts] = useState([]);
    const [errors, setErrors] = useState({});
    const dirty = token !== '' || remove;
    async function save(event) {
        event.preventDefault(); setBusy('save'); setErrors({}); setMessage(null);
        try {
            const { data } = await axios.post('/admin/marketing-connectors', { ghl_api_token: token, remove_saved_token: remove });
            setConnection(data.connection); setToken(''); setRemove(false); setAccounts([]);
            setMessage({ ok: true, text: data.message });
        } catch (error) {
            setErrors(error.response?.data?.errors || {});
            setMessage({ ok: false, text: 'Could not save. Check the credential field and try again.' });
        } finally { setBusy(''); }
    }
    async function test() {
        setBusy('test'); setMessage(null);
        try {
            const { data } = await axios.post('/admin/marketing-connectors/test');
            setConnection(data.connection); setAccounts(data.accounts || []);
            setMessage({ ok: true, text: data.message });
        } catch (error) {
            if (error.response?.data?.connection) setConnection(error.response.data.connection);
            setAccounts([]);
            setMessage({ ok: false, text: error.response?.data?.message || 'Could not reach GHL. Try again.' });
        } finally { setBusy(''); }
    }
    return <>
        <Head title="GHL Marketing Connection" />
        <div className="mx-auto max-w-3xl p-4 sm:p-8">
            <Link href="/admin/ai-connectors" className="text-sm font-semibold text-[#436235]">AI Connectors</Link>
            <h1 className="mt-5 text-2xl font-bold text-gray-900">GHL marketing connection</h1>
            <p className="mt-3 text-sm leading-6 text-gray-600">Connect Luvep to the epathways Social Planner. This setup saves your credential securely and verifies account access.</p>
            <div className="mt-6 rounded-lg bg-[#edf2e9] p-5 text-sm text-[#344c29]">
                <p className="font-bold">epathways</p><p className="mt-2 break-all">Location: {connection.location_id}</p>
                <p className="mt-2">{connection.verified ? `Account access verified · ${connection.account_count} social accounts returned` : connection.configured ? 'Credential saved · account access has not been verified' : 'EP-authorized credential needed'}</p>
                {connection.verified_at && <p className="mt-2">Last verified: {new Date(connection.verified_at).toLocaleString()}</p>}
            </div>
            <p className="mt-5 rounded-lg bg-amber-50 p-4 text-sm leading-6 text-amber-900">Publishing, scheduled-post sync and campaign analytics are not enabled by this connection check. Existing Social services stay in place. The new publishing workflow must enforce approved versions before it can send posts to GHL.</p>
            {message && <div role={message.ok ? 'status' : 'alert'} className={`mt-5 rounded-lg p-4 text-sm leading-6 ${message.ok ? 'bg-green-50 text-green-900' : 'bg-red-50 text-red-900'}`}>{message.text}</div>}
            <form onSubmit={save} className="mt-7">
                <label htmlFor="ghl-token" className="mb-2 block text-sm font-bold text-gray-900">{connection.configured ? 'Replace EP GHL access token' : 'EP GHL access token'}</label>
                <input id="ghl-token" type="password" autoComplete="new-password" spellCheck={false} value={token} onChange={event => setToken(event.target.value)} disabled={!!busy} className={field} placeholder={connection.configured ? 'Leave blank to keep the saved token' : 'Paste an epathways-authorized token'} aria-invalid={!!errors.ghl_api_token} aria-describedby="ghl-token-help" />
                {errors.ghl_api_token && <p role="alert" className="mt-2 text-sm text-red-700">{errors.ghl_api_token[0]}</p>}
                <p id="ghl-token-help" className="mt-3 text-sm leading-6 text-gray-600">The token is encrypted on Luvep’s server and never displayed here. Saving does not contact GHL. Verify account access makes a read-only request to EP’s location.</p>
                <p className="mt-3 text-sm leading-6 text-gray-600">Use a sub-account credential with Social Planner account-read access. If that scope is unavailable in Private Integrations, use an authorized OAuth installation. Do not use an ARCHUB credential.</p>
                {connection.configured && <label className="mt-4 flex items-start gap-2 text-sm text-gray-700"><input type="checkbox" checked={remove} onChange={event => setRemove(event.target.checked)} disabled={!!busy} className="mt-1" />Remove the saved credential and clear verification</label>}
                <div className="mt-6 flex flex-wrap gap-3">
                    <button disabled={!!busy || !dirty} className="rounded-lg bg-[#436235] px-5 py-3 text-sm font-bold text-white disabled:opacity-50">{busy === 'save' ? 'Saving…' : 'Save credential'}</button>
                    <button type="button" onClick={test} disabled={!!busy || dirty || !connection.configured} className="rounded-lg border border-gray-300 px-5 py-3 text-sm font-bold text-gray-900 disabled:opacity-50">{busy === 'test' ? 'Verifying…' : 'Verify EP account access'}</button>
                </div>
            </form>
            {unifiedCrm && <UnifiedCrmSetup initial={unifiedCrm} />}
            {accounts.length > 0 && <section className="mt-8"><h2 className="text-lg font-bold text-gray-900">Verified social accounts</h2><ul className="mt-4 space-y-3">{accounts.map(account => <li key={account.id} className="flex flex-wrap justify-between gap-3 rounded-lg bg-white p-4 text-sm"><span className="font-semibold">{account.name}</span><span className="text-gray-600">{account.platform} · {account.active ? 'Active' : 'Inactive'}</span></li>)}</ul></section>}
        </div>
    </>;
}

function UnifiedCrmSetup({ initial }) {
    const [saved, setSaved] = useState(initial);
    const [form, setForm] = useState({
        messages_token: '', staff_token: '', company_id: initial.companyId,
        sender: initial.sender, recipient: initial.recipient,
    });
    const [pending, setPending] = useState(false);
    const [status, setStatus] = useState('');
    const endpoint = '/admin/marketing-connectors/unified-crm';

    async function save(event) {
        event.preventDefault();
        setPending(true);
        setStatus('');
        try {
            const { data } = await axios.post(endpoint, form);
            setSaved(data);
            setForm(current => ({ ...current, messages_token: '', staff_token: '' }));
            setStatus('Unified CRM settings saved.');
        } catch (error) {
            setStatus(error.response?.data?.message || 'Could not save the settings.');
        } finally {
            setPending(false);
        }
    }

    async function verify(kind) {
        setPending(true);
        setStatus('');
        try {
            await axios.post(endpoint + '/verify', { kind });
            setStatus(kind === 'staff' ? 'Staff list access verified.' : 'Conversation list access verified.');
        } catch (error) {
            const code = error.response?.data?.upstreamStatus;
            setStatus(code === 422 ? 'Save the credentials and required account information first.'
                : code ? 'HighLevel read check returned HTTP ' + code + '.' : 'Could not verify the connection.');
        } finally {
            setPending(false);
        }
    }

    const inputs = [
        ['messages_token', 'CRM messages token', 'password', saved.messagesConfigured],
        ['staff_token', 'Staff management token', 'password', saved.staffConfigured],
        ['company_id', 'HighLevel company ID', 'text'],
        ...(saved.personalOnly ? [] : [['sender', 'Approved From address', 'email']]),
        ['recipient', 'Test recipient (optional)', 'email'],
    ];

    return <section className="mt-9 border-t border-gray-200 pt-7">
        <h2 className="text-xl font-bold text-gray-900">Unified CRM connection</h2>
        <p className="mt-2 text-sm text-gray-600">Use sub-account credentials. Set a test recipient to restrict admin email. Leave blank in production to email the selected contact.</p>
        {saved.personalOnly && <p className="mt-3 text-sm font-semibold">Individual @mail.luvep.com senders enabled · Gmail {saved.gmailConfigured ? 'configured' : 'unavailable'}</p>}
        <form className="mt-5 space-y-4" onSubmit={save}>
            {inputs.map(([key, label, type, exists]) => <label key={key} className="block text-sm font-medium">
                {label}{exists ? ' · saved' : ''}
                <input className={field + ' mt-1'} type={type} value={form[key]} disabled={pending}
                    autoComplete={type === 'password' ? 'new-password' : 'off'}
                    placeholder={exists ? 'Leave blank to keep the saved token' : undefined}
                    onChange={event => setForm(current => ({ ...current, [key]: event.target.value }))} />
            </label>)}
            <div className="flex flex-wrap gap-2">
                <button disabled={pending} className="rounded-lg bg-[#436235] px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Save CRM connection</button>
                <button type="button" disabled={pending || !saved.messagesConfigured} onClick={() => verify('messages')}
                    className="rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold disabled:opacity-50">Check conversations</button>
                <button type="button" disabled={pending || !saved.staffConfigured} onClick={() => verify('staff')}
                    className="rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold disabled:opacity-50">Check staff access</button>
            </div>
            {status && <p className="text-sm text-gray-700" role="status">{status}</p>}
        </form>
        {!saved.personalOnly && <EmailImport endpoint={endpoint + '/import'} />}
    </section>;
}

function EmailImport({ endpoint }) {
    const [key, setKey] = useState('');
    const [file, setFile] = useState(null);
    const [result, setResult] = useState('');
    const [busy, setBusy] = useState(false);
    async function submit() {
        setBusy(true);
        setResult('');
        try {
            const { data } = await axios.post(endpoint, key ? { action: 'apply', sealed: (await file.text()).trim() } : { action: 'prepare' });
            if (data.publicKey) {
                setKey(data.publicKey);
            } else {
                setResult('HighLevel verified. Gmail configured. Individual senders confirmed for ' + data.senders + ' active staff.');
                setKey('');
            }
        } catch (error) {
            setKey('');
            setResult(error.response?.data?.message || 'Import failed. Prepare a new key and try again.');
        } finally {
            setFile(null);
            setBusy(false);
        }
    }
    return <details className="mt-6 rounded-xl border border-gray-200 p-4 text-sm space-y-3">
        <summary className="cursor-pointer font-semibold">Import encrypted email configuration</summary>
        <p>Use a trusted LuvEP export to replace CRM credentials for HighLevel and Google OAuth. Each active staff member gets an individual @mail.luvep.com sender. No mailboxes or permissions are transferred.</p>
        {key && <>
            <p>One-time public key · expires in 10 minutes</p>
            <code className="block break-all select-all">{key}</code>
            <label className="block">Encrypted configuration<input type="file" className="block mt-2" disabled={busy} onChange={e => setFile(e.target.files[0])} /></label>
        </>}
        {result && <p role="status">{result}</p>}
        {result.startsWith('HighLevel verified') ? <button className="underline" onClick={() => window.location.reload()}>Refresh settings</button> :
            <button disabled={busy || (!!key && !file)} onClick={submit} className="rounded-lg border px-4 py-2 font-semibold disabled:opacity-50">
                {busy ? 'Working…' : key ? 'Verify and apply configuration' : 'Prepare secure import'}
            </button>}
    </details>;
}
