import { Head, Link, useForm } from "@inertiajs/react";

const inputStyle = "rounded-lg border px-3 py-2";

export default function RegisterApplication() {
    const form = useForm({
        applicant_type: "individual", name: "", email: "", phone: "", location: "", company: "", verification: "send",
    });
    const isCompany = form.data.applicant_type === "company";
    const fields = {
        name: isCompany ? "Company name" : "Full name",
        email: isCompany ? "Company contact email" : "Email address",
        phone: "Phone number", location: "Country or location",
        ...(isCompany ? {} : { company: "Company (optional)" }),
    };

    return <div className="max-w-xl space-y-5">
        <Head title="Register affiliate partner" />
        <Link className="text-sm underline" href="/admin/agents/applications">All applications</Link>
        <h1 className="text-3xl font-semibold">Register affiliate partner</h1>
        <form className="space-y-4 rounded-2xl border bg-white p-6" onSubmit={event => {
            event.preventDefault();
            form.post("/admin/agents/applications/register");
        }}>
            <label className="grid gap-1 text-sm">Applicant type
                <select className={inputStyle} value={form.data.applicant_type} onChange={event => form.setData("applicant_type", event.target.value)}>
                    <option value="individual">Individual</option>
                    <option value="company">Company</option>
                </select>
            </label>
            {Object.entries(fields).map(([key, label]) => <label className="grid gap-1 text-sm" key={key}>
                {label}
                <input className={inputStyle} required={key !== "company"} type={key === "email" ? "email" : key === "phone" ? "tel" : "text"}
                    value={form.data[key]} onChange={event => form.setData(key, event.target.value)} />
                {form.errors[key] && <span role="alert" className="text-red-700">{form.errors[key]}</span>}
            </label>)}
            <fieldset className="space-y-2">
                <legend className="mb-2 text-sm font-semibold">Email verification</legend>
                {[["send", "Send verification email now"], ["defer", "Continue without sending"]].map(([value, label]) => (
                    <label key={value} className="flex items-center gap-2 text-sm">
                        <input type="radio" name="verification" value={value} checked={form.data.verification === value}
                            onChange={() => form.setData("verification", value)} />
                        {label}
                    </label>
                ))}
                {form.data.verification === "defer" && <p className="text-sm text-gray-600">You can finish registration and review now. The email remains unverified until the partner confirms it.</p>}
                {form.errors.verification && <p role="alert" className="text-sm text-red-700">{form.errors.verification}</p>}
            </fieldset>
            <button className="affiliate-button affiliate-button-primary" disabled={form.processing}>Register partner</button>
        </form>
    </div>;
}
