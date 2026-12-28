import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import { useEffect, useRef, useState } from "react";
import { Archive, ArrowDown, ArrowLeft, ArrowLeftRight, ArrowUp, ArrowUpDown, BriefcaseBusiness, Building2, Contact, Copy, ExternalLink, FileText, KeyRound, LayoutGrid, NotebookPen, Paperclip, Pencil, Plus, Search, TrendingUp } from "lucide-react";
import RowMenu from "../../../components/immigration/RowMenu";
import { toast } from "sonner";
import { EmployerDocuments, EmployerDocumentUpload, EmployerPagination, employerWorkspace } from "../../../components/immigration/EmployerDocuments";
import { EmployerForm } from "./EmployerJobChecks";

const panel = "rounded-2xl border border-gray-200 bg-white p-5 shadow-sm";
const link = "font-semibold text-teal-800 hover:underline";
const date = new Intl.DateTimeFormat("en-NZ", { dateStyle: "medium", timeStyle: "short", timeZone: "Pacific/Auckland" });

const primary = "inline-flex items-center justify-center gap-2 rounded-xl bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white hover:bg-slate-800 disabled:opacity-60";
const secondary = "inline-flex items-center gap-2 rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm font-semibold text-slate-800 hover:bg-gray-50";
const tab = "whitespace-nowrap border-b-2 border-transparent px-4 py-3 text-sm font-semibold text-slate-600 aria-pressed:border-slate-900 aria-pressed:text-slate-950";
const badge = "inline-flex items-center gap-1.5 rounded-full bg-teal-50 px-2.5 py-1 text-xs font-semibold text-teal-800";
const dot = "h-2 w-2 shrink-0 rounded-full ";
const priorityDots = {
    urgent: dot + "bg-rose-500", high: dot + "bg-orange-500", medium: dot + "bg-yellow-400",
    low: dot + "bg-emerald-500", done: dot + "bg-teal-700", none: dot + "bg-gray-300",
};
const stageColors = [
    "bg-gray-400", "bg-sky-500", "bg-violet-500", "bg-teal-500", "bg-lime-500", "bg-cyan-500",
    "bg-indigo-500", "bg-amber-500", "bg-emerald-500", "bg-rose-500", "bg-stone-500",
].map(color => "mt-1 w-4 rounded-t-sm " + color);


function PortalAccess({ employer }) {
    const [saving, setSaving] = useState(false);
    if (employer.portal_account_exists) return <span className="text-gray-600">Portal account created</span>;
    if (employer.portal_requested_at) return <span className="text-gray-600">Portal access requested</span>;
    if (!employer.contact_email) return <span className="text-gray-600">Add an email for portal access</span>;
    return <button type="button" className={secondary} disabled={saving} onClick={() => {
        setSaving(true);
        router.post(`${employerWorkspace}/${employer.id}/request-access`, {}, {
            preserveScroll: true,
            onError: errors => toast.error(errors.error || "Could not request employer portal access."),
            onFinish: () => setSaving(false),
        });
    }}><KeyRound size={15} /> Request portal access</button>;
}


