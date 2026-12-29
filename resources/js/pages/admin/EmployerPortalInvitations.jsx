import { Head, router } from "@inertiajs/react";
import { useEffect, useState } from "react";
import { toast } from "sonner";
import axios from "axios";
import RowMenu from "@/components/immigration/RowMenu";
import PortalLoginDetailsDialog from "@/components/PortalLoginDetailsDialog";
import { CredentialsModal } from "./PortalInvitations";
import { EmployerPagination } from "../../components/immigration/EmployerDocuments";

const path = "/admin/portal-invitations/employers";

export default function EmployerPortalInvitations({ invitations, credentials, canManageLoginDetails = false }) {
    const [shown, setShown] = useState(credentials);
    const [saving, setSaving] = useState(false);
    const [details, setDetails] = useState(null);
    useEffect(() => { setShown(credentials); }, [credentials]);

    function generate(employer) {
        if (!window.confirm(`Generate login credentials and email them to ${employer.contact_email}?`)) return;
        setSaving(true);
        router.post(`${path}/${employer.id}/generate`, {}, {
            preserveScroll: true,
            onError: errors => toast.error(errors.error || "Could not generate employer credentials."),
            onFinish: () => setSaving(false),
        });
    }

    async function reset(employer) {
        if (!window.confirm(`Reset the password for ${employer.legal_name}? The old password will stop working immediately.`)) return;
        setSaving(true);
        try {
            const { data } = await axios.post(`${path}/${employer.id}/reset-password`, { confirm_reset: true });
            setDetails(null);
            setShown(data.credentials);
        } catch (error) {
            toast.error(error.response?.data?.message || "Could not reset employer credentials.");
        } finally {
            setSaving(false);
        }
    }

    return <main className="mx-auto max-w-5xl space-y-4 p-6">
        <Head title="Employer Portal Invitations" />
        <h1 className="text-2xl font-bold">Employer Portal Invitations</h1>
        <section className="rounded-xl border bg-white p-4">
            {invitations.data.length === 0 && <p className="text-sm text-gray-600">No employer requests.</p>}
            <ul className="divide-y text-sm">
                {invitations.data.map(employer => <li key={employer.id} className="flex flex-wrap items-center justify-between gap-3 py-3">
                    <div>
                        <p className="font-semibold">{employer.legal_name}</p>
                        <p>{employer.portal_account?.email ?? employer.contact_email}</p>
                    </div>
                    {employer.portal_account ? <div className="flex items-center gap-3">
                        <span>{employer.portal_account.is_active ? "Active" : "Inactive"}</span>
                        {canManageLoginDetails && <RowMenu label={`Actions for ${employer.legal_name}`} items={[
                            { key: "details", label: "View login details", disabled: saving, onClick: () => setDetails(employer) },
                            employer.portal_account.is_active && { key: "reset", label: "Reset password", disabled: saving, onClick: () => reset(employer) },
                        ].filter(Boolean)} />}
                    </div>
                        : <button className="rounded-lg bg-teal-800 px-3 py-2 font-semibold text-white disabled:opacity-60"
                            type="button" disabled={saving} onClick={() => generate(employer)}>Generate credentials</button>}
                </li>)}
            </ul>
            <EmployerPagination collection={invitations} />
        </section>
        {details && <PortalLoginDetailsDialog accounts={[{
            name: details.legal_name, email: details.portal_account.email, active: details.portal_account.is_active,
        }]} loginUrl={`${window.location.origin}/login`} onClose={() => setDetails(null)}
            onReset={details.portal_account.is_active && !saving ? () => reset(details) : null} />}
        {shown && <CredentialsModal credentials={shown} onClose={() => {
            setShown(null);
            router.replaceProp("credentials", null);
        }} />}
    </main>;
}
