import { useState } from "react";
import { Head, Link, router, useForm } from "@inertiajs/react";
import { confirmDialog } from "../../../components/ui/ConfirmDialog";
import CompanyManagement from "@/components/affiliate/CompanyManagement";

export default function Application({ application, companyManagement = null }) {
    const [error, setError] = useState("");
    const [busy, setBusy] = useState(false);
    const verification = useForm({});
    const contact = useForm({
        representative_name: application.representative_name || "",
        representative_email: application.representative_email || "",
        representative_phone: application.representative_phone || "",
    });
    const decide = async approved => {
        const url = approved ? application.approve_url : application.decline_url;
        if (!url || busy) return;
        if (!approved && !await confirmDialog({ title: "Decline this application?", message: application.verified_at ? "EP will email the applicant with a link to their decision." : "This decision will be recorded on the application.", confirmText: "Decline application" })) return;
        setBusy(true);
        setError("");
        router.post(url, {}, { onError: errors => setError(errors.application || "Refresh the application and try again."), onFinish: () => setBusy(false) });
    };
    const date = value => value && new Date(value).toLocaleDateString("en-NZ");
    return <div className="max-w-3xl space-y-5">
        <Head title={application.name + " · Affiliate application"} />
        <Link href="/admin/agents/applications" className="text-sm font-semibold text-[#285d46] underline">All applications</Link>
        <header><h1 className="text-3xl font-semibold">{application.name}</h1>
            <p className="mt-2 text-sm text-[#53655a]"><span className="capitalize">{application.applicant_type}</span> affiliate application · {application.status}</p></header>
        <section className="rounded-2xl border border-[#e1e7dc] bg-white p-6">
            <h2 className="text-lg font-semibold">Application details</h2>
            <dl className="mt-5 grid gap-4 sm:grid-cols-2">
                {[["Email", application.email], ["Phone", application.phone], ["Country or location", application.location], ["Company", application.applicant_type === "individual" && application.company], ["Started", date(application.created_at)], ["Submitted", date(application.submitted_at)], ["Email verified", date(application.verified_at)], ["Reviewed", date(application.reviewed_at)], ["Reviewer", application.reviewer], ["Selected agreement", application.agreement_version && "Version " + application.agreement_version], ["Activated", date(application.activated_at)]]
                    .filter(([,value]) => value).map(([label,value]) => <div key={label}><dt className="text-xs text-[#53655a]">{label}</dt><dd className="mt-1 break-words text-sm font-semibold">{value}</dd></div>)}
            </dl>
            {application.verification_url && <div className="mt-4 space-y-2">
                <p className="text-sm text-gray-600">{application.verification_deferred ? "Email verification deferred" : "Email verification pending"}</p>
                <button type="button" className="affiliate-button" disabled={verification.processing}
                    onClick={() => verification.post(application.verification_url, { preserveScroll: true })}>Send verification email</button>
            </div>}
        </section>
        {companyManagement && <CompanyManagement data={companyManagement} />}
        {application.representative_url && <form className="rounded-2xl border border-[#e1e7dc] bg-white p-6" onSubmit={event => {
            event.preventDefault();
            contact.post(application.representative_url, { preserveScroll: true });
        }}>
            <h2 className="text-lg font-semibold">Primary agreement contact</h2>
            <div className="mt-4 grid gap-3 sm:grid-cols-2">
                {Object.entries({ representative_name: "Representative name", representative_email: "Representative email", representative_phone: "Representative phone" }).map(([key, label]) =>
                    <label key={key} className="grid gap-1 text-sm">
                        {label}
                        <input className="rounded-lg border px-3 py-2" type={key === "representative_email" ? "email" : key === "representative_phone" ? "tel" : "text"}
                            required={key === "representative_name"} value={contact.data[key]} onChange={event => contact.setData(key, event.target.value)} />
                        {contact.errors[key] && <span role="alert" className="text-red-700">{contact.errors[key]}</span>}
                    </label>)}
            </div>
            <button className="affiliate-button mt-4" disabled={contact.processing}>Save representative</button>
        </form>}
        {application.approve_url && <section className="rounded-2xl border border-[#dbe7ca] bg-[#f2f7e8] p-6">
            <h2 className="text-lg font-semibold">Review application</h2>
            <p className="mt-2 text-sm">Approval creates an inactive partner account. Prepare the agreement on the partner profile. Both parties must sign before the account opens.</p>
            <div className="mt-4 flex flex-wrap gap-2"><button className="affiliate-button affiliate-button-primary" disabled={busy} onClick={() => decide(true)}>Approve application</button>
                <button className="affiliate-button" disabled={busy} onClick={() => decide(false)}>Decline application</button></div>
            {error && <p role="alert" className="mt-3 text-sm text-red-700">{error}</p>}
        </section>}
        {application.partner_url && <Link className="affiliate-button affiliate-button-primary" href={application.partner_url}>Open partner profile</Link>}
    </div>;
}