function DirectorySummary({ counts, stages, priorities, stage, priority, onFilter }) {
    const buckets = Object.entries(counts.stages);
    const peak = Math.max(1, ...buckets.map(([, count]) => count));
    return <div className="grid gap-4 xl:grid-cols-[minmax(0,3fr)_minmax(280px,1fr)]">
        <section className={panel} aria-label="Employer stage distribution">
            <div className="flex items-center gap-3">
                <TrendingUp size={20} className="text-emerald-600" />
                <div>
                    <h2 className="font-bold text-gray-900">Employer stage distribution</h2>
                    <p className="text-xs text-gray-600">{counts.total} active employers</p>
                </div>
            </div>
            <div className="mt-4 overflow-x-auto pb-2">
                <div className="flex min-w-[650px] gap-1">
                    {buckets.map(([key, count], index) => <button key={key} type="button"
                        disabled={key === "unstaged"} aria-pressed={stage === key}
                        className="grid flex-1 grid-rows-[80px_auto] items-end gap-2 rounded-lg px-0.5 pb-1 text-center hover:bg-teal-50 focus-visible:outline-teal-700 aria-pressed:bg-teal-50"
                        onClick={() => onFilter({ stage: stage === key ? null : key })}>
                        <span className="flex h-full flex-col items-center justify-end text-xs font-semibold tabular-nums text-gray-700">
                            {count}
                            <span className={stageColors[index % stageColors.length]} style={{ height: Math.max(3, count / peak * 60) }} />
                        </span>
                        <span className="self-start break-words text-[10px] leading-tight text-gray-700">{stages[key] ?? "Unstaged"}</span>
                    </button>)}
                </div>
            </div>
        </section>
        <div className="grid grid-cols-2 gap-2 sm:grid-cols-3 xl:grid-cols-2" aria-label="Employer priorities">
            {Object.entries({ ...priorities, none: "No Priority" }).map(([key, label]) => {
                const count = counts.priorities[key];
                const percent = counts.total ? Math.round(count / counts.total * 100) : 0;
                return <button key={key} type="button" aria-pressed={priority === key}
                    className="rounded-xl border border-gray-200 bg-white px-3 py-2 text-left hover:border-teal-500 aria-pressed:border-teal-500 aria-pressed:bg-teal-50"
                    onClick={() => onFilter({ priority: priority === key ? null : key })}>
                    <span className="flex items-center justify-between gap-1 text-xs font-semibold text-gray-600">
                        {label}<span className={priorityDots[key]} aria-hidden="true" />
                    </span>
                    <span className="flex items-baseline justify-between gap-1">
                        <strong className="text-xl tabular-nums text-gray-900">{count}</strong>
                        <span className="text-xs text-gray-500">{percent}%</span>
                    </span>
                </button>;
            })}
        </div>
    </div>;
}

function ReferralDialog({ employer, staff, onClose }) {
    const dialog = useRef(null);
    const form = useForm({ referred_to: employer.referred_to ?? "", expected_referred_to: employer.referred_to });
    useEffect(() => { dialog.current.showModal(); }, []);
    return <dialog ref={dialog} aria-labelledby="employer-referral-title" onCancel={onClose}
        className="m-auto w-[min(90vw,420px)] rounded-xl p-5 shadow-xl backdrop:bg-gray-900/35">
        <form className="space-y-4" onSubmit={event => {
            event.preventDefault();
            form.patch(employerWorkspace + "/" + employer.id + "/referral", { preserveScroll: true, onSuccess: onClose });
        }}>
            <h2 id="employer-referral-title" className="font-semibold">Refer {employer.legal_name}</h2>
            <label className="block text-sm">Immigration staff
                <select className="mt-1 block w-full rounded-lg border border-gray-200 p-2"
                    value={form.data.referred_to} onChange={event => form.setData("referred_to", event.target.value)}>
                    <option value="">Unassigned</option>
                    {staff.map(person => <option key={person.id} value={person.id}>{person.name}</option>)}
                </select>
            </label>
            {form.errors.referred_to && <p role="alert" className="text-sm text-red-700">{form.errors.referred_to}</p>}
            <div className="flex justify-end gap-3">
                <button type="button" disabled={form.processing} onClick={onClose}>Cancel</button>
                <button className={primary} disabled={form.processing}>Save referral</button>
            </div>
        </form>
    </dialog>;
}

