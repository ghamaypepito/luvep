import React, { useState } from "react";
import axios from "axios";
import { Head, useForm } from "@inertiajs/react";
import { CheckCircle2, Upload, FileText, Plus, Trash2 } from "lucide-react";

const PRIMARY = "#1F5A8B";

const emptyOccupant = () => ({
    document_key: window.crypto.randomUUID(), full_name: "", id_number: "", dob: "", age: "",
    relationship: "", email: "", mobile: "", visa_type: "", valid_id: null, visa: null,
});

function Field({ label, htmlFor, hint, required, error, children }) {
    return (
        <div className="space-y-1.5">
            <label htmlFor={htmlFor} className="block text-sm font-semibold text-gray-800">
                {label} {required && <span className="text-rose-500">*</span>}
            </label>
            {hint && <p className="text-xs italic text-gray-500">{hint}</p>}
            {children}
            {error && <p className="text-xs font-medium text-rose-600">{error}</p>}
        </div>
    );
}

function SectionCard({ n, title, description, children }) {
    return (
        <section className="rounded-2xl border border-gray-100 bg-white p-6 shadow-sm sm:p-7">
            <div className="mb-5 border-b border-gray-100 pb-4">
                <p className="text-[11px] font-bold uppercase tracking-[0.18em]" style={{ color: PRIMARY }}>Section {n}</p>
                <h2 className="mt-0.5 text-lg font-bold text-gray-900">{title}</h2>
                {description && <p className="mt-2 whitespace-pre-line text-sm leading-relaxed text-gray-600">{description}</p>}
            </div>
            <div className="space-y-5">{children}</div>
        </section>
    );
}

const inputClass = "w-full rounded-xl border border-gray-200 px-4 py-2.5 text-sm text-gray-900 outline-none focus:border-[#1F5A8B] focus:ring-2 focus:ring-[#1F5A8B]/20";

function FileInput({ id, value, onChange, disabled = false }) {
    return (
        <div>
            <label htmlFor={id} className={`flex cursor-pointer items-center justify-between gap-3 rounded-xl border border-dashed px-4 py-3 text-sm transition-colors ${value ? "border-emerald-300 bg-emerald-50/50" : "border-gray-300 hover:border-[#1F5A8B]"}`}>
                <span className="flex items-center gap-2 text-gray-600">
                    {value ? <FileText size={16} className="text-emerald-600" /> : <Upload size={16} className="text-gray-400" />}
                    <span className="truncate">{value ? value.name : "Choose a file (PDF or image, up to 20MB)"}</span>
                </span>
                <span className="shrink-0 rounded-lg px-3 py-1 text-xs font-semibold text-white" style={{ backgroundColor: PRIMARY }}>{disabled ? "Uploading…" : value ? "Change" : "Upload"}</span>
            </label>
            <input id={id} type="file" accept=".pdf,.jpg,.jpeg,.png,.heic,.webp" disabled={disabled} className="hidden" onChange={(e) => {
                const file = e.target.files?.[0];
                e.target.value = "";
                if (file) onChange(file);
            }} />
        </div>
    );
}

function OccupantDocumentInput({ id, applicant, kind, label, error, onUploaded, onUploadChange, preview }) {
    const [name, setName] = useState(null);
    const [uploading, setUploading] = useState(false);
    const [uploadError, setUploadError] = useState(null);
    const upload = async (file) => {
        setUploadError(null);
        if (file.size > 20 * 1024 * 1024) {
            setUploadError("Choose a file up to 20 MB.");
            return;
        }
        if (preview) {
            onUploaded("preview");
            setName(file.name);
            return;
        }

        setUploading(true);
        onUploadChange(1);
        try {
            const body = new FormData();
            body.append("applicant", applicant.document_key);
            body.append("kind", kind);
            body.append("file", file);
            const { data } = await axios.post("/apply/pre-tenancy/occupant-document", body, {
                headers: { Accept: "application/json" },
            });
            onUploaded(data.token);
            setName(data.name);
        } catch (failure) {
            setUploadError(failure.response?.data?.errors?.file?.[0] || "The file could not be uploaded. Please try again.");
        } finally {
            onUploadChange(-1);
            setUploading(false);
        }
    };

    return (
        <Field label={label} htmlFor={id} required error={uploadError || error}>
            <FileInput id={id} value={applicant[kind] ? { name: name || "File uploaded" } : null} onChange={upload} disabled={uploading} />
        </Field>
    );
}

