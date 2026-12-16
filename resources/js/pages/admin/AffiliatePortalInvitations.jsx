import { useState } from "react";
import { Head, Link, router } from "@inertiajs/react";
import { toast } from "sonner";
import Pagination from "@/components/ui/Pagination";

const actionStyle = "rounded-lg border px-3 py-2 text-sm font-medium hover:bg-gray-50 disabled:opacity-50";
const dateLabel = date => date ? new Date(date).toLocaleString("en-NZ") : "—";

export default function AffiliatePortalInvitations({ invitations }) {
    const [busy, setBusy] = useState(false);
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
        <p className="text-sm text-gray-600">Approve portal access after both parties sign the current affiliate agreement.</p>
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
                        {invitation.sent_at && <div className="text-xs font-normal text-gray-500">Email sent {dateLabel(invitation.sent_at)}</div>}
                    </td>
                    <td className="px-5 py-4">{invitation.requested_by || "—"}<div className="text-xs text-gray-500">{dateLabel(invitation.requested_at)}</div></td>
                    <td className="px-5 py-4">{invitation.approved_by || "—"}<div className="text-xs text-gray-500">{dateLabel(invitation.approved_at)}</div></td>
                    <td className="px-5 py-4"><div className="flex flex-wrap gap-2">
                        {invitation.approve_url && <button type="button" className={actionStyle} disabled={busy}
                            onClick={() => send(invitation.approve_url)}>Approve and send email</button>}
                        {invitation.resend_url && <button type="button" className={actionStyle} disabled={busy}
                            onClick={() => send(invitation.resend_url)}>Resend setup email</button>}
                        {invitation.sign_in_url && <button type="button" className={actionStyle} onClick={() => copy(invitation)}>Copy sign-in instructions</button>}
                    </div></td>
                </tr>)}</tbody>
            </table>
            {!invitations.data.length && <p className="p-8 text-center text-gray-500">No affiliate portal access requests yet.</p>}
        </div>
        <Pagination links={invitations.links} />
    </div>;
}