function Directory({ employers, search, canManage, employerStages, employerStageOptions, priorities,
    directoryCounts, directoryViewCounts, directoryView, stageFilter, priorityFilter, assignmentFilter, referralStaff, sortColumn, sortDirection }) {
    const [query, setQuery] = useState(search);
    const [referring, setReferring] = useState(null);
    const [adding, setAdding] = useState(false);
    const archived = directoryView === "archived";
    const filtered = Boolean(search || stageFilter || priorityFilter || assignmentFilter);
    useEffect(() => setQuery(search), [search]);
    const filter = changes => router.get(employerWorkspace, {
        search: query.trim() || null, stage: stageFilter, priority: priorityFilter, view: archived ? "archived" : null,
        assignment: assignmentFilter, sort: sortColumn, direction: sortDirection,
        ...changes,
    }, { preserveState: true, preserveScroll: true });

    const sortHeader = (column, label) => {
        const active = sortColumn === column;
        const direction = active && sortDirection === "asc" ? "desc" : "asc";
        const Icon = active ? (sortDirection === "asc" ? ArrowUp : ArrowDown) : ArrowUpDown;
        return <th scope="col" className="px-4 py-3"
            aria-sort={active ? (sortDirection === "asc" ? "ascending" : "descending") : undefined}>
            <button type="button" className="inline-flex items-center gap-1 rounded hover:text-teal-800 focus-visible:outline-teal-700"
                onClick={() => filter({ sort: column, direction })}>
                {label}<Icon size={13} aria-hidden="true" className={active ? "text-teal-800" : "text-gray-400"} />
            </button>
        </th>;
    };

    const itemsFor = employer => {
        const profile = employerWorkspace + "/" + employer.id;
        const tracking = new URL("/portal/employer/track/" + employer.id, window.location.origin).href;
        const portalStatus = employer.portal_account_exists ? "Portal access" : employer.portal_requested_at
            ? "Portal access requested" : employer.contact_email ? "Request portal access" : "Add employer email for portal access";
        return [
            { key: "copy", label: "Copy tracking link", icon: Copy, onClick: async () => {
                try {
                    await navigator.clipboard.writeText(tracking);
                    toast.success("Employer tracking link copied");
                } catch {
                    toast.error("Could not copy the tracking link.");
                }
            } },
            { key: "docs", label: "Open documents", icon: FileText, href: profile + "?view=documents" },
            { key: "history", label: "File history (" + employer.file_count + ")", icon: Paperclip, href: profile + "?view=files" },
            { key: "open", label: "Open employer", icon: ExternalLink, href: profile },
            !archived && canManage && { key: "refer", label: employer.referred_to ? "Hand off employer" : "Claim / assign",
                icon: ArrowLeftRight, onClick: () => setReferring(employer) },
            !archived && { key: "portal", label: portalStatus, icon: KeyRound,
                disabled: employer.portal_account_exists || employer.portal_requested_at || !employer.contact_email,
                onClick: () => router.post(profile + "/request-access", {}, {
                    preserveScroll: true,
                    onSuccess: () => toast.success("Employer portal access requested."),
                    onError: errors => toast.error(errors.error || "Could not request employer portal access."),
                }) },
            canManage && { key: "edit", label: "Edit employer", icon: Pencil, href: profile + "?view=edit#edit-employer" },
            canManage && { key: "archive", label: archived ? "Restore employer" : "Archive employer", icon: Archive,
                danger: !archived, onClick: () => {
                    if (!archived && !window.confirm("Archive " + employer.legal_name + "?")) return;
                    router.patch(profile + "/archive", { archived: !archived }, {
                        preserveScroll: true, onError: () => toast.error("Could not update the employer archive."),
                    });
                } },
        ].filter(Boolean);
    };

    return <>
        {!archived && <DirectorySummary counts={directoryCounts} stages={employerStages} priorities={priorities}
            stage={stageFilter} priority={priorityFilter} onFilter={filter} />}
        <div className="flex flex-wrap items-center gap-3">
            <form className="flex w-full max-w-xl gap-2 sm:w-auto sm:flex-1" onSubmit={event => { event.preventDefault(); filter({}); }}>
                <div className="relative min-w-0 flex-1">
                    <Search size={16} aria-hidden="true" className="pointer-events-none absolute left-3 top-3 text-gray-400" />
                    <input type="search" aria-label="Search employer name or identifier" placeholder="Search by employer name, NZBN or INZ employer ID"
                        maxLength={120} className="w-full rounded-xl border border-gray-200 bg-white py-2.5 pl-9 pr-3 text-sm shadow-sm"
                        value={query} onChange={event => setQuery(event.target.value)} />
                </div>
                <button className={secondary}>Search</button>
            </form>
            {canManage && !archived && <button type="button" className={primary} aria-expanded={adding} onClick={() => setAdding(!adding)}>
                {!adding && <Plus size={16} />}{adding ? "Close employer form" : "Add employer"}
            </button>}
            <Link href={employerWorkspace + "/job-checks"} className={secondary}><BriefcaseBusiness size={15} /> Job Check pipeline</Link>
        </div>
        {canManage && !archived && adding && <section className={panel} aria-label="New employer">
            <h2 className="font-semibold">New employer</h2>
            <EmployerForm stages={employerStageOptions} priorities={priorities} />
        </section>}
        <section className="rounded-2xl border border-gray-200 bg-white shadow-sm" aria-label="Employer directory">
            <div className="flex items-center gap-2 border-b border-gray-100 px-3" aria-label="Employer status">
                {[["active", "Active employers"], ["archived", "Archived employers"]].map(([value, label]) =>
                    <button key={value} type="button" aria-pressed={archived === (value === "archived")} className={tab}
                        onClick={() => filter({ view: value === "archived" ? value : null })}>
                        {label} <span className="ml-1 rounded-full bg-slate-100 px-2 py-0.5 text-xs tabular-nums">{directoryViewCounts[value]}</span>
                    </button>)}
            </div>
            <div className="flex flex-wrap items-center gap-2 border-b border-gray-100 p-3">
                <DirectoryFilter label="Stage" value={stageFilter} placeholder="All stages" options={employerStages} onChange={value => filter({ stage: value })} />
                <DirectoryFilter label="Priority" value={priorityFilter} placeholder="All priorities" options={{ ...priorities, none: "No priority" }} onChange={value => filter({ priority: value })} />
                <DirectoryFilter label="Assigned staff" value={assignmentFilter} placeholder="All staff"
                    options={{ mine: "My queue", unassigned: "Unassigned", ...Object.fromEntries(referralStaff.map(person => [person.id, person.name])) }}
                    onChange={value => filter({ assignment: value })} />
                {(filtered || query) && <button type="button" className="px-2 text-sm font-semibold text-teal-800 hover:underline"
                    onClick={() => { setQuery(""); filter({ search: null, stage: null, priority: null, assignment: null }); }}>Clear filters</button>}
                <span className="ml-auto text-sm text-gray-600" aria-live="polite">{employers.total} {employers.total === 1 ? "employer" : "employers"}</span>
            </div>
            {employers.data.length === 0 ? <p className="p-5 text-sm text-gray-600">No matching employers.</p> :
                <div className="overflow-x-auto">
                    <table className="w-full min-w-[760px] text-left text-sm">
                        <thead className="border-b border-gray-100 bg-gray-50 text-xs text-gray-600"><tr>
                            {sortHeader("employer", "Employer")}
                            {sortHeader("stage", "Stage")}
                            <th scope="col" className="px-4 py-3">Assigned staff</th>
                            <th scope="col" className="px-4 py-3">Files</th>
                            {sortHeader("updated", "Updated")}
                            <th scope="col" className="px-4 py-3">Actions</th>
                        </tr></thead>
                        <tbody className="divide-y divide-gray-100">
                            {employers.data.map(employer => <tr key={employer.id} className="hover:bg-gray-50/50">
                                <td className="p-4">
                                    <div className="flex items-center gap-3">
                                        <span className="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-slate-100 text-slate-600"><Building2 size={18} aria-hidden="true" /></span>
                                        <div>
                                            <Link href={employerWorkspace + "/" + employer.id} className="font-semibold text-slate-950 hover:underline">{employer.legal_name}</Link>
                                            <p className="text-xs text-gray-600">{employer.employer_identifier}</p>
                                            {employer.priority && <span className="mt-1 inline-flex items-center gap-1 text-xs text-gray-600">
                                                <span className={priorityDots[employer.priority]} aria-hidden="true" />{priorities[employer.priority]}
                                            </span>}
                                        </div>
                                    </div>
                                </td>
                                <td className="p-4"><span className={badge}>{employerStages[employer.stage] ?? "Not set"}</span></td>
                                <td className="p-4">{employer.referrer?.name ?? "Unassigned"}</td>
                                <td className="p-4"><Link className={link} aria-label={`File history for ${employer.legal_name} (${employer.file_count})`}
                                    href={`${employerWorkspace}/${employer.id}?view=files`}>{employer.file_count}</Link></td>
                                <td className="p-4">
                                    {employer.updated_at ? date.format(new Date(employer.updated_at)) : "—"}
                                    {employer.updater && <p className="text-xs text-gray-600">by {employer.updater.name}</p>}
                                    {employer.update_summary && <p className="text-xs text-gray-600">{employer.update_summary}</p>}
                                </td>
                                <td className="p-4"><RowMenu label={"Actions for " + employer.legal_name} items={itemsFor(employer)} /></td>
                            </tr>)}
                        </tbody>
                    </table>
                </div>}
            {(employers.prev_page_url || employers.next_page_url) && <div className="px-4 pb-4"><EmployerPagination collection={employers} /></div>}
        </section>
        {referring && <ReferralDialog employer={referring} staff={referralStaff} onClose={() => setReferring(null)} />}
    </>;
}

