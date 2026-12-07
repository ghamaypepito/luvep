import { useState } from "react";
import { Head, Link, router, useForm } from "@inertiajs/react";

const path = "/portal/accommodation/finance/weekly-property-summary";
const currency = new Intl.NumberFormat("en-NZ", { style: "currency", currency: "NZD" });
const cents = amount => Math.round(Number(amount || 0) * 100);
const money = amount => currency.format(amount / 100);
const dateLabel = date => new Date(`${date}T12:00:00Z`).toLocaleDateString("en-NZ", { dateStyle: "medium", timeZone: "UTC" });

function SummaryTable({ rows, week, category, archived, openAction }) {
    const [changes, setChanges] = useState({});
    const [saving, setSaving] = useState(null);
    const [errors, setErrors] = useState({});
    const savedValues = row => ({
        version: row.version,
        revenue_nzd: row.revenue_nzd ?? "",
        cost_nzd: row.cost_nzd ?? "",
    });
    const valuesFor = row => changes[row.id] || savedValues(row);
    const total = rows.reduce((sum, row) => {
        const values = valuesFor(row);
        return { revenue: sum.revenue + cents(values.revenue_nzd), cost: sum.cost + cents(values.cost_nzd) };
    }, { revenue: 0, cost: 0 });

    function change(row, key, value) {
        setChanges(current => ({ ...current, [row.id]: { ...(current[row.id] || savedValues(row)), [key]: value } }));
    }

    function save(event, row) {
        event.preventDefault();
        setSaving(row.id);
        setErrors({});
        const values = valuesFor(row);
        router.patch(`${path}/${row.id}`, {
            week: week.start,
            category,
            version: values.version,
            revenue_nzd: values.revenue_nzd === "" ? null : values.revenue_nzd,
            cost_nzd: values.cost_nzd === "" ? null : values.cost_nzd,
        }, {
            preserveScroll: true,
            onError: setErrors,
            onSuccess: () => setChanges(current => {
                const next = { ...current };
                delete next[row.id];
                return next;
            }),
            onFinish: () => setSaving(null),
        });
    }

    if (!rows.length) return <p className="rounded-xl bg-white p-4 text-sm text-gray-600">No properties for this week.</p>;

    return <>
        {!archived && rows.map(row => <form key={row.id} id={`weekly-property-${row.id}`} onSubmit={event => save(event, row)} />)}
        {Object.keys(errors).length > 0 && <p role="alert" className="text-sm text-red-700">{Object.values(errors).join(" ")}</p>}
        <div className="overflow-x-auto rounded-xl border border-gray-200 bg-white">
            <table className="w-full min-w-[560px] text-left text-sm">
                <thead className="bg-gray-50 text-gray-700"><tr>
                    {["Property", "Revenue", "Cost", "Profit", "Actions"].map(label => <th scope="col" key={label} className="p-3">{label}</th>)}
                </tr></thead>
                <tbody className="divide-y divide-gray-100">{rows.map(row => {
                    const values = valuesFor(row);
                    const form = `weekly-property-${row.id}`;
                    return <tr key={row.id}>
                        <th scope="row" className="p-3 font-medium">{row.name}</th>
                        {[["revenue_nzd", "Revenue"], ["cost_nzd", "Cost"]].map(([key, label]) => <td key={key} className="p-3">
                            {archived ? (values[key] === "" ? "—" : money(cents(values[key]))) : <input type="number" inputMode="decimal" min="0" max="99999999.99" step="0.01" form={form}
                                aria-label={`${label} for ${row.name}`} value={values[key]} disabled={saving !== null}
                                onChange={event => change(row, key, event.target.value)} className="w-28 rounded-lg border border-gray-200 p-2" />}
                        </td>)}
                        <td className="p-3"><div className="flex flex-wrap items-center justify-between gap-2">
                            <span>{values.revenue_nzd === "" && values.cost_nzd === "" ? "—" : money(cents(values.revenue_nzd) - cents(values.cost_nzd))}</span>
                            {!archived && <button type="submit" form={form} disabled={!changes[row.id] || saving !== null}
                                aria-label={`Save ${row.name}`} className="rounded-md border border-emerald-900 px-2 py-1 text-emerald-900 disabled:opacity-40">
                                {saving === row.id ? "Saving…" : "Save"}
                            </button>}
                        </div></td>
                        <td className="p-3"><div className="flex flex-wrap gap-2">
                            {archived ? <button type="button" onClick={() => openAction("add", row)} aria-label={`Restore ${row.name}`} className="text-emerald-900 underline">Restore</button> : <>
                                <button type="button" onClick={() => openAction("edit", row)} aria-label={`Edit ${row.name}`} className="text-emerald-900 underline">Edit</button>
                                <button type="button" onClick={() => openAction("archive", row)} aria-label={`Archive ${row.name}`} className="text-emerald-900 underline">Archive</button>
                            </>}
                        </div></td>
                    </tr>;
                })}</tbody>
                <tfoot className="bg-emerald-950 text-white"><tr>
                    <th scope="row" className="p-3">Weekly Total</th>
                    <td className="p-3">{money(total.revenue)}</td>
                    <td className="p-3">{money(total.cost)}</td>
                    <td className="p-3">{money(total.revenue - total.cost)}</td>
                    <td />
                </tr></tfoot>
            </table>
        </div>
    </>;
}

