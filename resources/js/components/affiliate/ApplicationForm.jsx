import { useState } from "react";
import { useForm } from "@inertiajs/react";

const fields = [
    ["name", "Full name", "text", "name", 255],
    ["email", "Email address", "email", "email", 255],
    ["phone", "Phone number", "tel", "tel", 60],
    ["location", "Country or location", "text", "country-name", 255],
    ["company", "Company (optional)", "text", "organization", 255],
];

export default function ApplicationForm({ draft = null, onSuccess }) {
    const form = useForm({ ...Object.fromEntries(fields.map(([key]) => [key, draft?.[key] || ""])),
        applicant_type: draft?.applicant_type || "individual", consent: false, ...(draft ? { draft_version: draft.draft_version } : {}) });
    const [saved, setSaved] = useState(false);
    const isCompany = form.data.applicant_type === "company";
    const submit = event => {
        event.preventDefault();
        if (form.processing) return;
        const intent = event.nativeEvent.submitter?.value || "submit";
        form.transform(data => ({ ...data, company: isCompany ? undefined : data.company, intent }));
        form.post(draft?.save_url || "/affiliate/apply", { onSuccess: page => {
            // The revision belongs to this field snapshot. Error redirects can
            // refresh props while Inertia preserves older input; never pair them.
            const savedDraft = page?.props.draft;
            if (draft && savedDraft) {
                for (const key of [...fields.map(([key]) => key), 'draft_version']) form.setData(key, savedDraft[key] ?? "");
                form.setData("applicant_type", savedDraft.applicant_type || "individual");
            }
            setSaved(intent === "save"); onSuccess?.(form.data.email);
        } });
    };
    return <form onSubmit={submit} className="mt-7 space-y-5">
        <div className="grid gap-4 sm:grid-cols-2">
            <label className="grid gap-1.5 text-sm font-medium sm:col-span-2">
                Applicant type
                <select name="applicant_type" value={form.data.applicant_type}
                    onChange={e => { setSaved(false); form.setData("applicant_type", e.target.value); form.setData("name", ""); form.clearErrors("name", "applicant_type"); }}
                    aria-invalid={!!form.errors.applicant_type} aria-describedby={form.errors.applicant_type ? "applicant-type-error" : undefined}
                    className="rounded-lg border border-[#b9c8ba] bg-white px-3 py-2.5 text-base focus:outline-emerald-800">
                    <option value="individual">Individual</option>
                    <option value="company">Company</option>
                </select>
                {form.errors.applicant_type && <span id="applicant-type-error" role="alert" className="text-xs text-red-700">{form.errors.applicant_type}</span>}
            </label>
            {fields.filter(([key]) => !isCompany || key !== "company").map(([key, label, type, autoComplete, max]) => <label key={key} className={`grid gap-1.5 text-sm font-medium ${key === "name" ? "sm:col-span-2" : ""}`}>
                {isCompany && key === "name" ? "Company name" : label}
                <input name={key} type={type} required={key !== "company"} readOnly={key === "email" && !!draft} maxLength={max} autoComplete={isCompany && key === "name" ? "organization" : autoComplete}
                    value={form.data[key]} onChange={e => { setSaved(false); form.setData(key, e.target.value); }} aria-invalid={!!form.errors[key]}
                    aria-describedby={form.errors[key] ? key + "-error" : undefined}
                    className="rounded-lg border border-[#b9c8ba] bg-white px-3 py-2.5 text-base focus:outline-emerald-800 read-only:bg-[#f4f6ef]" />
                {form.errors[key] && <span id={key + "-error"} role="alert" className="text-xs text-red-700">{form.errors[key]}</span>}
            </label>)}
        </div>
        {!draft && <div>
            <label className="flex items-start gap-2 text-sm"><input type="checkbox" required name="consent" className="mt-1 accent-emerald-900"
                checked={form.data.consent} onChange={e => form.setData("consent", e.target.checked)} />I agree that EP may contact me about this affiliate application.</label>
            {form.errors.consent && <p role="alert" className="text-sm text-red-700">{form.errors.consent}</p>}
        </div>}
        {['application', 'draft_version'].map(key => form.errors[key] && <p key={key} role="alert" className="text-sm text-red-700">{form.errors[key]}</p>)}
        <p className="text-sm text-[#53655a]">{draft ? "Your verified email stays linked to this application. Save unfinished details, or submit them for EP review. Submitted details cannot be edited here."
            : `Not ready? Save with your ${isCompany ? "company name" : "full name"}, email and contact consent. We’ll email a private link so you can finish later.`}</p>
        <div className="flex flex-wrap gap-2">
            <button type="submit" name="intent" value="save" formNoValidate className="affiliate-button" disabled={form.processing}>Save application</button>
            <button type="submit" name="intent" value="submit" className="affiliate-button affiliate-button-primary" disabled={form.processing}>Submit application</button>
        </div>
        {saved && <p role="status" className="text-sm font-medium text-[#285d46]">Application saved. You can return using your private email link. Links last two days; request a fresh link if yours expires.</p>}
    </form>;
}
