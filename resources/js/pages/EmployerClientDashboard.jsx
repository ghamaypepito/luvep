import { Head, Link, useForm, usePage } from "@inertiajs/react";
import { EmployerPagination } from "../components/immigration/EmployerDocuments";

export default function EmployerClientDashboard({ employer, jobChecks, stages }) {
    const form = useForm({ current_password: "", password: "", password_confirmation: "" });
    const { flash } = usePage().props;
    const fields = { current_password: "Current password", password: "New password", password_confirmation: "Confirm new password" };

    return <main className="mx-auto max-w-4xl space-y-5 p-6">
        <Head title="Employer Portal" />
        <header className="flex flex-wrap items-center justify-between gap-4">
            <h1 className="text-2xl font-bold">{employer.legal_name}</h1>
            <Link href="/logout" method="post" as="button" className="text-sm font-semibold text-teal-800">Log out</Link>
        </header>
        {flash?.success && <p role="status" className="text-sm font-medium text-teal-800">{flash.success}</p>}
        <section className="rounded-xl border bg-white p-5">
            <h2 className="mb-3 font-semibold">Your Job Checks</h2>
            {jobChecks.data.length ? <ul className="divide-y">
                {jobChecks.data.map(job => <li key={job.id} className="flex justify-between gap-3 py-2 text-sm">
                    <span>{job.role_title}</span><span>{stages[job.stage]}</span>
                </li>)}
            </ul> : <p className="text-sm text-gray-600">No Job Checks on file.</p>}
            <EmployerPagination collection={jobChecks} />
        </section>
        <details className="rounded-xl border bg-white p-5">
            <summary className="cursor-pointer font-semibold">Change password</summary>
            <form className="mt-4 max-w-sm space-y-3" onSubmit={event => {
                event.preventDefault();
                form.post("/portal/employer/password", { onSuccess: () => form.reset() });
            }}>
                {Object.entries(fields).map(([key, label]) => <label key={key} className="block text-sm">
                    {label}
                    <input className="mt-1 block w-full rounded-lg border p-2" type="password" required value={form.data[key]}
                        autoComplete={key === "current_password" ? "current-password" : "new-password"} onChange={event => form.setData(key, event.target.value)} />
                    {form.errors[key] && <span role="alert" className="text-red-800">{form.errors[key]}</span>}
                </label>)}
                <button className="rounded-lg bg-teal-800 px-3 py-2 text-sm font-semibold text-white" disabled={form.processing}>Update password</button>
            </form>
        </details>
    </main>;
}
