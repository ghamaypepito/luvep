import { useEffect, useRef, useState } from "react";
import axios from "axios";
import { X } from "lucide-react";

const field = "mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2";
const primary = "rounded-lg bg-slate-900 px-3 py-2 font-semibold text-white disabled:opacity-50";
const money = (currency, value) => new Intl.NumberFormat("en-NZ", { style: "currency", currency, currencyDisplay: "code" }).format(value);

const refundStatuses = {
    requested: "Awaiting approval",
    pending: "Refund pending",
    completed: "Refund recorded",
    declined: "Declined",
};

export default function CaseRefundModal({ row, onClose, onChange }) {
    const dialog = useRef(null);
    const base = "/clients/" + row.case_id + "/payment-refunds";
    const [data, setData] = useState(null);
    const [error, setError] = useState("");
    const [busy, setBusy] = useState(false);
    const [key, setKey] = useState(() => crypto.randomUUID());
    const [selected, setSelected] = useState("");
    const [completing, setCompleting] = useState(null);
    const receipt = data?.receipts.find((entry) => entry.key === selected);
    const report = (exception) => setError(
        Object.values(exception.response?.data?.errors ?? {}).flat()[0] ??
        "Could not update refund details. Please try again."
    );

    const load = async () => {
        const response = await axios.get(base, { params: { currency: row.currency } });
        setData(response.data);
    };

    useEffect(() => {
        dialog.current.showModal();
    }, []);

    useEffect(() => {
        const request = new AbortController();
        axios.get(base, { params: { currency: row.currency }, signal: request.signal })
            .then((response) => setData(response.data))
            .catch((exception) => {
                if (!request.signal.aborted) report(exception);
            });
        return () => request.abort();
    }, [base, row.currency]);

    const save = async (event) => {
        event.preventDefault();
        const form = event.currentTarget;
        const values = new FormData(form);
        setError("");
        setBusy(true);
        try {
            if (completing) {
                await axios.post(base + "/" + completing.id + "/complete", values);
                setCompleting(null);
            } else {
                await axios.post(base, {
                    invoice_id: receipt.invoice_id, receipt: selected, currency: row.currency,
                    amount: values.get("amount"), reason: values.get("reason"), request_key: key,
                });
                setSelected("");
                setKey(crypto.randomUUID());
            }
            form.reset();
            onChange();
            await load();
        } catch (exception) {
            report(exception);
        } finally {
            setBusy(false);
        }
    };

    return <dialog ref={dialog} aria-labelledby="case-refunds-heading" onClose={onClose}
        className="m-auto max-h-[85vh] w-[calc(100%-2rem)] max-w-2xl overflow-y-auto rounded-2xl bg-white p-6 text-sm shadow-xl backdrop:bg-black/40">
        <div className="mb-4 flex items-start justify-between gap-4">
            <div><h2 id="case-refunds-heading" className="text-lg font-bold">Refunds</h2>
                <p className="text-gray-600">{row.case_name} · {row.currency}</p></div>
            <button type="button" aria-label="Close refunds" className="rounded-lg p-2 hover:bg-gray-100" onClick={() => dialog.current.close()}><X size={18} /></button>
        </div>
        {error && <p role="alert" className="mb-3 rounded-lg bg-red-50 p-3 text-red-800">{error}</p>}
        {!data && !error && <p role="status">Loading refunds…</p>}
        {!data && error && <button type="button" className={primary} onClick={() => { setError(""); load().catch(report); }}>Try again</button>}
        {data && <>
            {data.refunds.length > 0 && <ul className="mb-4 divide-y divide-gray-200 rounded-xl border border-gray-200">
                {data.refunds.map((refund) => <li key={refund.id} className="p-3">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <strong>{money(row.currency, refund.amount)} · {refundStatuses[refund.status]}</strong>
                        {refund.status === "pending" && <button type="button" disabled={busy} className="font-semibold underline"
                            onClick={() => { setError(""); setCompleting(refund); }}>Record transfer</button>}
                    </div>
                    <p className="mt-1 whitespace-pre-wrap break-words">{refund.reason}</p>
                    <p className="text-gray-600">
                        {refund.invoice_number} · Submitted {refund.requested_on}{refund.requested_by && " by " + refund.requested_by}
                    </p>
                    {refund.approved_on && <p className="text-gray-600">Approved {refund.approved_on}{refund.approved_by && " by " + refund.approved_by}</p>}
                    {refund.declined_on && <p className="whitespace-pre-wrap break-words text-gray-600">
                        Declined {refund.declined_on}{refund.declined_by && " by " + refund.declined_by}{refund.decline_reason && " · " + refund.decline_reason}
                    </p>}
                    {refund.refunded_on && <p className="break-words text-gray-600">Refund dated {refund.refunded_on}{refund.recorded_by && " · Recorded by " + refund.recorded_by}
                        {refund.transfer_reference && " · " + refund.transfer_reference}</p>}
                    {refund.proof_url && <a className="font-semibold underline" href={refund.proof_url}>Download refund proof</a>}
                </li>)}
            </ul>}
            <form key={completing?.id ?? "new"} onSubmit={save} className="space-y-3">
                {completing ? <>
                    <h3 className="font-bold">Record transfer of {money(row.currency, completing.amount)}</h3>
                    <label className="block">Refund date<input name="refunded_on" type="date" required max={data.today} className={field} /></label>
                    <label className="block">Transfer reference<input name="transfer_reference" maxLength={160} className={field} /></label>
                    <label className="block">Refund proof<input name="proof" type="file" accept=".pdf,.png,.jpg,.jpeg,.webp" className={field} /></label>
                    <p className="text-gray-600">Enter a transfer reference or attach proof after the money has been sent.</p>
                    <div className="flex gap-3">
                        <button disabled={busy} className={primary}>Confirm refund</button>
                        <button type="button" disabled={busy} onClick={() => setCompleting(null)}>Cancel</button>
                    </div>
                </> : data.receipts.length > 0 ? <>
                    <label className="block">Confirmed payment<select required value={selected} onChange={(event) => setSelected(event.target.value)} className={field}>
                        <option value="">Select a payment</option>
                        {data.receipts.map((entry) => <option key={entry.key} value={entry.key}>
                            {entry.invoice_number} · {money(row.currency, entry.amount)}{entry.reference && " · " + entry.reference} · {money(row.currency, entry.available)} available
                        </option>)}
                    </select></label>
                    <label className="block">Refund amount<input name="amount" type="number" required min="0.01" step="0.01" max={receipt?.available} className={field} /></label>
                    <label className="block">Refund reason<textarea name="reason" required maxLength={500} rows={2} className={field} /></label>
                    <button className={primary} disabled={busy || !receipt}>Submit refund request</button>
                </> : <p className="text-gray-600">There is no confirmed payment with an amount available to refund.</p>}
            </form>
        </>}
    </dialog>;
}
