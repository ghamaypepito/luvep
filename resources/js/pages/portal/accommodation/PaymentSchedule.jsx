import { useEffect, useRef, useState } from "react";
import { Head, router, useForm } from "@inertiajs/react";
import { Building2, Pencil, Plus, Trash2 } from "lucide-react";
import { toast } from "sonner";
import { confirmDialog } from "@/components/ui/ConfirmDialog";

const base = "/portal/accommodation/payment-schedule";
const dash = (value) => value || "—";
const field = "mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-900";
const primary = "inline-flex items-center justify-center gap-2 rounded-lg bg-[#1F5A8B] px-4 py-2 text-sm font-semibold text-white hover:bg-[#184A73] disabled:cursor-not-allowed disabled:opacity-50";

export default function PaymentSchedule({ properties = [], canManage = false, availableProperties = [], scheduleOptions = [] }) {
    const [editing, setEditing] = useState(null);
    const [deletingId, setDeletingId] = useState(null);

    async function remove(entry) {
        if (deletingId !== null) return;
        setDeletingId(entry.id);
        const confirmed = await confirmDialog({
            title: "Delete payment schedule entry?",
            message: "This clears the property manager’s name, phone, email and payment schedule for " + entry.address + ". The property will remain in Properties.",
            confirmText: "Delete entry",
            tone: "danger",
        });
        if (!confirmed) {
            setDeletingId(null);
            return;
        }

        router.delete(base + "/" + entry.id, {
            data: { version: entry.version, confirmed: true },
            preserveScroll: true,
            onError: (errors) => toast.error(Object.values(errors)[0] || "Could not delete the entry."),
            onFinish: () => setDeletingId(null),
        });
    }

    return (
        <div className="mx-auto max-w-6xl space-y-5">
            <Head title="PM Payment Schedule" />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h1 className="text-2xl font-bold text-gray-900">PM Payment Schedule</h1>
                    <p className="text-sm text-gray-500">Property managers and their rent payout schedule, per property.</p>
                </div>
                {canManage && (
                    <button type="button" className={primary} disabled={!availableProperties.length || deletingId !== null}
                        title={!availableProperties.length ? "Every active property already has an entry." : undefined}
                        onClick={() => setEditing({})}>
                        <Plus size={16} /> Add entry
                    </button>
                )}
            </div>

            {properties.length === 0 ? (
                <div className="rounded-3xl border border-dashed border-gray-200 bg-white p-16 text-center">
                    <Building2 className="mx-auto mb-3 text-gray-300" size={40} />
                    <p className="font-semibold text-gray-900">No payment schedule entries</p>
                </div>
            ) : (
                <div className="overflow-x-auto rounded-3xl border border-gray-50 bg-white shadow-sm">
                    <table className="w-full text-sm">
                        <thead className="bg-gray-50 text-left text-xs uppercase tracking-wider text-gray-500">
                            <tr>
                                <th className="px-4 py-4 font-semibold">Property</th>
                                <th className="px-4 py-4 font-semibold">Property manager</th>
                                <th className="px-4 py-4 font-semibold">Phone</th>
                                <th className="px-4 py-4 font-semibold">Email</th>
                                <th className="px-4 py-4 font-semibold">Payment schedule</th>
                                {canManage && <th className="px-4 py-4 font-semibold">Actions</th>}
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-gray-50">
                            {properties.map((entry) => (
                                <tr key={entry.id} className="hover:bg-gray-50/50">
                                    <td className="px-4 py-3">
                                        <div className="text-gray-900">{entry.address}</div>
                                        {entry.code && <div className="text-xs text-gray-500">{entry.code.startsWith("#") ? entry.code : "#" + entry.code}</div>}
                                    </td>
                                    <td className="px-4 py-3 text-gray-600">{dash(entry.manager_name)}</td>
                                    <td className="whitespace-pre-line px-4 py-3 text-gray-600">
                                        {entry.manager_phone ? <a href={"tel:" + entry.manager_phone} className="hover:text-[#1F5A8B]">{entry.manager_phone}</a> : "—"}
                                    </td>
                                    <td className="px-4 py-3 text-gray-600">
                                        {entry.manager_email ? <a href={"mailto:" + entry.manager_email} className="hover:text-[#1F5A8B] hover:underline">{entry.manager_email}</a> : "—"}
                                    </td>
                                    <td className="px-4 py-3">
                                        {entry.payment_schedule ? (
                                            <span className="rounded-full bg-[#1F5A8B]/10 px-3 py-1 text-xs font-semibold text-[#1F5A8B]">{entry.payment_schedule}</span>
                                        ) : <span className="text-gray-400">—</span>}
                                    </td>
                                    {canManage && (
                                        <td className="px-4 py-3">
                                            <div className="flex gap-3 whitespace-nowrap">
                                                <button type="button" aria-label={"Edit entry for " + entry.address} disabled={deletingId !== null}
                                                    onClick={() => setEditing(entry)} className="inline-flex items-center gap-1 text-sm font-semibold text-[#1F5A8B] disabled:opacity-50">
                                                    <Pencil size={14} /> Edit
                                                </button>
                                                <button type="button" aria-label={"Delete entry for " + entry.address} disabled={deletingId !== null}
                                                    onClick={() => remove(entry)} className="inline-flex items-center gap-1 text-sm font-semibold text-rose-700 disabled:opacity-50">
                                                    <Trash2 size={14} /> Delete
                                                </button>
                                            </div>
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {canManage && editing && <ScheduleEditor key={editing.id ?? "new"} entry={editing} properties={availableProperties}
                scheduleOptions={scheduleOptions} onClose={() => setEditing(null)} />}
        </div>
    );
}

function ScheduleEditor({ entry, properties, scheduleOptions, onClose }) {
    const isEdit = entry.id != null;
    const dialog = useRef(null);
    const form = useForm({
        property_id: entry.id ?? "",
        property_manager_name: entry.manager_name ?? "",
        property_manager_phone: entry.manager_phone ?? "",
        property_manager_email: entry.manager_email ?? "",
        pm_payment_schedule: entry.payment_schedule ?? "",
        version: entry.version ?? "",
    });
    const options = entry.payment_schedule && !scheduleOptions.includes(entry.payment_schedule)
        ? [...scheduleOptions, entry.payment_schedule]
        : scheduleOptions;

    useEffect(() => { dialog.current.showModal(); }, []);

    function submit(event) {
        event.preventDefault();
        const finish = { preserveScroll: true, onSuccess: onClose };
        if (isEdit) form.patch(base + "/" + entry.id, finish);
        else form.post(base, finish);
    }

    function error(key) {
        return form.errors[key] && <span className="mt-1 block text-xs text-rose-700" role="alert">{form.errors[key]}</span>;
    }

    return (
        <dialog ref={dialog} aria-labelledby="payment-schedule-editor-title"
            onCancel={(event) => { event.preventDefault(); if (!form.processing) onClose(); }}
            className="m-auto w-[min(92vw,32rem)] rounded-2xl bg-white p-6 shadow-xl backdrop:bg-black/40">
            <form onSubmit={submit} className="space-y-4">
                <h2 id="payment-schedule-editor-title" className="text-lg font-bold text-gray-900">
                    {isEdit ? "Edit payment schedule entry" : "Add payment schedule entry"}
                </h2>
                {isEdit ? <p className="text-sm text-gray-600">{entry.address}</p> : (
                    <label className="block text-sm font-semibold text-gray-700">
                        Property
                        <select className={field} value={form.data.property_id} required autoFocus
                            onChange={(event) => form.setData("property_id", event.target.value)}>
                            <option value="">Choose a property</option>
                            {properties.map((property) => (
                                <option key={property.id} value={property.id}>{property.code ? property.code + " · " : ""}{property.address}</option>
                            ))}
                        </select>
                        {error("property_id")}
                    </label>
                )}
                <label className="block text-sm font-semibold text-gray-700">
                    Property manager
                    <input className={field} value={form.data.property_manager_name} maxLength={255}
                        onChange={(event) => form.setData("property_manager_name", event.target.value)} />
                    {error("property_manager_name")}
                </label>
                <label className="block text-sm font-semibold text-gray-700">
                    Phone
                    <textarea className={field} rows={2} value={form.data.property_manager_phone} maxLength={50}
                        onChange={(event) => form.setData("property_manager_phone", event.target.value)} />
                    {error("property_manager_phone")}
                </label>
                <label className="block text-sm font-semibold text-gray-700">
                    Email
                    <input className={field} type="email" value={form.data.property_manager_email} maxLength={255}
                        onChange={(event) => form.setData("property_manager_email", event.target.value)} />
                    {error("property_manager_email")}
                </label>
                <label className="block text-sm font-semibold text-gray-700">
                    Payment schedule
                    <select className={field} value={form.data.pm_payment_schedule}
                        onChange={(event) => form.setData("pm_payment_schedule", event.target.value)}>
                        <option value="">Select a schedule</option>
                        {options.map((option) => <option key={option}>{option}</option>)}
                    </select>
                    {error("pm_payment_schedule")}
                </label>
                {error("entry")}
                {error("version")}
                <div className="flex justify-end gap-3">
                    <button type="button" className="px-3 py-2 text-sm font-semibold text-gray-700" disabled={form.processing} onClick={onClose}>Cancel</button>
                    <button type="submit" className={primary} disabled={form.processing}>{form.processing ? "Saving…" : "Save entry"}</button>
                </div>
            </form>
        </dialog>
    );
}
