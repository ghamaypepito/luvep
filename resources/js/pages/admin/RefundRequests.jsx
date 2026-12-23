import { Head, Link, router } from "@inertiajs/react";
import { useState } from "react";
import { confirmDialog } from "@/components/ui/ConfirmDialog";

const base = "/admin/refund-requests";
const statuses = {
    requested: { label: "Awaiting approval", style: "bg-amber-50 text-amber-800" },
    pending: { label: "Refund pending", style: "bg-blue-50 text-blue-800" },
    declined: { label: "Declined", style: "bg-rose-50 text-rose-800" },
    completed: { label: "Transfer recorded", style: "bg-emerald-50 text-emerald-800" },
};

export default function RefundRequests({ requests, selectedRefund }) {
    const [working, setWorking] = useState(null);
    const [declining, setDeclining] = useState(null);
    const [reason, setReason] = useState("");
    const [error, setError] = useState("");

    const decide = (refund, action) => {
        if (working) return;
        setWorking(refund.id);
        setError("");
        router.post(base + "/" + refund.id + "/" + action, action === "decline" ? { reason } : {}, {
            preserveScroll: true,
            onSuccess: () => { setDeclining(null); setReason(""); },
            onError: (errors) => setError(errors.reason || errors.refund || "Could not save this decision."),
            onFinish: () => setWorking(null),
        });
    };

    const approve = async (refund) => {
        if (await confirmDialog({ title: "Approve refund request?", message: "The client will receive an approval email.", confirmText: "Approve refund" })) {
            decide(refund, "approve");
        }
    };

    return <main className="mx-auto max-w-5xl space-y-5 px-4 pb-8 pt-4">
        <Head title="Refund requests" />
        <header className="flex flex-wrap items-center justify-between gap-3">
            <h1 className="text-2xl font-bold tracking-tight text-slate-900">Refund requests</h1>
            {selectedRefund && <Link href={base} className="text-sm font-semibold text-blue-700 hover:underline">All refund requests</Link>}
        </header>
        {error && <p role="alert" className="rounded-lg bg-rose-50 p-3 text-sm text-rose-800">{error}</p>}
        {requests.data.length === 0 && <p className="rounded-xl border border-slate-200 bg-white p-6 text-sm text-slate-600">
            {selectedRefund ? "This refund request is unavailable." : "No refund requests are awaiting approval."}
        </p>}
        {requests.data.map((refund) => {
            const status = statuses[refund.status];
            const amount = new Intl.NumberFormat("en-NZ", { style: "currency", currency: refund.currency, currencyDisplay: "code" }).format(refund.amount);
            return <article key={refund.id} className="space-y-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h2 className="font-semibold text-slate-900"><Link href={refund.case_url} className="hover:underline">{refund.case_name || refund.case_reference}</Link></h2>
                        <p className="mt-1 text-xs text-slate-600">{refund.case_reference} · {refund.invoice_reference}</p>
                    </div>
                    <div className="flex items-center gap-3">
                        <strong className="tabular-nums text-slate-900">{amount}</strong>
                        <span className={"rounded-full px-2.5 py-1 text-xs font-semibold " + status.style}>{status.label}</span>
                    </div>
                </div>
                <p className="whitespace-pre-wrap break-words text-sm text-slate-700">{refund.reason}</p>
                <p className="text-xs text-slate-600">Submitted {refund.requested_on}{refund.requested_by && " by " + refund.requested_by}</p>
                {refund.approved_by && <p className="text-xs text-slate-600">Approved by {refund.approved_by}</p>}
                {refund.decline_reason && <p className="whitespace-pre-wrap break-words text-sm text-slate-700">
                    Declined{refund.declined_by && " by " + refund.declined_by} · {refund.decline_reason}
                </p>}
                {refund.status === "requested" && (declining === refund.id ? (
                    <form className="space-y-2" onSubmit={(event) => { event.preventDefault(); decide(refund, "decline"); }}>
                        <label className="block text-sm font-semibold">Reason for declining
                            <textarea autoFocus required maxLength={500} rows={2} value={reason} onChange={(event) => setReason(event.target.value)}
                                className="mt-1 block w-full rounded-lg border border-slate-300 p-2 font-normal" />
                        </label>
                        <div className="flex gap-3">
                            <button disabled={!!working || !reason.trim()} className="rounded-lg bg-rose-700 px-3 py-2 text-sm font-semibold text-white disabled:opacity-50">Decline refund</button>
                            <button type="button" disabled={!!working} onClick={() => { setDeclining(null); setReason(""); setError(""); }} className="text-sm font-semibold">Cancel</button>
                        </div>
                    </form>
                ) : (
                    <div className="flex gap-3">
                        <button type="button" disabled={!!working} onClick={() => approve(refund)} className="rounded-lg bg-slate-900 px-3 py-2 text-sm font-semibold text-white disabled:opacity-50">Approve refund</button>
                        <button type="button" disabled={!!working} onClick={() => { setError(""); setReason(""); setDeclining(refund.id); }} className="rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold text-rose-700 disabled:opacity-50">Decline</button>
                    </div>
                ))}
            </article>;
        })}
        {(requests.prev_page_url || requests.next_page_url) && <nav aria-label="Refund request pages" className="flex justify-between text-sm font-semibold">
            {requests.prev_page_url && <Link href={requests.prev_page_url}>Previous</Link>}
            {requests.next_page_url && <Link href={requests.next_page_url} className="ml-auto">Next</Link>}
        </nav>}
    </main>;
}