function EntryEditor({ action, row, properties, onClose }) {
    const [propertyId, setPropertyId] = useState(row?.id ?? "");
    const form = useForm({ action, display_name: action === "edit" ? row.name : "", confirmed: action === "archive" });
    const title = action === "archive" ? "Archive property entry" : action === "edit" ? "Edit display name" : row ? "Restore property entry" : "Add property";
    return <form aria-label={title} className="space-y-3 rounded-xl border bg-white p-4" onSubmit={event => {
        event.preventDefault();
        form.transform(({ display_name, ...fields }) => action === "add" && (row || !display_name.trim()) ? fields : { ...fields, display_name });
        form.patch(`${path}/${propertyId}/entry`, { preserveScroll: true, onSuccess: onClose });
    }}>
        <h2 className="font-semibold">{title}</h2>
        {!row && <label className="block text-sm">Existing property
            <select required value={propertyId} onChange={event => setPropertyId(event.target.value)} className="ml-2 rounded-lg border p-2">
                <option value="">Select a property</option>
                {properties.map(property => <option key={property.id} value={property.id}>{property.code ? `${property.code} · ` : ""}{property.name}</option>)}
            </select>
        </label>}
        {row && action !== "edit" && <p className="text-sm">{row.name}{action === "archive" && " will move to Archived. Saved weekly figures will remain available."}</p>}
        {action !== "archive" && !(action === "add" && row) && <label className="block text-sm">Display name
            <input value={form.data.display_name} maxLength={255} onChange={event => form.setData("display_name", event.target.value)}
                placeholder="Use the property address" className="ml-2 rounded-lg border p-2" />
        </label>}
        {Object.values(form.errors).map(error => <p key={error} role="alert" className="text-sm text-red-700">{error}</p>)}
        <div className="flex gap-3">
            <button disabled={!propertyId || form.processing} className="rounded-lg bg-emerald-950 px-3 py-2 text-sm text-white disabled:opacity-40">
                {action === "archive" ? "Confirm archive" : action === "edit" ? "Save display name" : row ? "Restore property" : "Add property"}
            </button>
            <button type="button" onClick={onClose} className="text-sm text-gray-700">Cancel</button>
        </div>
    </form>;
}

export default function WeeklyPropertySummary({ rows, week, category, archived = false, addableProperties = [] }) {
    const [editor, setEditor] = useState(null);
    const weekLink = (date, tab = category, showArchived = archived) => `${path}?week=${date}&category=${tab}${showArchived ? "&view=archived" : ""}`;
    const openAction = (action, row) => setEditor({ action, row });
    return <div className="space-y-4">
        <Head title="Weekly Property Summary" />
        <h1 className="text-2xl font-bold text-gray-900">Weekly Property Summary</h1>
        <div className="flex flex-wrap items-center justify-between gap-3">
            <nav aria-label="Revenue and cost categories" className="flex gap-2">
                {[["rent", "Rent"], ["utilities", "Utilities"]].map(([key, label]) => <Link key={key} href={weekLink(week.start, key)}
                    aria-current={category === key ? "page" : undefined}
                    className={`rounded-lg px-3 py-2 text-sm font-medium ${category === key ? "bg-emerald-950 text-white" : "bg-white text-gray-800"}`}>
                    {label}
                </Link>)}
            </nav>
            <div className="flex flex-wrap items-center gap-3 text-sm">
                <Link href={weekLink(week.start, category, !archived)} onClick={() => setEditor(null)}>{archived ? "Active properties" : "Archived properties"}</Link>
                {!archived && <button type="button" onClick={() => openAction("add")} className="rounded-lg bg-emerald-950 px-3 py-2 text-white">Add property</button>}
                <Link href={weekLink(week.previous)}>Previous week</Link>
                <label>Week <input type="date" value={week.start} onChange={event => {
                    if (event.target.value) router.get(weekLink(event.target.value));
                }} className="rounded-lg border border-gray-200 p-2" /></label>
                <Link href={weekLink(week.next)}>Next week</Link>
            </div>
        </div>
        <p className="text-sm text-gray-600">{dateLabel(week.start)} – {dateLabel(week.end)} · NZD</p>
        {editor && <EntryEditor key={`${editor.action}:${editor.row?.id ?? "new"}`} {...editor} properties={addableProperties} onClose={() => setEditor(null)} />}
        <SummaryTable key={`${category}:${week.start}:${archived}`} rows={rows} week={week} category={category} archived={archived} openAction={openAction} />
    </div>;
}
