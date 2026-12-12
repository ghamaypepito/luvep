import { useState } from "react";
import { useForm } from "@inertiajs/react";

const fieldStyle = "mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm";
const buttonStyle = "rounded-lg bg-[#35552D] px-3 py-2 text-sm font-semibold text-white disabled:opacity-50";
const datePattern = /^\d{4}-\d{2}-\d{2}$/;

function dateLabel(value) {
    return datePattern.test(value ?? "")
        ? new Date(`${value}T00:00:00Z`).toLocaleDateString("en-NZ", { day: "numeric", month: "short", year: "numeric", timeZone: "UTC" })
        : value;
}

export function schoolEndDateLabel(records = []) {
    let latest = "";
    for (const { status, ends_on: endsOn } of records) {
        if (!["Enrolled", "Currently Studying"].includes(status) || !datePattern.test(endsOn ?? "")) continue;
        if (endsOn > latest) latest = endsOn;
    }
    return dateLabel(latest);
}

function EnrolmentDetails({ record, planned }) {
    return <dl className="grid gap-x-5 gap-y-2 sm:grid-cols-2 lg:grid-cols-5">
        {[
            ["Programme", record.program],
            ["School", record.school],
            [planned ? "Planned intake" : "Intake", dateLabel(record.intake)],
            ["Start date", dateLabel(record.starts_on)],
            ["End date", dateLabel(record.ends_on)],
        ].map(([label, value]) => <div key={label} className="min-w-0">
            <dt className="text-xs text-gray-600">{label}</dt>
            <dd className="break-words text-sm font-semibold text-gray-900">{value || "—"}</dd>
        </div>)}
    </dl>;
}

function EnrolmentEditor({ leadId, record, plan, schools, programs, statuses, close }) {
    const matches = programs.filter(program => program.title === plan.program
        && (plan.school_id ? String(plan.school_id) === String(program.school_id)
            : !plan.school || schools.some(school => school.id === program.school_id && school.name === plan.school)));
    const matched = matches.length === 1 ? matches[0] : null;
    const form = useForm({
        school_id: String(record?.school_id ?? plan.school_id ?? matched?.school_id ?? ""),
        program_id: String(record?.program_id ?? (record ? "" : matched?.id ?? "")),
        intake: record?.intake ?? (matched && !record ? plan.intake ?? "" : ""),
        starts_on: record?.starts_on ?? (matched && !record ? plan.starts_on ?? "" : ""),
        ends_on: record?.ends_on ?? "",
        status: record?.status ?? statuses[0],
        version: record?.version ?? null,
    });
    const choices = programs.filter(program => String(program.school_id) === form.data.school_id);
    const path = `/portal/education/students/${leadId}/enrolments${record ? `/${record.id}` : ""}`;
    return <form aria-label={record ? "Edit enrolment" : "Record enrolment"} className="space-y-3 rounded-xl border border-gray-200 bg-gray-50 p-4"
        onSubmit={event => { event.preventDefault(); form.post(path, { preserveScroll: true, onSuccess: close }); }}>
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            <label className="text-sm font-medium">School
                <select required className={fieldStyle} value={form.data.school_id}
                    onChange={event => form.setData({ ...form.data, school_id: event.target.value, program_id: "" })}>
                    <option value="">Select school</option>
                    {schools.map(school => <option key={school.id} value={school.id}>{school.name}</option>)}
                </select>
            </label>
            <label className="text-sm font-medium">Programme
                <select required className={fieldStyle} value={form.data.program_id} disabled={!form.data.school_id}
                    onChange={event => form.setData("program_id", event.target.value)}>
                    <option value="">{form.data.school_id && !choices.length ? "No programmes linked to this school" : "Select programme"}</option>
                    {choices.map(program => <option key={program.id} value={program.id}>{program.title}</option>)}
                </select>
            </label>
            <label className="text-sm font-medium">Enrolment status
                <select className={fieldStyle} value={form.data.status} onChange={event => form.setData("status", event.target.value)}>
                    {statuses.map(status => <option key={status}>{status}</option>)}
                </select>
            </label>
            <label className="text-sm font-medium">Intake
                <input required maxLength={120} className={fieldStyle} placeholder="e.g. 2 December 2025"
                    value={form.data.intake} onChange={event => form.setData("intake", event.target.value)} />
            </label>
            <label className="text-sm font-medium">Start date
                <input type="date" className={fieldStyle} value={form.data.starts_on} onChange={event => form.setData("starts_on", event.target.value)} />
            </label>
            <label className="text-sm font-medium">End date
                <input type="date" className={fieldStyle} min={form.data.starts_on}
                    value={form.data.ends_on} onChange={event => form.setData("ends_on", event.target.value)} />
            </label>
        </div>
        {Object.entries(form.errors).map(([field, error]) => <p key={field} role="alert" className="text-sm text-rose-700">{error}</p>)}
        <div className="flex gap-3">
            <button type="submit" disabled={form.processing || !form.data.program_id} className={buttonStyle}>Save enrolment</button>
            <button type="button" onClick={close} className="text-sm font-semibold text-gray-700">Cancel</button>
        </div>
    </form>;
}

export default function StudentEnrolmentProfile({ leadId, profile }) {
    const { records, plan, schools, programs, statuses } = profile;
    const [editing, setEditing] = useState(undefined);
    return <section aria-label="School enrolment" className="space-y-3 rounded-2xl border border-gray-100 bg-white p-4 shadow-sm sm:p-5">
        <div className="flex flex-wrap items-center justify-between gap-3">
            <h2 className="text-base font-bold text-gray-900">School enrolment</h2>
            <button type="button" onClick={() => setEditing(null)} className={buttonStyle}>Record enrolment</button>
        </div>
        {editing === null && <EnrolmentEditor key="new" {...{ leadId, plan, schools, programs, statuses }} close={() => setEditing(undefined)} />}
        {records.length === 0 && (
            Object.values(plan).some(Boolean) ? <div className="space-y-2">
                <p className="text-sm text-gray-600">Study plan on file · Enrolment to verify</p>
                <EnrolmentDetails record={plan} planned />
            </div> : <p className="text-sm text-gray-600">No school enrolment recorded.</p>
        )}
        {records.map(record => <div key={record.id} className="space-y-2 border-t border-gray-100 pt-3">
            <div className="flex items-center justify-between gap-2">
                <span className="text-sm font-medium text-gray-600">{record.status}</span>
                <button type="button" onClick={() => setEditing(record.id)} className="text-sm font-semibold text-[#35552D] underline">Edit enrolment</button>
            </div>
            {editing === record.id ? <EnrolmentEditor key={`${record.id}:${record.version}`} {...{ leadId, record, plan, schools, programs, statuses }} close={() => setEditing(undefined)} />
                : <EnrolmentDetails record={record} />}
        </div>)}
    </section>;
}
