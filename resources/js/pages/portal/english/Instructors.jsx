import { useRef } from "react";
import { Head, Link, useForm } from "@inertiajs/react";
import { GraduationCap, Pencil, Plus } from "lucide-react";

const base = "/portal/english/instructors";
const primaryButton = "inline-flex items-center gap-2 rounded-xl bg-emerald-800 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-900 disabled:opacity-50";
const textLink = "font-medium text-emerald-700 hover:underline";
const classStatuses = { scheduled: "Scheduled", in_progress: "In progress", completed: "Completed", cancelled: "Cancelled" };

function InstructorForm({ instructor }) {
    const dialog = useRef(null);
    const form = useForm({
        name: instructor?.name ?? "",
        email: instructor?.email ?? "",
        phone: instructor?.phone ?? "",
    });
    const title = instructor ? "Edit instructor" : "Add instructor";

    function submit(event) {
        event.preventDefault();
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                dialog.current?.close();
                if (!instructor) form.reset();
            },
        };
        if (instructor) form.patch(`${base}/${instructor.id}`, options);
        else form.post(base, options);
    }

    return <>
        <button type="button" className={primaryButton} onClick={() => {
            form.clearErrors();
            form.setData({ name: instructor?.name ?? "", email: instructor?.email ?? "", phone: instructor?.phone ?? "" });
            dialog.current.showModal();
        }}>
            {instructor ? <Pencil size={15} /> : <Plus size={15} />} {title}
        </button>
        <dialog ref={dialog} aria-labelledby="instructor-form-title"
            className="fixed inset-0 m-auto w-[calc(100%-2rem)] max-w-lg rounded-2xl bg-white p-6 text-gray-900 shadow-xl backdrop:bg-black/40">
            <form onSubmit={submit} className="space-y-4">
                <h2 id="instructor-form-title" className="text-lg font-bold">{title}</h2>
                {[
                    { key: "name", label: "Name", type: "text", required: true, maxLength: 255 },
                    { key: "email", label: "Email", type: "email", maxLength: 255 },
                    { key: "phone", label: "Phone", type: "tel", maxLength: 50 },
                ].map(field => <label key={field.key} className="block text-sm font-medium">
                    {field.label}
                    <input type={field.type} required={field.required} maxLength={field.maxLength}
                        value={form.data[field.key]} onChange={event => form.setData(field.key, event.target.value)}
                        disabled={form.processing} className="mt-1 w-full rounded-xl border border-gray-200 px-3 py-2" />
                    {form.errors[field.key] && <span role="alert" className="mt-1 block text-xs text-red-700">{form.errors[field.key]}</span>}
                </label>)}
                <div className="flex justify-end gap-2">
                    <button type="button" disabled={form.processing} onClick={() => dialog.current.close()}
                        className="rounded-lg px-3 py-2 text-sm">Cancel</button>
                    <button type="submit" disabled={form.processing} className={primaryButton}>Save instructor</button>
                </div>
            </form>
        </dialog>
    </>;
}

export default function Instructors({ instructors = [], instructor = null, classes = [] }) {
    if (instructor) {
        return <div className="mx-auto max-w-7xl space-y-6">
            <Head title={instructor.name} />
            <Link href={base} className={`text-sm ${textLink}`}>Back to instructors</Link>
            <section className="rounded-3xl border border-gray-100 bg-white p-6 shadow-sm">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <h1 className="text-2xl font-bold text-gray-900">{instructor.name}</h1>
                    <InstructorForm instructor={instructor} />
                </div>
                <dl className="mt-4 grid gap-4 text-sm sm:grid-cols-2">
                    <div className="break-words"><dt className="text-gray-500">Email</dt><dd>{instructor.email || "—"}</dd></div>
                    <div className="break-words"><dt className="text-gray-500">Phone</dt><dd>{instructor.phone || "—"}</dd></div>
                </dl>
            </section>
            <section aria-labelledby="instructor-learners" className="overflow-hidden rounded-3xl border border-gray-100 bg-white shadow-sm">
                <h2 id="instructor-learners" className="border-b border-gray-100 px-6 py-4 text-lg font-semibold">Classes and learners</h2>
                {classes.length === 0 && <p className="px-6 py-8 text-sm text-gray-500">No classes assigned.</p>}
                {classes.map(group => <div key={group.id} className="border-b border-gray-100 px-6 py-4 last:border-0">
                    <div className="flex flex-wrap items-center gap-3">
                        <Link href={`/portal/english/classes/${group.id}`} className={textLink}>{group.name}</Link>
                        <span className="text-xs text-gray-500">{classStatuses[group.status]}</span>
                    </div>
                    {group.learners.length === 0 ? <p className="mt-2 text-sm text-gray-500">No learners enrolled.</p> :
                        <ul className="mt-2 divide-y divide-gray-100 text-sm">
                            {group.learners.map(learner => <li key={learner.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                                <div className="flex flex-wrap items-baseline gap-2">
                                    <Link className={textLink} href={`/portal/english/leads/${learner.id}`}>{learner.name}</Link>
                                    {learner.reference && <span className="text-xs text-gray-500">{learner.reference}</span>}
                                </div>
                                <span className="text-xs text-gray-500">{learner.status === "completed" ? "Completed" : "Enrolled"}</span>
                            </li>)}
                        </ul>}
                </div>)}
            </section>
        </div>;
    }

    return <div className="mx-auto max-w-7xl space-y-6">
        <Head title="English Instructors" />
        <header className="flex flex-wrap items-center justify-between gap-4">
            <h1 className="flex items-center gap-2 text-2xl font-bold text-gray-900">
                <GraduationCap className="h-6 w-6 text-emerald-600" /> Instructors
            </h1>
            <InstructorForm />
        </header>
        <div className="overflow-x-auto rounded-3xl border border-gray-100 bg-white shadow-sm">
            <table className="w-full text-left text-sm">
                <thead className="bg-gray-50 text-xs font-semibold uppercase tracking-wider text-gray-500">
                    <tr><th scope="col" className="px-6 py-3">Instructor</th><th scope="col" className="px-6 py-3">Email</th><th scope="col" className="px-6 py-3">Phone</th></tr>
                </thead>
                <tbody className="divide-y divide-gray-100">
                    {instructors.length === 0 && <tr><td colSpan={3} className="px-6 py-10 text-center text-gray-500">No instructors added yet.</td></tr>}
                    {instructors.map(person => <tr key={person.id}>
                        <td className="px-6 py-3"><Link href={`${base}/${person.id}`} className={textLink}>{person.name}</Link></td>
                        <td className="px-6 py-3">{person.email || "—"}</td>
                        <td className="px-6 py-3">{person.phone || "—"}</td>
                    </tr>)}
                </tbody>
            </table>
        </div>
    </div>;
}
