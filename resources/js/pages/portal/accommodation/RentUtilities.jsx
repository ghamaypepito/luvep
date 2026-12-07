import { useEffect, useMemo, useState } from "react";
import { Head, Link, router, useForm } from "@inertiajs/react";
import { toast } from "sonner";
import { ChevronLeft, ChevronRight } from "lucide-react";

const nzd = new Intl.NumberFormat("en-NZ", { style: "currency", currency: "NZD" });
const money = (v) => nzd.format(Number(v || 0));
const cents = value => Math.round(Number(value || 0) * 100);

const path = "/portal/accommodation/rent-utilities";

// Mirror of App\Support\RentRoll::status for live client-side recompute.
function paymentStatus(due, paid) {
    if (due == null) return { text: "Due unavailable", tone: "text-gray-500" };
    if (paid == null && due > 0) return { text: "Payment not recorded", tone: "text-gray-500" };
    const d = Math.round(due * 100) / 100;
    if (d <= 0) return { text: "Set weekly rent & utilities", tone: "text-amber-600 font-semibold" };
    const diff = Math.round((paid - d) * 100) / 100;
    if (diff === 0) return { text: "Paid in full", tone: "text-emerald-600 font-semibold" };
    if (diff < 0) return { text: `Underpaid — short ${money(-diff)}`, tone: "text-rose-600 font-semibold" };
    return { text: `Overpaid — credit ${money(diff)}`, tone: "text-amber-600 font-semibold" };
}

const shiftDate = (isoDate, days) => {
    const d = new Date(`${isoDate}T00:00:00Z`);
    d.setUTCDate(d.getUTCDate() + days);
    return d.toISOString().slice(0, 10);
};