function DirectoryFilter({ label, value, placeholder, options, onChange }) {
    return <select aria-label={label} className="max-w-full rounded-lg border border-gray-200 bg-white px-2.5 py-2 text-sm text-slate-700"
        value={value ?? ""} onChange={event => onChange(event.target.value || null)}>
        <option value="">{placeholder}</option>
        {Object.entries(options).map(([key, name]) => <option key={key} value={key}>{name}</option>)}
    </select>;
}

const profileTabs = [
    ["overview", "Overview", LayoutGrid],
    ["company", "Company Details", Building2],
    ["contacts", "Contacts", Contact],
    ["documents", "Documents", FileText],
    ["job-checks", "Job Checks", BriefcaseBusiness],
    ["activity", "Notes & Activity", NotebookPen],
];

const activityLabels = {
    "immigration_employer.details_updated": "Employer details updated",
    "immigration_employer.stage_changed": "Employer stage updated",
    "immigration_employer.document_uploaded": "Accreditation document added",
    "immigration_employer.portal_requested": "Employer portal access requested",
};

function EmployerDetails({ values }) {
    return <dl className="grid gap-4 text-sm sm:grid-cols-2 lg:grid-cols-3">
        {values.map(([label, value]) => <div key={label} className="min-w-0">
            <dt className="text-xs font-semibold text-slate-500">{label}</dt>
            <dd className="mt-1 break-words font-medium text-slate-900">{value ?? "Not recorded"}</dd>
        </div>)}
    </dl>;
}