function RadioGroup({ options, value, onChange, name, error }) {
    return (
        <div className="space-y-2">
            {options.map((opt) => (
                <label key={opt} className={`flex cursor-pointer items-center gap-3 rounded-xl border px-4 py-2.5 text-sm transition-colors ${value === opt ? "border-[#1F5A8B] bg-[#1F5A8B]/5 font-medium text-gray-900" : "border-gray-200 text-gray-700 hover:border-gray-300"}`}>
                    <input type="radio" name={name} checked={value === opt} onChange={() => onChange(opt)} className="h-4 w-4 accent-[#1F5A8B]" />
                    {opt}
                </label>
            ))}
            {error && <p className="text-xs font-medium text-rose-600">{error}</p>}
        </div>
    );
}

export default function PreTenancyForm({ token, completed = false, prefill = {}, options = {}, general = false, renewal = false, submitUrl, citizenshipOption }) {
    const { data, setData, post, processing, errors, clearErrors } = useForm({
        full_legal_name: prefill.full_legal_name || "",
        id_number: prefill.id_number || "",
        age: prefill.age || "",
        email: prefill.email || "",
        mobile: prefill.mobile || "",
        current_address: prefill.current_address || "",
        visa_type: prefill.visa_type || "",
        has_additional_occupants: "no",
        occupants: [],
        valid_id: null,
        visa: null,
        account_name: "",
        account_number: "",
        property_address: prefill.property_address || "",
        move_in_date: prefill.move_in_date || "",
        length_of_stay: prefill.length_of_stay || "",
        room_type: prefill.room_type || "",
        rent_funding: prefill.rent_funding || "",
        rent_funding_other: "",
        referee_name: "",
        referee_phone: "",
        referee_email: "",
        arriving_from_overseas: "",
        welcome_packages: [],
    });
    const [uploadsInProgress, setUploadsInProgress] = useState(0);
    const trackUpload = (change) => setUploadsInProgress((count) => count + change);
    const welcomePackages = Object.entries(options.welcome_packages || {});
    const welcomeTotal = welcomePackages.reduce((total, [key, item]) =>
        total + (data.welcome_packages.includes(key) ? item.price : 0), 0);

    const setOccupant = (applicantKey, field, value) => setData((previous) => ({
        ...previous,
        occupants: previous.occupants.map((occupant) => occupant.document_key === applicantKey
            ? { ...occupant, [field]: value }
            : occupant),
    }));
    const addOccupant = () => setData((previous) => ({
        ...previous,
        occupants: previous.occupants.length < 30 ? [...previous.occupants, emptyOccupant()] : previous.occupants,
    }));
    const removeOccupant = (applicantKey) => {
        const occupantErrors = Object.keys(errors).filter((key) => key.startsWith("occupants."));
        if (occupantErrors.length) clearErrors(...occupantErrors);
        setData((previous) => ({
            ...previous,
            occupants: previous.occupants.filter((occupant) => occupant.document_key !== applicantKey),
        }));
    };
    const setOccupantVisaType = (i, value) => {
        clearErrors(`occupants.${i}.visa`);
        setData((previous) => ({
            ...previous,
            occupants: previous.occupants.map((occupant, index) => index === i
                ? { ...occupant, visa_type: value, visa: value === citizenshipOption ? null : occupant.visa }
                : occupant),
        }));
    };
    const setOccupantDocument = (key, kind, token) => {
        const index = data.occupants.findIndex((occupant) => occupant.document_key === key);
        if (index >= 0) clearErrors(`occupants.${index}.${kind}`);
        setData((previous) => ({
            ...previous,
            occupants: previous.occupants.map((occupant) => occupant.document_key === key
                && (kind !== "visa" || !citizenshipOption || occupant.visa_type !== citizenshipOption)
                ? { ...occupant, [kind]: token }
                : occupant),
        }));
    };
    const setOccupantsYesNo = (yes) => {
        setData((prev) => ({
            ...prev,
            has_additional_occupants: yes ? "yes" : "no",
            // Guarantee at least one row to fill when they switch to "Yes".
            occupants: yes && prev.occupants.length === 0 ? [emptyOccupant()] : prev.occupants,
        }));
    };

    // The local /dev/pre-tenancy preview uses a fake token — never post it (that
    // 404s); just show the thank-you so the whole flow can be reviewed.
    const [previewDone, setPreviewDone] = useState(false);
    const [submitError, setSubmitError] = useState(null);
    const submit = (e) => {
        e.preventDefault();
        if (uploadsInProgress) return;
        setSubmitError(null);
        if (token === "preview") {
            setPreviewDone(true);
            window.scrollTo({ top: 0, behavior: "smooth" });
            return;
        }
        // The standalone/general form posts to its own endpoint (no token);
        // the onboarding form posts to its tokenised endpoint. The general form
        // redirects back to a blank form, so keep component state (preserveState)
        // and flip to the thank-you ourselves — otherwise Inertia remounts the
        // page and the thank-you never shows.
        post(submitUrl ?? (general ? "/apply/pre-tenancy" : `/pre-tenancy/${token}`), {
            forceFormData: true,
            preserveScroll: false,
            preserveState: general ? true : undefined,
            onSuccess: (page) => {
                const { success, error } = page.props.flash || {};
                if (error) setSubmitError(error);
                if (general && !renewal && success) {
                    setPreviewDone(true);
                    window.scrollTo({ top: 0, behavior: "smooth" });
                }
            },
        });
    };

    if (completed || previewDone) {
        return (
            <div className="min-h-screen bg-[#eef0f4]">
                <Head title="Pre-Tenancy Form — Submitted" />
                <div className="mx-auto flex min-h-screen max-w-lg items-center justify-center px-4">
                    <div className="rounded-3xl border border-gray-100 bg-white p-10 text-center shadow-sm">
                        <CheckCircle2 size={48} className="mx-auto text-emerald-500" />
                        <h1 className="mt-4 text-2xl font-bold text-gray-900">Thank you!</h1>
                        <p className="mt-3 text-sm leading-relaxed text-gray-600">{renewal
                            ? 'We’ve received your renewal form. Our team will contact you about your renewal agreement.'
                            : 'We’ve received your Pre-Tenancy form. Our team will now prepare your tenancy agreement and send it through for signing within 24 hours.'}</p>
                        <p className="mt-4 text-sm text-gray-500">We&rsquo;re looking forward to having you with us 😊</p>
                    </div>
                </div>
            </div>
        );
    }

    const isCitizen = Boolean(citizenshipOption && data.visa_type === citizenshipOption);
    const applicantOptions = [...new Set([citizenshipOption, ...(options.visa_types || [])].filter(Boolean))];
    const setApplicantVisaType = (value) => {
        if (citizenshipOption && value === citizenshipOption) {
            setData((previous) => ({ ...previous, visa_type: value, visa: null }));
            clearErrors("visa");
        } else {
            setData("visa_type", value);
        }
    };
    const occupantError = (i, key) => errors[`occupants.${i}.${key}`];

    return (
        <div className="min-h-screen bg-[#eef0f4]">
            <Head title="Pre-Tenancy Form" />

            {/* Local dev preview only — this token never posts to a real record.
                Makes the preview impossible to mistake for the emailed form. */}
            {token === "preview" && (
                <div className="bg-amber-500 px-4 py-2 text-center text-sm font-semibold text-white">
                    PREVIEW — submitting here does nothing. Use the real emailed link (Copy link on the onboarding record) to submit for real.
                </div>
            )}

            {/* Header */}
            <header className="px-4 pt-8 pb-6 text-center">
                <div className="mx-auto max-w-3xl">
                    <h1 className="text-2xl font-bold text-gray-900 sm:text-3xl">{renewal ? 'Pre-Tenancy Form for Renewal' : 'Pre-Tenancy Form'}</h1>
                    <p className="mt-2 text-sm text-gray-600">Please complete this form so we can prepare your tenancy documents. Fields marked <span className="text-rose-500">*</span> are required.</p>
                    <img src="/images/pretenacybanner.png" alt="Pre-Tenancy" className="mx-auto mt-6 w-full max-w-2xl rounded-2xl shadow-sm" />
                </div>
            </header>

            <form onSubmit={submit} className="mx-auto max-w-3xl space-y-5 px-4 pb-20">
                {/* Section 1 — Applicant */}
                {submitError && <p role="alert" className="rounded-xl bg-rose-50 p-4 text-sm text-rose-800">{submitError}</p>}
                <SectionCard n="1" title="Tenant 1 — Your details">
                    <Field label="Full Legal Name (First, Middle, Surname)" hint="As per your valid ID" required error={errors.full_legal_name}>
                        <input className={inputClass} value={data.full_legal_name} onChange={(e) => setData("full_legal_name", e.target.value)} />
                    </Field>
                    <Field label="Passport / Driver Licence Number" hint="As per Passport or Driver Licence" required error={errors.id_number}>
                        <input className={inputClass} value={data.id_number} onChange={(e) => setData("id_number", e.target.value)} />
                    </Field>
                    <div className="grid gap-5 sm:grid-cols-2">
                        <Field label="Age" required error={errors.age}>
                            <input className={inputClass} value={data.age} onChange={(e) => setData("age", e.target.value)} />
                        </Field>
                        <Field label="Mobile Number" required error={errors.mobile}>
                            <input className={inputClass} value={data.mobile} onChange={(e) => setData("mobile", e.target.value)} />
                        </Field>
                    </div>
                    <Field label="Email Address" required error={errors.email}>
                        <input type="email" className={inputClass} value={data.email} onChange={(e) => setData("email", e.target.value)} />
                    </Field>
                    <Field label="Current Address" required error={errors.current_address}>
                        <input className={inputClass} value={data.current_address} onChange={(e) => setData("current_address", e.target.value)} />
                    </Field>
                    <Field label="Citizenship or Visa Type" htmlFor="applicant-visa-type" error={errors.visa_type}>
                        <select id="applicant-visa-type" className={inputClass} value={data.visa_type} onChange={(e) => setApplicantVisaType(e.target.value)}>
                            <option value="">Select citizenship or visa type…</option>
                            {applicantOptions.map((v) => (
                                <option key={v} value={v}>{v}</option>
                            ))}
                            {data.visa_type && !applicantOptions.includes(data.visa_type) && (
                                <option value={data.visa_type}>{data.visa_type}</option>
                            )}
                        </select>
                    </Field>
                    <div className="space-y-4 border-t border-gray-100 pt-4">
                        <h3 className="text-sm font-bold text-gray-900">Documents</h3>
                        <Field label="Upload Valid ID (Passport or Driver's Licence)" htmlFor="valid_id" required error={errors.valid_id}>
                            <FileInput id="valid_id" value={data.valid_id} onChange={(file) => setData("valid_id", file)} />
                        </Field>
                        {!isCitizen && <Field label="Upload Visa" htmlFor="visa" required error={errors.visa}>
                            <FileInput id="visa" value={data.visa} onChange={(file) => setData("visa", file)} />
                        </Field>}
                    </div>
                </SectionCard>

                {/* Section 2 — Other Occupants (with a dynamic occupant list) */}
                <SectionCard n="2" title="Other Subtenants">
                    <Field label="Are there any additional subtenants staying with you?" hint="If yes, add each subtenant's details below — you can add as many as you need." required error={errors.has_additional_occupants}>
                        <RadioGroup name="has_occ" options={["No (Just me)", "Yes"]} value={data.has_additional_occupants === "yes" ? "Yes" : "No (Just me)"} onChange={(v) => setOccupantsYesNo(v === "Yes")} />
                    </Field>

                    {errors.occupants && <p className="text-xs font-medium text-rose-600">{errors.occupants}</p>}
                    {data.has_additional_occupants === "yes" && (
                        <div className="space-y-4">
                            {data.occupants.map((occ, i) => (
                                <div key={occ.document_key} className="rounded-2xl border border-gray-200 p-4 sm:p-5">
                                    <div className="mb-4 flex items-center justify-between">
                                        <h3 className="text-sm font-bold text-gray-900">Tenant {i + 2}</h3>
                                        {data.occupants.length > 1 && (
                                            <button type="button" onClick={() => removeOccupant(occ.document_key)} className="inline-flex items-center gap-1 text-xs font-semibold text-rose-600 hover:text-rose-700">
                                                <Trash2 size={13} /> Remove
                                            </button>
                                        )}
                                    </div>
                                    <div className="space-y-4">
                                        <Field label="Full Name" hint="First, Middle, Last Name as per ID" required error={occupantError(i, "full_name")}>
                                            <input className={inputClass} value={occ.full_name} onChange={(e) => setOccupant(occ.document_key, "full_name", e.target.value)} />
                                        </Field>
                                        <div className="grid gap-4 sm:grid-cols-2">
                                            <Field label="Passport / Driver's Licence" error={occupantError(i, "id_number")}>
                                                <input className={inputClass} value={occ.id_number} onChange={(e) => setOccupant(occ.document_key, "id_number", e.target.value)} />
                                            </Field>
                                            <Field label="Date of Birth" error={occupantError(i, "dob")}>
                                                <input type="date" className={inputClass} value={occ.dob} onChange={(e) => setOccupant(occ.document_key, "dob", e.target.value)} />
                                            </Field>
                                            <Field label="Age" error={occupantError(i, "age")}>
                                                <input className={inputClass} value={occ.age} onChange={(e) => setOccupant(occ.document_key, "age", e.target.value)} />
                                            </Field>
                                            <Field label="Relationship to Main Tenant" error={occupantError(i, "relationship")}>
                                                <input className={inputClass} value={occ.relationship} onChange={(e) => setOccupant(occ.document_key, "relationship", e.target.value)} />
                                            </Field>
                                        </div>
                                        <Field label="Email Address" hint="If the additional subtenant is under 18 years old, this is optional." error={occupantError(i, "email")}>
                                            <input type="email" className={inputClass} value={occ.email} onChange={(e) => setOccupant(occ.document_key, "email", e.target.value)} />
                                        </Field>
                                        <Field label="Mobile Number" hint="If the additional subtenant is under 18 years old, this is optional." error={occupantError(i, "mobile")}>
                                            <input className={inputClass} value={occ.mobile} onChange={(e) => setOccupant(occ.document_key, "mobile", e.target.value)} />
                                        </Field>
                                        <Field label="Citizenship or Visa Type" htmlFor={`occupant-${i}-visa-type`} error={occupantError(i, "visa_type")}>
                                            <select id={`occupant-${i}-visa-type`} className={inputClass} value={occ.visa_type || ""} onChange={(e) => setOccupantVisaType(i, e.target.value)}>
                                                <option value="">Select citizenship or visa type…</option>
                                                {applicantOptions.map((v) => (
                                                    <option key={v} value={v}>{v}</option>
                                                ))}
                                                {occ.visa_type && !applicantOptions.includes(occ.visa_type) && (
                                                    <option value={occ.visa_type}>{occ.visa_type}</option>
                                                )}
                                            </select>
                                        </Field>
                                        <div className="space-y-4 border-t border-gray-100 pt-4">
                                            <h4 className="text-sm font-bold text-gray-900">Documents</h4>
                                            <OccupantDocumentInput id={`occupant-${i}-valid-id`} applicant={occ} kind="valid_id"
                                                label="Upload Valid ID (Passport or Driver's Licence)" error={occupantError(i, "valid_id")}
                                                onUploaded={(value) => setOccupantDocument(occ.document_key, "valid_id", value)}
                                                onUploadChange={trackUpload} preview={token === "preview"} />
                                            {(!citizenshipOption || occ.visa_type !== citizenshipOption) && (
                                                <OccupantDocumentInput id={`occupant-${i}-visa`} applicant={occ} kind="visa" label="Upload Visa"
                                                    error={occupantError(i, "visa")} onUploaded={(value) => setOccupantDocument(occ.document_key, "visa", value)}
                                                    onUploadChange={trackUpload} preview={token === "preview"} />
                                            )}
                                        </div>
                                    </div>
                                </div>
                            ))}
                            <button type="button" onClick={addOccupant} disabled={data.occupants.length >= 30} className="inline-flex items-center gap-2 rounded-xl border border-dashed border-[#1F5A8B] px-4 py-2.5 text-sm font-semibold text-[#1F5A8B] transition-colors hover:bg-[#1F5A8B]/5">
                                <Plus size={15} /> Add another subtenant
                            </button>
                        </div>
                    )}
                </SectionCard>

                {/* Section 7 — Bank Details */}
                <SectionCard n="3" title="Bank Details" description={"These bank details will be used for your bond refund at the end of your tenancy. By providing these details, you confirm that this bank account belongs to you.\nWe expect weekly rent and utility payments to be made from this account. This information is kept confidential and used for tenancy administration purposes only."}>
                    <Field label="Account name" required error={errors.account_name}>
                        <input className={inputClass} value={data.account_name} onChange={(e) => setData("account_name", e.target.value)} />
                    </Field>
                    <Field label="Account number" required error={errors.account_number}>
                        <input className={inputClass} value={data.account_number} onChange={(e) => setData("account_number", e.target.value)} />
                    </Field>
                </SectionCard>

                {/* Section 8 — Tenancy Details */}
                <SectionCard n="4" title="Tenancy Details">
                    <Field label="Property Address" required error={errors.property_address}>
                        <select className={inputClass} value={data.property_address} onChange={(e) => setData("property_address", e.target.value)}>
                            <option value="">Select a property…</option>
                            {(options.properties || []).map((p) => (
                                <option key={p} value={p}>{p}</option>
                            ))}
                            {/* Preserve a prefilled address that isn't in the current property list. */}
                            {data.property_address && !(options.properties || []).includes(data.property_address) && (
                                <option value={data.property_address}>{data.property_address}</option>
                            )}
                        </select>
                    </Field>
                    <Field label="Move-in Date" required error={errors.move_in_date}>
                        <input type="date" className={inputClass} value={data.move_in_date} onChange={(e) => setData("move_in_date", e.target.value)} />
                    </Field>
                    <Field label="Intended Length of Stay" required error={errors.length_of_stay}>
                        <RadioGroup name="stay" options={options.lengths || []} value={data.length_of_stay} onChange={(v) => setData("length_of_stay", v)} error={errors.length_of_stay} />
                    </Field>
                    <Field label="Room Type" required error={errors.room_type}>
                        <RadioGroup name="room" options={options.room_types || []} value={data.room_type} onChange={(v) => setData("room_type", v)} error={errors.room_type} />
                    </Field>
                    <Field label="How will you primarily fund your rent payments?" required error={errors.rent_funding}>
                        <RadioGroup name="fund" options={options.funding || []} value={data.rent_funding} onChange={(v) => setData("rent_funding", v)} error={errors.rent_funding} />
                        {data.rent_funding === "Other" && (
                            <input className={`${inputClass} mt-2`} placeholder="Please specify" value={data.rent_funding_other} onChange={(e) => setData("rent_funding_other", e.target.value)} />
                        )}
                        {errors.rent_funding_other && <p className="mt-1 text-xs font-medium text-rose-600">{errors.rent_funding_other}</p>}
                    </Field>
                </SectionCard>

                {/* Section 9 — Reference */}
                <SectionCard n="5" title="Reference" description={"Please provide the contact details of your current landlord or most recent landlord. This must be from the person or property manager responsible for the property you currently live in.\nWe do not accept references from friends, family members, co-workers, or personal acquaintances."}>
                    <Field label="Full name of referee" required error={errors.referee_name}>
                        <input className={inputClass} value={data.referee_name} onChange={(e) => setData("referee_name", e.target.value)} />
                    </Field>
                    <Field label="Referee's phone number" required error={errors.referee_phone}>
                        <input className={inputClass} value={data.referee_phone} onChange={(e) => setData("referee_phone", e.target.value)} />
                    </Field>
                    <Field label="Referee's email address" required error={errors.referee_email}>
                        <input type="email" className={inputClass} value={data.referee_email} onChange={(e) => setData("referee_email", e.target.value)} />
                    </Field>
                </SectionCard>

                <SectionCard n="6" title="Exalt Welcome Packages (Optional)">
                    <fieldset>
                        <legend className="mb-2 text-sm font-semibold text-gray-900">Are you arriving in New Zealand from overseas?</legend>
                        <div className="flex gap-5">
                            {["yes", "no"].map((choice) => (
                                <label key={choice} className="flex items-center gap-2 text-sm">
                                    <input type="radio" name="arriving_from_overseas" value={choice} checked={data.arriving_from_overseas === choice}
                                        onChange={() => setData((previous) => ({
                                            ...previous, arriving_from_overseas: choice,
                                            welcome_packages: choice === "yes" ? previous.welcome_packages : [],
                                        }))} />
                                    {choice === "yes" ? "Yes" : "No"}
                                </label>
                            ))}
                        </div>
                        {errors.arriving_from_overseas && <p role="alert" className="text-sm text-rose-600">{errors.arriving_from_overseas}</p>}
                    </fieldset>
                    {data.arriving_from_overseas === "yes" && (
                        <fieldset className="space-y-3">
                            <legend className="sr-only">Select any welcome packages</legend>
                            {welcomePackages.map(([key, item]) => (
                                <label key={key} className="flex cursor-pointer items-start gap-3 rounded-xl border border-blue-100 bg-blue-50/50 p-4">
                                    <input type="checkbox" className="mt-1 size-4 shrink-0 accent-[#1F5A8B]" checked={data.welcome_packages.includes(key)}
                                        onChange={(event) => setData("welcome_packages", event.target.checked
                                            ? [...data.welcome_packages, key] : data.welcome_packages.filter((choice) => choice !== key))} />
                                    <span className="min-w-0 flex-1">
                                        <span className="flex flex-wrap justify-between gap-x-3 font-semibold text-gray-900">
                                            <span>{item.name}</span><span>${item.price} NZD</span>
                                        </span>
                                        {item.inclusions.map((line) => <span key={line} className="mt-1 block text-sm text-gray-700">{line}</span>)}
                                    </span>
                                </label>
                            ))}
                            {Object.entries(errors).filter(([key]) => key === "welcome_packages" || key.startsWith("welcome_packages."))
                                .map(([key, error]) => <p key={key} role="alert" className="text-sm text-rose-600">{error}</p>)}
                            <p className="text-sm text-gray-600">{options.welcome_package_service_note}</p>
                            <p aria-live="polite" className="flex justify-between gap-3 rounded-xl bg-blue-100 p-3 font-bold text-blue-950">
                                <span>Total selected packages</span><span>${welcomeTotal} NZD</span>
                            </p>
                        </fieldset>
                    )}
                </SectionCard>

                <div className="flex items-center justify-end gap-3 pt-2">
                    <button type="submit" disabled={processing || uploadsInProgress > 0} className="inline-flex items-center gap-2 rounded-full px-8 py-3 text-sm font-bold text-white shadow-sm transition-opacity disabled:opacity-50" style={{ backgroundColor: PRIMARY }}>
                        {processing ? "Submitting…" : uploadsInProgress ? "Uploading documents…" : "Submit form"}
                    </button>
                </div>
            </form>
        </div>
    );
}
