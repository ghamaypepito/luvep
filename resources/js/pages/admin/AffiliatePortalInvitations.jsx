import { useEffect, useRef, useState } from "react";
import { Head, Link, router, useForm } from "@inertiajs/react";
import { toast } from "sonner";
import Pagination from "@/components/ui/Pagination";

const actionStyle = "rounded-lg border px-3 py-2 text-sm font-medium hover:bg-gray-50 disabled:opacity-50";
const dateLabel = date => date ? new Date(date).toLocaleString("en-NZ") : "—";

export default function AffiliatePortalInvitations({ invitations }) {
    const [busy, setBusy] = useState(false);
    const [earlyAccess, setEarlyAccess] = useState(null);
    const send = url => router.post(url, {}, {
        preserveScroll: true,
        onStart: () => setBusy(true),
        onFinish: () => setBusy(false),
        onError: errors => toast.error(errors.error || "The invitation could not be updated."),
    });

    const copy = async invitation => {
        try {
            await navigator.clipboard.writeText([
                "Your EP Affiliate Partner Portal access has been approved.",
                `Sign in: ${invitation.sign_in_url}`,
                `Login email: ${invitation.email}`,
                "Check your inbox for the private link to set your password.",
            ].join("\n"));
            toast.success("Sign-in instructions copied.");
        } catch {
            toast.error("Could not copy the sign-in instructions.");
        }
    };

    return <div className="mx-auto max-w-[1600px] space-y-6 pb-12">
        <Head title="Affiliate Partner Invitations" />
        <Link href="/admin/portal-invitations" className="text-sm font-semibold text-teal-800 underline">Back to Portal Invitations</Link>
        <h1 className="text-2xl font-bold">Affiliate Partner Invitations</h1>
        <p className="text-sm text-gray-600">Approve access after both signatures, or use Grant Early Access for an approved exception.</p>
        <div className="overflow-x-auto rounded-2xl border bg-white">
            <table className="w-full text-left text-sm">
                <thead className="bg-gray-50"><tr>
                    {["Partner", "Status", "Requested by", "Approved by", "Actions"].map(label =>
                        <th className="px-5 py-3" key={label} scope="col">{label}</th>)}
                </tr></thead>
                <tbody>{invitations.data.map(invitation => <tr className="border-t" key={invitation.id}>
                    <td className="px-5 py-4">
                        {invitation.profile_url ? <Link className="font-semibold underline" href={invitation.profile_url}>{invitation.name}</Link> : invitation.name}
                        <div className="text-gray-500">{invitation.email}</div>
                    </td>
                    <td className="px-5 py-4 font-medium">{invitation.status}
                        {invitation.agreement_pending && <div className="mt-1 text-xs font-medium text-amber-800">Early access granted · Agreement pending</div>}
                        {invitation.sent_at && <div className="text-xs font-normal text-gray-500">Email sent {dateLabel(invitation.sent_at)}</div>}
                    </td>
                    <td className="px-5 py-4">{invitation.requested_by || "—"}<div className="text-xs text-gray-500">{dateLabel(invitation.requested_at)}</div></td>
                    <td className="px-5 py-4">
                        {invitation.approved_by || "—"}
                        <div className="text-xs text-gray-500">{dateLabel(invitation.approved_at)}</div>
                        {invitation.early_access_reason && <div className="mt-2 max-w-xs break-words text-xs text-gray-700">
                            <span className="font-semibold">Early access reason</span>
                            <p className="mt-0.5 whitespace-pre-wrap">{invitation.early_access_reason}</p>
                        </div>}
                    </td>
                    <td className="px-5 py-4"><div className="flex flex-wrap gap-2">
                        {invitation.approve_url && <button type="button" className={actionStyle} disabled={busy}
                            onClick={() => send(invitation.approve_url)}>Approve and send email</button>}
                        {invitation.early_access_url && <button type="button" className={actionStyle} disabled={busy}
                            onClick={() => setEarlyAccess(invitation)}>Grant Early Access</button>}
                        {invitation.resend_url && <button type="button" className={actionStyle} disabled={busy}
                            onClick={() => send(invitation.resend_url)}>Resend setup email</button>}
                        {invitation.sign_in_url && <button type="button" className={actionStyle} onClick={() => copy(invitation)}>Copy sign-in instructions</button>}
                    </div></td>
                </tr>)}</tbody>
            </table>
            {!invitations.data.length && <p className="p-8 text-center text-gray-500">No affiliate portal access requests yet.</p>}
        </div>
        <Pagination links={invitations.links} />
        {earlyAccess && <EarlyAccessDialog invitation={earlyAccess} onClose={() => setEarlyAccess(null)} />}
    </div>;
}

function EarlyAccessDialog({ invitation, onClose }) {
    const dialog = useRef(null);
    const { data, setData, post, processing, errors } = useForm({ reason: "" });

    useEffect(() => {
        const modal = dialog.current;
        const trigger = document.activeElement;
        modal.showModal();
        return () => {
            modal.close();
            if (trigger?.isConnected) trigger.focus();
        };
    }, []);

    function submit(event) {
        event.preventDefault();
        post(invitation.early_access_url, { preserveScroll: true, onSuccess: onClose });
    }

    return <dialog ref={dialog} aria-labelledby="early-access-title"
        className="mx-auto my-auto w-[calc(100%-2rem)] max-w-md rounded-xl border bg-white p-6 shadow-xl backdrop:bg-black/40"
        onCancel={event => { event.preventDefault(); if (!processing) onClose(); }}>
        <form onSubmit={submit} className="space-y-4">
            <h2 id="early-access-title" className="text-lg font-semibold">Grant Early Access</h2>
            <p className="text-sm text-gray-700">Send a password setup email to <strong>{invitation.name}</strong> ({invitation.email}) while their agreement is pending.</p>
            <div>
                <label htmlFor="early-access-reason" className="block text-sm font-medium">Reason for early access</label>
                <textarea id="early-access-reason" required maxLength={1000} rows={4} value={data.reason} disabled={processing}
                    onChange={event => setData("reason", event.target.value)}
                    className="mt-1 w-full rounded-lg border border-gray-300 p-2 text-sm" />
                {(errors.reason || errors.error) && <p role="alert" className="mt-1 text-sm text-red-700">{errors.reason || errors.error}</p>}
            </div>
            <div className="flex justify-end gap-2">
                <button type="button" className={actionStyle} onClick={onClose} disabled={processing}>Cancel</button>
                <button type="submit" disabled={processing || !data.reason.trim()}
                    className="rounded-lg bg-teal-800 px-3 py-2 text-sm font-semibold text-white hover:bg-teal-900 disabled:opacity-50">
                    Grant and send setup email
                </button>
            </div>
        </form>
    </dialog>;
}
