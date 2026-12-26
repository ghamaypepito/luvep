import { useEffect, useRef, useState } from "react";
import { Head, Link, router, useForm } from "@inertiajs/react";
import axios from "axios";
import { toast } from "sonner";
import Pagination from "@/components/ui/Pagination";
import RowMenu from "@/components/immigration/RowMenu";
import PortalLoginDetailsDialog from "@/components/PortalLoginDetailsDialog";

const actionStyle = "rounded-lg border px-3 py-2 text-sm font-medium hover:bg-gray-50 disabled:opacity-50";
const dateLabel = date => date ? new Date(date).toLocaleString("en-NZ") : "—";

export default function AffiliatePortalInvitations({ invitations }) {
    const [busy, setBusy] = useState(false);
    const [earlyAccess, setEarlyAccess] = useState(null);
    const [credentialRecipients, setCredentialRecipients] = useState(null);
    const [loginDetails, setLoginDetails] = useState(null);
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
                    <td className="px-5 py-4">{invitation.status !== "Unavailable" && <RowMenu label={`Actions for ${invitation.name}`} items={[
                        invitation.approve_url && { key: "approve", label: "Approve and send email", disabled: busy, onClick: () => send(invitation.approve_url) },
                        invitation.early_access_url && { key: "early", label: "Grant Early Access", disabled: busy, onClick: () => setEarlyAccess(invitation) },
                        invitation.sign_in_url && invitation.credential_recipients.some(recipient => recipient.active)
                            && { key: "details", label: "View login details", onClick: () => setLoginDetails(invitation) },
                        invitation.credential_recipients.length > 0 && { key: "credentials", label: "Generate credentials", disabled: busy, onClick: () => setCredentialRecipients(invitation.credential_recipients) },
                        invitation.resend_url && { key: "resend", label: "Resend setup email", disabled: busy, onClick: () => send(invitation.resend_url) },
                        invitation.sign_in_url && { key: "copy", label: "Copy sign-in instructions", onClick: () => copy(invitation) },
                        invitation.profile_url && { key: "profile", label: "View partner profile", href: invitation.profile_url },
                    ].filter(Boolean)} />}</td>
                </tr>)}</tbody>
            </table>
            {!invitations.data.length && <p className="p-8 text-center text-gray-500">No affiliate portal access requests yet.</p>}
        </div>
        <Pagination links={invitations.links} />
        {earlyAccess && <EarlyAccessDialog invitation={earlyAccess} onClose={() => setEarlyAccess(null)} />}
        {loginDetails && <PortalLoginDetailsDialog accounts={loginDetails.credential_recipients.filter(recipient => recipient.active)}
            loginUrl={loginDetails.sign_in_url} onClose={() => setLoginDetails(null)} />}
        {credentialRecipients && <CredentialDialog recipients={credentialRecipients} onClose={() => setCredentialRecipients(null)} />}
    </div>;
}

function CredentialDialog({ recipients, onClose }) {
    const dialog = useRef(null);
    const [selection, setSelection] = useState(0);
    const [confirmed, setConfirmed] = useState(false);
    const [busy, setBusy] = useState(false);
    const [result, setResult] = useState(null);
    const [error, setError] = useState("");
    const [show, setShow] = useState(false);
    const recipient = recipients[selection];

    useEffect(() => {
        const modal = dialog.current;
        const trigger = document.activeElement;
        modal.showModal();
        return () => {
            modal.close();
            if (trigger?.isConnected) trigger.focus();
        };
    }, []);

    async function generate(event) {
        event.preventDefault();
        if (busy || (recipient.requires_confirmation && !confirmed)) return;
        setBusy(true);
        setError("");
        try {
            const { data } = await axios.post(recipient.url, { confirm_reset: confirmed });
            setResult(data);
            router.reload({ only: ["invitations"] });
        } catch (failure) {
            setError(failure.response?.data?.message || "Credentials could not be generated.");
        } finally {
            setBusy(false);
        }
    }

    async function copyCredentials() {
        try {
            await navigator.clipboard.writeText(result.instructions);
            toast.success("Credentials copied.");
        } catch {
            setShow(true);
            setError("Clipboard access is unavailable. Select the message below to copy it.");
        }
    }

    return <dialog ref={dialog} aria-labelledby="affiliate-credentials-title"
        className="mx-auto my-auto w-[calc(100%-2rem)] max-w-lg rounded-xl border bg-white p-6 shadow-xl backdrop:bg-black/40"
        onCancel={event => { event.preventDefault(); if (!busy) onClose(); }}>
        <form onSubmit={generate} className="space-y-4">
            <h2 id="affiliate-credentials-title" className="text-lg font-semibold">{result ? "Login credentials generated" : "Generate credentials"}</h2>
            {result ? <>
                <p role="status" className="text-sm">{result.mail_sent
                    ? `Email sent to ${recipient.email} with a copy to Ma’am Eireen.`
                    : `Email delivery failed for ${recipient.email}. Copy the credentials to share them directly.`}</p>
                <p className="text-sm text-gray-600">Copy the credentials before closing this window.</p>
                {show && <textarea aria-label="Credential message" readOnly value={result.instructions} rows={6}
                    className="w-full rounded-lg border p-3 text-sm" />}
            </> : <>
                <label className="block text-sm font-medium">Recipient
                    <select value={selection} disabled={busy} onChange={event => {
                        setSelection(Number(event.target.value)); setConfirmed(false); setError("");
                    }} className="mt-1 block w-full rounded-lg border px-3 py-2">
                        {recipients.map((item, index) => <option key={item.url} value={index}>{item.name} · {item.email}</option>)}
                    </select>
                </label>
                <p className="text-sm text-gray-600">The generated password works until it is changed or reset.</p>
                {recipient.requires_confirmation && <label className="flex items-start gap-2 text-sm">
                    <input type="checkbox" checked={confirmed} disabled={busy} onChange={event => setConfirmed(event.target.checked)} />
                    Confirm reset of this recipient’s existing password.
                </label>}
            </>}
            {error && <p role="alert" className="text-sm text-red-700">{error}</p>}
            <div className="flex flex-wrap justify-end gap-2">
                <button type="button" className={actionStyle} onClick={onClose} disabled={busy}>{result ? "Close" : "Cancel"}</button>
                {result ? <>
                    <button type="button" className={actionStyle} onClick={() => setShow(!show)}>{show ? "Hide message" : "Show message"}</button>
                    <button type="button" className={actionStyle} onClick={copyCredentials}>Copy credentials</button>
                </> : <button type="submit" className={actionStyle} disabled={busy || (recipient.requires_confirmation && !confirmed)}>Generate and email</button>}
            </div>
        </form>
    </dialog>;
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