export default function RentUtilities({ groups = [], weeks = [], window: win = { start: "", weeks: 3 }, archived, currentWeek, incomingTenants = [] }) {
    const [editor, setEditor] = useState(null);

    // Local payment overrides: { [tenantId]: { [weekStart]: number } }
    const [paid, setPaid] = useState(() => {
        const map = {};
        for (const g of groups) for (const t of g.tenants) {
            map[t.id] = {
                ...map[t.id],
                ...Object.fromEntries(Object.entries(t.weekly || {}).map(([week, record]) => [week, record.received])),
            };
        }
        return map;
    });

    const weekStarts = useMemo(() => weeks.map((w) => w.start), [weeks]);

    // Window navigation reloads fresh props (no preserveState) so the grid
    // re-seeds from the server for the new window.
    const navigate = (params) => {
        router.get(path, { start: win.start, weeks: win.weeks, view: archived ? "archived" : "active", ...params }, { preserveScroll: true });
    };

    const setCell = (tenantId, weekStart, raw, receivedOn) => {
        const parsed = raw === "" ? null : Number(raw);
        const value = parsed == null || Number.isNaN(parsed) || parsed === 0 ? null : parsed;
        const prev = (paid[tenantId] || {})[weekStart] ?? null;

        setPaid((p) => {
            const next = { ...p, [tenantId]: { ...p[tenantId] } };
            if (value == null) delete next[tenantId][weekStart];
            else next[tenantId][weekStart] = value;
            return next;
        });

        router.patch(
            `/portal/accommodation/rent-utilities/tenants/${tenantId}/payment`,
            { week_start: weekStart, amount: value, ...(receivedOn === undefined ? {} : { received_on: receivedOn || null }) },
            {
                preserveScroll: true,
                preserveState: true,
                onError: () => {
                    setPaid((p) => {
                        const next = { ...p, [tenantId]: { ...p[tenantId] } };
                        if (prev == null) delete next[tenantId][weekStart];
                        else next[tenantId][weekStart] = prev;
                        return next;
                    });
                    toast.error("Could not save payment");
                },
            },
        );
    };

    const rowTotals = (t) => {
        const rate = (cents(t.weekly_rent_nzd) + cents(t.weekly_utilities_nzd)) / 100;
        const cells = paid[t.id] || {};
        const dates = weekStarts.filter(ws => t.weekly?.[ws]);
        const dues = dates.map(ws => t.weekly[ws].due);
        const totalPaid = dates.reduce((sum, ws) => sum + cents(cells[ws]), 0) / 100;
        const totalDue = dues.includes(null) ? null : dues.reduce((sum, due) => sum + cents(due), 0) / 100;
        const balance = totalDue == null ? null : (cents(totalPaid) - cents(totalDue)) / 100;
        return { rate, totalPaid, totalDue, balance, status: paymentStatus(totalDue, totalPaid) };
    };

    const hasRows = groups.some((g) => g.tenants.length > 0);
    const colSpan = weeks.length + 9;

    return (
        <div className="space-y-5">
            <Head title="Rent & Utilities" />

            <header className="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h1 className="text-2xl font-bold text-gray-900">Rent & Utilities</h1>
                    <p className="text-sm text-gray-500">Amounts in NZD. Payments without a weekly charge record use the tenant’s current property and show Due unavailable for past weeks.</p>
                    <p className="text-sm text-gray-500">Enter the date received in the rental week the payment covers. Friday and weekend payments in advance go in the following Monday’s column.</p>
                    <Link href="/portal/accommodation/rental-invoices/overdue" className="text-sm font-semibold text-[#1F5A8B]">Overdue Payment Invoices</Link>
                </div>
                <div className="flex items-center gap-2">
                    <button onClick={() => navigate({ start: shiftDate(win.start, -7) })} className="rounded-full border border-gray-200 p-2 text-gray-600 hover:bg-gray-50"><ChevronLeft size={16} /></button>
                    <input aria-label="First week to display" type="date" value={win.start} onChange={(e) => e.target.value && navigate({ start: e.target.value })} className="rounded-xl border border-gray-200 px-3 py-2 text-sm" />
                    <select value={win.weeks} onChange={(e) => navigate({ weeks: e.target.value })} className="rounded-xl border border-gray-200 px-3 py-2 text-sm">
                        <option value={3}>3 weeks</option>
                        <option value={12}>12 weeks</option>
                        <option value={18}>18 weeks</option>
                        <option value={26}>26 weeks</option>
                    </select>
                    <button onClick={() => navigate({ start: shiftDate(win.start, 7) })} className="rounded-full border border-gray-200 p-2 text-gray-600 hover:bg-gray-50"><ChevronRight size={16} /></button>
                </div>
            </header>

            <div className="flex flex-wrap gap-2">
                <button type="button" onClick={() => navigate({ view: archived ? "active" : "archived" })}
                    className="rounded-lg border bg-white px-3 py-2 text-sm">{archived ? "View active entries" : "View archived entries"}</button>
                {!archived && <button type="button" onClick={() => setEditor({ action: "add" })}
                    className="rounded-lg bg-[#1F5A8B] px-3 py-2 text-sm text-white">Add tenant</button>}
            </div>
            {editor && <TenantEntryEditor key={editor.action + (editor.tenant?.id ?? "")} {...editor}
                incomingTenants={incomingTenants} currentWeek={currentWeek} onClose={() => setEditor(null)} />}

            {!hasRows ? (
                <div className="rounded-3xl border border-dashed border-gray-200 bg-white p-10 text-center text-sm text-gray-400">No tenant records for these weeks.</div>
            ) : (
                <div className="overflow-x-auto rounded-3xl border border-gray-100 bg-white shadow-sm">
                    <table className="min-w-max border-collapse text-sm">
                        <thead>
                            <tr className="bg-gray-50 text-left text-[11px] uppercase tracking-wide text-gray-500">
                                <th className="sticky left-0 z-10 bg-gray-50 px-3 py-2 min-w-[180px]">Tenant</th>
                                <th className="px-3 py-2 text-right">Rent</th>
                                <th className="px-3 py-2 text-right">Utilities</th>
                                <th className="px-3 py-2 text-right">Current weekly rate</th>
                                {weeks.map((w) => <th key={w.start} className="px-2 py-2 text-right whitespace-nowrap">{w.label}</th>)}
                                <th className="px-3 py-2 text-right">Total due</th>
                                <th className="px-3 py-2 text-right">Total paid</th>
                                <th className="px-3 py-2 text-right">Balance</th>
                                <th className="px-3 py-2">Status</th>
                                <th className="px-3 py-2">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            {groups.map((g) => (
                                <GroupRows key={g.property_id} group={g} weeks={weeks} paid={paid} setCell={setCell} setEditor={setEditor} rowTotals={rowTotals} colSpan={colSpan} />
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </div>
    );
}

function TenantEntryEditor({ action, tenant, incomingTenants, currentWeek, onClose }) {
    const [tenantId, setTenantId] = useState(tenant?.id ?? "");
    const values = (entry) => ({
        action,
        confirmed: action === "archive",
        display_name: entry?.display_name ?? "",
        weekly_rent_nzd: entry?.weekly_rent_nzd ?? 0,
        weekly_utilities_nzd: entry?.weekly_utilities_nzd ?? 0,
        effective_week: "",
    });
    const form = useForm(values(tenant));
    const title = { add: "Add tenant", edit: "Edit finance entry", archive: "Archive tenant entry", restore: "Restore tenant entry" }[action];
    const editing = action === "edit" || (action === "add" && tenantId);
    const inputStyle = "block w-full rounded-lg border border-gray-300 p-2";

    return <form aria-label={title} className="space-y-3 rounded-xl border bg-white p-4" onSubmit={event => {
        event.preventDefault();
        form.transform(({ effective_week, weekly_rent_nzd, weekly_utilities_nzd, ...fields }) => effective_week
            ? { ...fields, effective_week, weekly_rent_nzd, weekly_utilities_nzd }
            : fields);
        form.patch(`${path}/tenants/${tenantId}/entry`, { preserveScroll: true, onSuccess: onClose });
    }}>
        <h2 className="font-semibold">{title}</h2>
        {action === "add" && <label className="block text-sm">Existing incoming tenant and property
            <select required value={tenantId} className={inputStyle} onChange={event => {
                const id = event.target.value;
                setTenantId(id);
                form.setData(values(incomingTenants.find(entry => String(entry.id) === id)));
            }}>
                <option value="">Select a tenant</option>
                {incomingTenants.map(entry => <option key={entry.id} value={entry.id}>{entry.label}</option>)}
            </select>
            {!incomingTenants.length && <span className="text-gray-600">Create an incoming tenant with a property in Tenants first.</span>}
        </label>}
        {editing && <>
            <label className="block text-sm">Finance display name
                <input className={inputStyle} maxLength={255} value={form.data.display_name}
                    onChange={event => form.setData("display_name", event.target.value)} />
            </label>
            <label className="block text-sm">Effective week for a rate change
                <input className={inputStyle} type="date" min={currentWeek} step="7" value={form.data.effective_week}
                    onChange={event => form.setData("effective_week", event.target.value)} />
                <span className="text-gray-600">Select a Monday to change rates. Enter payment amounts and dates in the relevant week in the table.</span>
            </label>
            {form.data.effective_week && <div className="grid gap-3 sm:grid-cols-2">
                {[["weekly_rent_nzd", "Weekly rent"], ["weekly_utilities_nzd", "Weekly utilities"]].map(([field, label]) =>
                    <label key={field} className="block text-sm">{label}
                        <input className={inputStyle} type="number" min="0" max="99999999.99" step="0.01" required value={form.data[field]}
                            onChange={event => form.setData(field, event.target.value)} />
                    </label>)}
            </div>}
        </>}
        {action === "archive" && <p className="text-sm">{tenant.display_name} will move to Archived. Their charges and payments will remain available.</p>}
        {action === "restore" && <p className="text-sm">Restore {tenant.display_name} to the active view?</p>}
        {Object.values(form.errors).map(error => <p key={error} role="alert" className="text-sm text-red-700">{error}</p>)}
        <div className="flex gap-3">
            <button type="submit" disabled={!tenantId || form.processing}
                className="rounded-lg bg-[#1F5A8B] px-3 py-2 text-sm text-white disabled:opacity-40">
                {{ add: "Add tenant", edit: "Save changes", archive: "Confirm archive", restore: "Restore tenant" }[action]}
            </button>
            <button type="button" onClick={onClose} className="text-sm text-gray-700">Cancel</button>
        </div>
    </form>;
}

function Cell({ value, due, onCommit }) {
    const [draft, setDraft] = useState(value ?? "");
    useEffect(() => { setDraft(value ?? ""); }, [value]);

    const commit = () => {
        const a = draft === "" ? null : Number(draft);
        const b = value ?? null;
        if (a !== b) onCommit(draft);
    };

    // Colour payment cells against the weekly due: green = exact match, orange =
    // paid more than due (goes up), red = paid less than due (goes down). Only
    // when a `due` is supplied — the rent/utilities cells pass none and stay plain.
    const num = draft === "" ? null : Number(draft);
    const cents = (x) => Math.round(x * 100);
    let tone = "border-gray-200";
    if (due != null && num != null && !Number.isNaN(num)) {
        if (cents(num) === cents(due)) tone = "border-emerald-400 bg-emerald-50 text-emerald-700";
        else if (cents(num) > cents(due)) tone = "border-amber-400 bg-amber-50 text-amber-700";
        else tone = "border-rose-400 bg-rose-50 text-rose-700";
    }

    return (
        <input
            type="number" step="0.01" min="0"
            value={draft}
            onChange={(e) => setDraft(e.target.value)}
            onBlur={commit}
            onKeyDown={(e) => { if (e.key === "Enter") e.currentTarget.blur(); }}
            className={`w-20 rounded-lg border px-2 py-1 text-right text-sm font-medium focus:ring-1 focus:ring-[#1F5A8B] ${tone}`}
        />
    );
}

function GroupRows({ group, weeks, paid, setCell, setEditor, rowTotals, colSpan }) {
    const totals = weeks.map(({ start }) => {
        const tenants = group.tenants.filter(tenant => tenant.weekly?.[start]);
        const dues = tenants.map(tenant => tenant.weekly[start].due);
        return {
            due: !dues.length || dues.includes(null) ? null : dues.reduce((sum, amount) => sum + cents(amount), 0) / 100,
            received: tenants.reduce((sum, tenant) => sum + cents(paid[tenant.id]?.[start]), 0) / 100,
        };
    });

    return (
        <>
            <tr className="bg-[#1F5A8B]/5">
                <td colSpan={colSpan} className="sticky left-0 bg-[#eaf1f7] px-3 py-2 text-sm font-semibold text-[#1F5A8B]">
                    {group.property_code ? `#${group.property_code} · ` : ""}{group.property_address}
                </td>
            </tr>
            {group.tenants.map((t) => {
                const { rate, totalPaid, totalDue, balance, status } = rowTotals(t);
                const cells = paid[t.id] || {};
                return (
                    <tr key={t.id} className="border-t border-gray-50 hover:bg-gray-50/50">
                        <td className="sticky left-0 z-10 bg-white px-3 py-1.5 whitespace-nowrap">
                            <div className="font-medium text-gray-800">{t.display_name}</div>
                            {t.incoming && <div className="text-xs text-gray-500">Incoming</div>}
                            {t.can_edit_rates && !t.incoming && <Link href={`/portal/accommodation/rental-invoices/overdue?tenant=${t.id}`} className="text-xs font-semibold text-[#1F5A8B]">Overdue invoice</Link>}
                            {(group.property_code || group.property_address) && (
                                <div className="text-[11px] text-gray-400">{group.property_code ? `#${group.property_code} · ` : ""}{group.property_address}</div>
                            )}
                        </td>
                        <td className="px-2 py-1">{t.can_edit_rates ? money(t.weekly_rent_nzd) : "—"}</td>
                        <td className="px-2 py-1">{t.can_edit_rates ? money(t.weekly_utilities_nzd) : "—"}</td>
                        <td className="px-3 py-1.5 text-right font-semibold text-gray-800">{t.can_edit_rates ? money(rate) : "—"}</td>
                        {weeks.map(({ start }) => {
                            const record = t.weekly?.[start];
                            const due = record?.due ?? null;
                            const received = cells[start];
                            const comparison = paymentStatus(due, received);
                            const canEnterPastPayment = !record && t.can_edit_rates && t.can_edit_payments && !received
                                && (!t.first_tenancy_week || start >= t.first_tenancy_week);
                            return <td key={start} className="min-w-[140px] px-2 py-1">
                                {record ? <>
                                    <div className="text-xs">Due {due == null ? "—" : money(due)}</div>
                                    <div className="flex items-center gap-1 text-xs">Received {t.can_edit_payments
                                        ? <Cell value={received ?? null} due={due} onCommit={raw => setCell(t.id, start, raw)} />
                                        : (received == null ? "—" : money(received))}</div>
                                    {received > 0 && (t.can_edit_payments ? <label className="block text-xs">Date received
                                        <input type="date" value={record.received_on || ""} onChange={event => setCell(t.id, start, received, event.target.value)}
                                            className="block rounded-md border border-gray-200 px-1 py-0.5" />
                                    </label> : record.received_on && <div className="text-xs">Received on {record.received_on}</div>)}
                                    <div className={`text-xs ${comparison.tone}`}>{comparison.text}</div>
                                </> : canEnterPastPayment ? (
                                    <div className="flex items-center gap-1 text-xs">Received <Cell onCommit={raw => setCell(t.id, start, raw)} /></div>
                                ) : "—"}
                            </td>;
                        })}
                        <td className="px-3 py-1.5 text-right text-gray-700">{totalDue == null ? "—" : money(totalDue)}</td>
                        <td className="px-3 py-1.5 text-right text-gray-700">{money(totalPaid)}</td>
                        <td className={`px-3 py-1.5 text-right font-semibold ${balance < 0 ? "text-rose-600" : balance > 0 ? "text-amber-600" : "text-gray-700"}`}>{balance == null ? "—" : money(balance)}</td>
                        <td className={`px-3 py-1.5 whitespace-nowrap text-xs ${status.tone}`}>{status.text}</td>
                        <td className="whitespace-nowrap px-3 py-1.5 text-sm">
                            {t.can_edit_rates && <button type="button" className="mr-3 text-[#1F5A8B] underline"
                                onClick={() => setEditor({ action: "edit", tenant: t })}>Edit</button>}
                            {t.can_archive && <button type="button" className="text-[#1F5A8B] underline"
                                onClick={() => setEditor({ action: "archive", tenant: t })}>Archive</button>}
                            {t.can_restore && <button type="button" className="text-[#1F5A8B] underline"
                                onClick={() => setEditor({ action: "restore", tenant: t })}>Restore</button>}
                        </td>
                    </tr>
                );
            })}
            <tr className="border-t border-gray-200 bg-gray-50 font-semibold text-gray-800">
                <th scope="row" colSpan={4} className="px-3 py-2 text-left">Property Total</th>
                {weeks.map((week, index) => <td key={week.start} className="px-2 py-2 text-xs">
                    <div>Due {totals[index].due == null ? "—" : money(totals[index].due)}</div>
                    <div>Received {money(totals[index].received)}</div>
                </td>)}
                <td />
                <td className="px-3 py-2 text-right">{money(totals.reduce((sum, week) => sum + cents(week.received), 0) / 100)}</td>
                <td colSpan={3} />
            </tr>
        </>
    );
}
