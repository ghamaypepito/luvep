import { useId, useState } from 'react';
import { router } from '@inertiajs/react';
import axios from 'axios';

const inputClass = 'w-full rounded-lg border border-gray-300 px-3 py-2 text-sm';
const buttonClass = 'rounded-lg border border-gray-300 px-3 py-2 text-sm font-semibold disabled:opacity-50';

export default function ProofLinkCorrection({ options, leadId, proofId, busy, setBusy, onSaved, money }) {
    const id = useId();
    const [editing, setEditing] = useState(false);
    const [receipt, setReceipt] = useState('');
    const [reason, setReason] = useState('');
    const [message, setMessage] = useState('');
    const [error, setError] = useState('');
    const label = payment => [payment.reference || 'Payment', money(payment.amount, payment.currency), payment.paid_at].filter(Boolean).join(' · ');

    const closeEditor = () => {
        setEditing(false);
        setReceipt('');
        setReason('');
        setError('');
    };

    const save = async event => {
        event.preventDefault();
        if (busy || !receipt || !reason.trim()) return;
        setBusy(true);
        setError('');
        try {
            const { data } = await axios.patch(`/clients/${leadId}/payment-proofs/${proofId}/payment-link`, {
                current_receipt: options.relink.current, receipt, reason: reason.trim(),
            });
            onSaved(data);
            closeEditor();
            setMessage('Payment link corrected.');
            router.reload();
        } catch (failure) {
            const errors = failure.response?.data?.errors;
            setError(errors?.receipt?.[0] || errors?.reason?.[0] || 'Could not correct the payment link. Reopen the proof to check its current link.');
        } finally {
            setBusy(false);
        }
    };

    return <section className="space-y-3 border-t border-gray-200 pt-4" aria-label="Payment link correction">
        {message && <p role="status" className="text-sm text-emerald-700">{message}</p>}
        {!editing && <button type="button" disabled={!options.relink.receipts.length} className={buttonClass}
            onClick={() => { setEditing(true); setMessage(''); }}>Correct payment link</button>}
        {!options.relink.receipts.length && <p className="text-xs text-gray-600">This invoice has no other confirmed receipt to link.</p>}
        {editing && <form onSubmit={save} className="space-y-3 rounded-lg border border-gray-200 p-3" aria-busy={busy}>
            <p className="text-sm"><strong>Current receipt</strong><br />{label(options.review)}</p>
            <div className="space-y-1"><label htmlFor={`${id}-receipt`} className="block text-sm font-medium">Replacement receipt</label>
                <select id={`${id}-receipt`} className={inputClass} required disabled={busy} value={receipt} onChange={event => setReceipt(event.target.value)}>
                    <option value="">Choose a confirmed receipt</option>
                    {options.relink.receipts.map(item => <option key={item.id} value={item.id}>{label(item)}</option>)}
                </select></div>
            <div className="space-y-1"><label htmlFor={`${id}-reason`} className="block text-sm font-medium">Reason for correction</label>
                <textarea id={`${id}-reason`} className={inputClass} required maxLength={500} disabled={busy} value={reason} onChange={event => setReason(event.target.value)} /></div>
            <p className="text-xs text-gray-600">This moves the proof to the selected receipt and records the correction in the audit history.</p>
            {error && <p role="alert" className="text-sm text-rose-700">{error}</p>}
            <div className="flex flex-wrap justify-end gap-2">
                <button type="button" disabled={busy} onClick={closeEditor} className={buttonClass}>Cancel correction</button>
                <button type="submit" disabled={busy || !receipt || !reason.trim()}
                    className="rounded-lg bg-emerald-600 px-3 py-2 text-sm font-semibold text-white disabled:opacity-50">Confirm relink</button>
            </div>
        </form>}
        {options.relink.history.length > 0 && <section className="space-y-2" aria-label="Payment link audit history">
            <h3 className="text-sm font-semibold">Payment link history</h3>
            <ul className="space-y-2">{options.relink.history.map(event => <li key={event.id} className="break-words rounded-lg bg-gray-50 p-3 text-xs text-gray-700">
                <p className="font-semibold">{event.actor} · {new Date(event.at).toLocaleString('en-NZ')}</p>
                <p>From {label(event.before)}</p>
                <p>To {label(event.after)}</p>
                <p className="mt-1">{event.reason}</p>
            </li>)}</ul>
        </section>}
    </section>;
}
