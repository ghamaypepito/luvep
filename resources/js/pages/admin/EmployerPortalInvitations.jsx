import { Head, router } from "@inertiajs/react";
import { useEffect, useState } from "react";
import { toast } from "sonner";
import { CredentialsModal } from "./PortalInvitations";
import { EmployerPagination } from "../../components/immigration/EmployerDocuments";

const path = "/admin/portal-invitations/employers";

export default function EmployerPortalInvitations({ invitations, credentials }) {
    const [shown, setShown] = useState(credentials);
    const [saving, setSaving] = useState(false);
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
                    {employer.portal_account ? <span>{employer.portal_account.is_active ? "Active" : "Inactive"}</span>
                        : <button className="rounded-lg bg-teal-800 px-3 py-2 font-semibold text-white disabled:opacity-60"
                            type="button" disabled={saving} onClick={() => generate(employer)}>Generate credentials</button>}
                </li>)}
            </ul>
            <EmployerPagination collection={invitations} />
        </section>
        {shown && <CredentialsModal credentials={shown} onClose={() => {
            setShown(null);
            router.replaceProp("credentials", null);
        }} />}
    </main>;
}
