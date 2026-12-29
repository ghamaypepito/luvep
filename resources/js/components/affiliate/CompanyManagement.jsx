import { useState } from "react";
import { useForm } from "@inertiajs/react";
import { confirmDialog } from "@/components/ui/ConfirmDialog";

const inputStyle = "rounded-lg border px-3 py-2";

function ContactFields({ form, labels }) {
    return <div className="grid gap-3 sm:grid-cols-2">
        {Object.entries(labels).map(([key, label]) => <label key={key} className="grid gap-1 text-sm">
            {label}
            <input className={inputStyle} type={key === "email" ? "email" : key === "phone" ? "tel" : "text"} required
                value={form.data[key]} onChange={event => form.setData(key, event.target.value)} />
            {form.errors[key] && <span role="alert" className="text-red-700">{form.errors[key]}</span>}
        </label>)}
    </div>;
}

function EditCompany({ data }) {
    const [editing, setEditing] = useState(false);
    const form = useForm(data.application);
    if (!editing) {
        return <button type="button" className="affiliate-button" onClick={() => { form.setData(data.application); setEditing(true); }}>Edit company details</button>;
    }
    return <form aria-label="Edit company details" className="space-y-3" onSubmit={async event => {
        event.preventDefault();
        if (form.data.email.trim().toLowerCase() !== data.application.email && !await confirmDialog({
            title: "Change company email?",
            message: "The company account will use the new email. Old sign-in details and verification links will expire.",
            confirmText: "Change email",
        })) return;
        form.patch(data.update_url, { preserveScroll: true, onSuccess: () => setEditing(false) });
    }}>
        <ContactFields form={form} labels={{ name: "Company name", email: "Company contact email", phone: "Phone number", location: "Country or location" }} />
        <div className="flex flex-wrap gap-2">
            <button className="affiliate-button affiliate-button-primary" disabled={form.processing}>Save company details</button>
            <button type="button" className="affiliate-button" onClick={() => { form.clearErrors(); setEditing(false); }}>Cancel</button>
        </div>
    </form>;
}

const representativeLabels = { name: "Representative name", email: "Representative email" };

function Representative({ row, canInvite }) {
    const [editing, setEditing] = useState(false);
    const form = useForm({ name: row.name, email: row.email });
    const action = useForm({});
    const confirmRemove = async () => {
        if (!await confirmDialog({
            title: "Remove company representative?",
            message: "This representative will lose access to the company portal.",
            confirmText: "Remove representative",
        })) return;
        action.delete(row.remove_url, { preserveScroll: true });
    };

    return <li aria-label={row.name} className="space-y-3 rounded-xl border p-4">
        <div className="flex flex-wrap items-start justify-between gap-3">
            <div><p className="font-semibold">{row.name}</p><p className="text-sm text-gray-600">{row.email}</p></div>
            <span className="rounded-full bg-gray-100 px-2 py-1 text-xs">{canInvite ? row.status : "Company portal inactive"}</span>
        </div>
        {editing ? <form className="space-y-3" onSubmit={async event => {
            event.preventDefault();
            if (form.data.email.trim().toLowerCase() !== row.email && !await confirmDialog({
                title: "Change representative email?",
                message: "Send a new portal invitation to restore sign-in access after changing the email.",
                confirmText: "Change email",
            })) return;
            form.patch(row.update_url, { preserveScroll: true, onSuccess: () => setEditing(false) });
        }}>
            <ContactFields form={form} labels={representativeLabels} />
            <button className="affiliate-button affiliate-button-primary" disabled={form.processing}>Save representative details</button>
            <button type="button" className="affiliate-button ml-2" onClick={() => { form.clearErrors(); setEditing(false); }}>Cancel</button>
        </form> : <div className="flex flex-wrap gap-2">
            <button type="button" className="affiliate-button" onClick={() => { form.setData({ name: row.name, email: row.email }); setEditing(true); }}>Edit representative</button>
            <button type="button" className="affiliate-button" disabled={!canInvite || action.processing}
                onClick={() => action.post(row.invite_url, { preserveScroll: true })}>
                {row.status === "Invitation needed" ? "Send portal invitation" : "Resend portal invitation"}
            </button>
            <button type="button" className="affiliate-button" disabled={action.processing} onClick={confirmRemove}>Remove representative</button>
        </div>}
        {action.errors.representative && <p role="alert" className="text-sm text-red-700">{action.errors.representative}</p>}
    </li>;
}

export default function CompanyManagement({ data }) {
    const [adding, setAdding] = useState(false);
    const form = useForm({ name: "", email: "" });
    return <section className="space-y-5 rounded-2xl border bg-white p-6" aria-label="Company management">
        <EditCompany data={data} />
        <div className="space-y-3 border-t pt-4">
            <h2 className="text-lg font-semibold">Company Representatives</h2>
            {!!data.representatives.length && <ul className="space-y-3">
                {data.representatives.map(row => <Representative key={row.id} row={row} canInvite={data.can_invite} />)}
            </ul>}
            {data.representative_url ? <>
                {!data.can_invite && <p className="text-sm text-gray-600">Approve company portal access to send representative invitations.</p>}
                {adding ? <form aria-label="Add company representative" className="space-y-3" onSubmit={event => {
                    event.preventDefault();
                    form.post(data.representative_url, { preserveScroll: true, onSuccess: () => { form.reset(); setAdding(false); } });
                }}>
                    <ContactFields form={form} labels={representativeLabels} />
                    <button className="affiliate-button affiliate-button-primary" disabled={form.processing}>Save new representative</button>
                    <button type="button" className="affiliate-button ml-2" onClick={() => { form.clearErrors(); setAdding(false); }}>Cancel</button>
                </form> : <button type="button" className="affiliate-button" onClick={() => setAdding(true)}>Add representative</button>}
            </> : <p className="text-sm text-gray-600">Approve the company application before adding representatives.</p>}
        </div>
    </section>;
}