function Profile({ employer, employerStages, employerStageOptions, jobStages, jobChecks, canManage, categories,
    documents, priorities, directoryView, fileHistory, profileTab, referralStaff, employerActivity, canOpenInvitations }) {
    const [referring, setReferring] = useState(false);
    const profile = employerWorkspace + "/" + employer.id;
    const toTab = key => key === "overview" ? profile : profile + "?tab=" + key;
    const stage = employerStages[employer.stage] ?? "Stage not set";
    const archived = Boolean(employer.archived_at);
    const accreditation = { standard: "Standard", high_volume: "High volume", other: "Other" };
    const latest = employer.updated_at ? date.format(new Date(employer.updated_at)) : null;

    return <>
        <div className="flex flex-wrap items-center justify-between gap-2">
            <Link href={employerWorkspace} className="inline-flex items-center gap-2 text-sm font-semibold text-slate-600 hover:text-teal-800">
                <ArrowLeft size={16} /> Back to employers
            </Link>
            {canOpenInvitations && <Link href="/admin/portal-invitations/employers" className={secondary}>Employer Portal Invitations</Link>}
        </div>
        <section className={panel} aria-label="Employer summary">
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div className="flex min-w-0 items-start gap-4">
                    <span className="grid h-14 w-14 shrink-0 place-items-center rounded-2xl bg-teal-50 text-teal-800"><Building2 size={25} aria-hidden="true" /></span>
                    <div className="min-w-0">
                        <h1 className="break-words text-2xl font-bold tracking-tight text-slate-950 sm:text-3xl">{employer.legal_name}</h1>
                        <p className="mt-1 break-words text-sm text-slate-600">{employer.employer_identifier || "Employer ID not recorded"}</p>
                        {employer.trading_name && <p className="mt-1 break-words text-sm text-slate-600">{employer.trading_name}</p>}
                    </div>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    <span className={badge}>{stage}</span>
                    {employer.priority && <span className="inline-flex items-center gap-1.5 rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-700">
                        <span className={priorityDots[employer.priority]} aria-hidden="true" />{priorities[employer.priority]}
                    </span>}
                    {archived && <span className="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-700">Archived</span>}
                </div>
            </div>
            <div className="mt-5 flex flex-wrap items-center gap-2">
                {canManage && <Link href={profile + "?view=edit"} className={primary}><Pencil size={15} /> Edit employer</Link>}
                {canManage && !archived && <button type="button" className={secondary} onClick={() => setReferring(true)}><ArrowLeftRight size={15} /> Assign employer</button>}
                {!archived && <div className="text-sm"><PortalAccess employer={employer} /></div>}
                <Link href={employerWorkspace + "/job-checks"} className={secondary}><BriefcaseBusiness size={15} /> Job Check pipeline</Link>
            </div>
            <div className="mt-5 grid gap-3 sm:grid-cols-3">
                {[
                    ["Accreditation expiry", employer.accreditation_expires_on ?? "Not recorded", "company"],
                    ["Approved positions", employer.approved_positions ?? "Not recorded", "overview"],
                    ["Linked Job Checks", jobChecks.total, "job-checks"],
                ].map(([label, value, key]) => <div key={label} className="rounded-xl border border-slate-200 bg-slate-50 p-4">
                    <p className="text-xs font-semibold text-slate-600">{label}</p>
                    {key === "overview" ? <p className="mt-1 text-lg font-bold text-slate-950">{value}</p> :
                        <Link href={toTab(key)} aria-label={`${label}: ${value}`} className="mt-1 inline-block text-lg font-bold text-slate-950 hover:underline">{value}</Link>}
                </div>)}
            </div>
        </section>
        <nav aria-label="Employer profile sections" className="flex overflow-x-auto rounded-2xl border border-gray-200 bg-white px-2 shadow-sm">
            {profileTabs.map(([key, label, Icon]) => <Link key={key} href={toTab(key)} aria-current={profileTab === key ? "page" : undefined}
                className="inline-flex shrink-0 items-center gap-2 whitespace-nowrap border-b-2 border-transparent px-4 py-3.5 text-sm font-semibold text-slate-600 hover:text-slate-950 aria-[current=page]:border-slate-900 aria-[current=page]:text-slate-950">
                <Icon size={16} aria-hidden="true" />{label}
            </Link>)}
        </nav>
        {profileTab === "overview" && <section className={panel}>
            <h2 className="mb-4 text-lg font-bold text-slate-950">Employer overview</h2>
            <EmployerDetails values={[
                ["Assigned staff", employer.referrer?.name ?? "Unassigned"],
                ["Employer contact", employer.contact_name],
                ["Employer email", employer.contact_email],
                ["Accreditation type", accreditation[employer.accreditation_type]],
                ["Accreditation documents", documents.length],
                ["Last updated", latest],
            ]} />
        </section>}
        {profileTab === "company" && <section className={panel}>
            <h2 className="mb-4 text-lg font-bold text-slate-950">Company details</h2>
            <EmployerDetails values={[
                ["Legal name", employer.legal_name], ["Trading name", employer.trading_name],
                ["NZBN or INZ employer ID", employer.employer_identifier], ["Accreditation type", accreditation[employer.accreditation_type]],
                ["Accreditation expiry", employer.accreditation_expires_on], ["Approved positions", employer.approved_positions],
            ]} />
            {employer.business_activity && <div className="mt-5 border-t border-gray-100 pt-4 text-sm">
                <h3 className="font-semibold">Business products and services</h3>
                <p className="mt-1 whitespace-pre-wrap break-words">{employer.business_activity}</p>
            </div>}
            {canManage && <details id="edit-employer" className="mt-5 border-t border-gray-100 pt-4" open={directoryView === "edit" || undefined}>
                <summary className="cursor-pointer text-sm font-semibold">Edit company and contact details</summary>
                <EmployerForm employer={employer} stages={employerStageOptions} priorities={priorities} />
            </details>}
        </section>}
        {profileTab === "contacts" && <section className={panel}>
            <h2 className="mb-4 text-lg font-bold text-slate-950">Contacts</h2>
            <EmployerDetails values={[["Employer contact", employer.contact_name], ["Employer email", employer.contact_email],
                ["Assigned staff", employer.referrer?.name ?? "Unassigned"]]} />
            {canManage && <Link href={profile + "?view=edit"} className={`${secondary} mt-5`}><Pencil size={15} /> Edit contact details</Link>}
        </section>}
        {profileTab === "documents" && <section className={panel}>
            <div className="mb-4 flex flex-wrap items-center justify-between gap-2">
                <h2 className="text-lg font-bold text-slate-950">{fileHistory ? "File history" : "Accreditation evidence"}</h2>
                <Link href={fileHistory ? toTab("documents") : profile + "?view=files"} className={secondary}>
                    {fileHistory ? "Accreditation evidence" : "File history"}
                </Link>
            </div>
            <EmployerDocuments documents={fileHistory?.data ?? documents} categories={categories} showDate={Boolean(fileHistory)} />
            {fileHistory ? <EmployerPagination collection={fileHistory} /> :
                canManage && <EmployerDocumentUpload action={profile + "/documents"} categories={{ accreditation: categories.accreditation }} />}
        </section>}
        {profileTab === "job-checks" && <section className={panel}>
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <h2 className="text-lg font-bold text-slate-950">Job Checks</h2>
                <Link href={employerWorkspace + "/job-checks"} className={secondary}>Open Job Check pipeline</Link>
            </div>
            {jobChecks.data.length ? <ul className="divide-y divide-gray-100 text-sm">
                {jobChecks.data.map(job => <li key={job.id} className="flex flex-wrap items-center justify-between gap-2 py-3">
                    <Link href={`${employerWorkspace}/job-checks/${job.id}`} className={link}>{job.role_title}</Link>
                    <span className="flex flex-wrap items-center gap-2"><span className={badge}>{jobStages[job.stage]}</span>{job.assignee?.name ?? "Unassigned"}</span>
                </li>)}
            </ul> : <p className="text-sm text-gray-600">No Job Checks to display.</p>}
            <EmployerPagination collection={jobChecks} />
        </section>}
        {profileTab === "activity" && <div className="grid gap-4 lg:grid-cols-2">
            <section className={panel}>
                <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                    <h2 className="text-lg font-bold text-slate-950">Internal notes</h2>
                    {canManage && <Link href={profile + "?view=edit"} className={secondary}><Pencil size={15} /> Edit notes</Link>}
                </div>
                <p className="whitespace-pre-wrap break-words text-sm text-slate-700">{employer.internal_notes || "No internal notes yet."}</p>
            </section>
            <section className={panel}>
                <h2 className="mb-3 text-lg font-bold text-slate-950">Recent activity</h2>
                {employerActivity.length ? <ul className="divide-y divide-gray-100 text-sm">
                    {employerActivity.map(entry => <li key={entry.id} className="py-2">
                        <p className="font-semibold text-slate-900">{entry.description || activityLabels[entry.action]}</p>
                        <p className="mt-0.5 text-xs text-slate-500">{[entry.actor_name, date.format(new Date(entry.created_at))].filter(Boolean).join(" · ")}</p>
                    </li>)}
                </ul> : <p className="text-sm text-slate-600">{employer.update_summary || "No activity recorded yet."}
                    {employer.update_summary && latest && <span className="mt-1 block text-xs">{[employer.updater?.name, latest].filter(Boolean).join(" · ")}</span>}
                </p>}
            </section>
        </div>}
        {referring && <ReferralDialog employer={employer} staff={referralStaff} onClose={() => setReferring(false)} />}
    </>;
}

export default function EmployerDirectory(props) {
    const title = props.employer?.legal_name ?? "List of Employers";
    const { auth } = usePage().props;
    const canOpenInvitations = auth?.modules?.includes("employer_portal_invitation");
    return <main className="mx-auto w-full max-w-[1600px] space-y-4 px-4 py-5 sm:px-6">
        <Head title={title} />
        {!props.employer && <div className="flex flex-wrap items-center justify-between gap-2">
            <h1 className="text-2xl font-bold tracking-tight text-slate-950">{title}</h1>
            {canOpenInvitations &&
                <Link href="/admin/portal-invitations/employers" className={secondary}>Employer Portal Invitations</Link>}
        </div>}
        {props.employer ? <Profile key={props.employer.id} {...props} canOpenInvitations={canOpenInvitations} /> : <Directory {...props} />}
    </main>;
}
