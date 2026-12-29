import { useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import axios from 'axios';
import { toast } from 'sonner';

const inputClass = 'mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm';
const sources = { free: 'Free Assessment', resident: 'Resident', work: 'Work', student: 'Student', visitor: 'Visitor', family: 'Family' };

export default function CaseVifActions({ leadId, targets }) {
    const [mode, setMode] = useState(null);
    return (
        <>
            <div className="flex flex-wrap gap-2">
                <button type="button" className="rounded-lg bg-teal-700 px-3 py-2 text-sm font-semibold text-white" onClick={() => setMode('request')}>Request VIF</button>
                <button type="button" className="rounded-lg border border-gray-300 px-3 py-2 text-sm font-semibold" onClick={() => setMode('link')}>Link submitted VIF</button>
            </div>
            {mode && <VifDialog leadId={leadId} targets={targets} mode={mode} onClose={() => setMode(null)} />}
        </>
    );
}

function VifDialog({ leadId, targets, mode, onClose }) {
    const dialog = useRef(null);
    const [index, setIndex] = useState(0);
    const [recipient, setRecipient] = useState(targets[0].email || '');
    const [type, setType] = useState(targets[0].form_type);
    const [reference, setReference] = useState('');
    const [review, setReview] = useState(null);
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);
    const target = targets[index];
    const isRequest = mode === 'request';
    const title = isRequest ? 'Request VIF' : 'Link submitted VIF';
    const base = `/portal/immigration/cases/${leadId}/vif`;

    useEffect(() => { dialog.current.showModal(); }, []);

    const reportError = (errors) => setError(Object.values(errors || {}).flat()[0] || 'Could not complete the VIF action.');
    const submit = async (event) => {
        event.preventDefault();
        setBusy(true);
        setError('');
        const scope = { dependent_id: target.dependent_id, visa_type_id: target.visa_type_id };
        const selection = { ...scope, source_type: type, reference };
        if (!isRequest && !review) {
            try {
                const response = await axios.post(`${base}/review`, selection);
                setReview(response.data);
            } catch (failure) {
                reportError(failure.response?.data?.errors);
            } finally {
                setBusy(false);
            }
            return;
        }
        router.post(`${base}/${mode}`, isRequest ? { ...scope, recipient } : { ...selection, confirmed: true }, {
            preserveScroll: true,
            onSuccess: () => { toast.success(isRequest ? 'Private VIF link sent' : 'Submitted VIF linked'); onClose(); },
            onError: reportError,
            onFinish: () => setBusy(false),
        });
    };

    return (
        <dialog ref={dialog} aria-label={title} onCancel={(event) => { event.preventDefault(); if (!busy) onClose(); }}
            className="m-auto w-full max-w-lg rounded-2xl p-0 shadow-xl backdrop:bg-black/40">
            <form onSubmit={submit} className="space-y-4 p-6">
                <h2 className="text-lg font-bold text-gray-900">{title}</h2>
                <fieldset disabled={busy} className="space-y-3">
                    <label className="block text-sm font-semibold">Applicant and visa application
                        <select className={inputClass} value={index} onChange={(event) => {
                            const next = Number(event.target.value);
                            setIndex(next);
                            setRecipient(targets[next].email || '');
                            setType(targets[next].form_type);
                            setReview(null);
                        }}>
                            {targets.map((item, key) => <option key={item.dependent_id ?? 'principal'} value={key}>
                                {item.applicant || 'Unnamed applicant'} · {item.visa}
                            </option>)}
                        </select>
                    </label>
                    {isRequest ? (
                        <>
                            <label className="block text-sm font-semibold">Recipient email
                                <input className={inputClass} type="email" required value={recipient} readOnly={Boolean(target.email)} onChange={(event) => setRecipient(event.target.value)} />
                            </label>
                            <p className="text-sm text-gray-600">The private link expires after 7 days. The recipient can submit the form without a portal account.</p>
                        </>
                    ) : (
                        <>
                            <label className="block text-sm font-semibold">Assessment type
                                <select className={inputClass} value={type} onChange={(event) => { setType(event.target.value); setReview(null); }}>
                                    {Object.entries(sources).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
                                </select>
                            </label>
                            <label className="block text-sm font-semibold">Assessment reference
                                <input className={inputClass} required maxLength={120} value={reference} onChange={(event) => { setReference(event.target.value); setReview(null); }} />
                            </label>
                            {review && <section aria-label="Review assessment link" className="rounded-lg border border-teal-200 bg-teal-50 p-3 text-sm text-gray-800">
                                <p className="font-semibold">{review.applicant} · {review.reference}</p>
                                {review.submitted_at && <p>Submitted {review.submitted_at}</p>}
                                <p>Link to {review.target.applicant} · {review.target.visa}</p>
                            </section>}
                        </>
                    )}
                </fieldset>
                {error && <p role="alert" className="text-sm text-red-700">{error}</p>}
                <div className="flex justify-end gap-2">
                    <button type="button" className="rounded-lg px-3 py-2 text-sm" disabled={busy} onClick={onClose}>Cancel</button>
                    <button type="submit" className="rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50" disabled={busy}>
                        {isRequest ? 'Send private link' : review ? 'Confirm and link' : 'Review VIF'}
                    </button>
                </div>
            </form>
        </dialog>
    );
}
