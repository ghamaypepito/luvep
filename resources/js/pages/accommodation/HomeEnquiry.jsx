import { Head, Link, useForm, usePage } from "@inertiajs/react";
import Navbar from "@/components/layout/Navbar";
import Footer from "@/components/layout/Footer";

const path = "/accommodation/help-me-find-a-home";
const field = "w-full rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm focus:border-emerald-700 focus:outline-none focus:ring-2 focus:ring-emerald-700/20";

function ErrorText({ error, id }) {
    return error && <p id={id} className="mt-1 text-sm text-red-700" role="alert">{error}</p>;
}

function Field({ name, label, error, children }) {
    return <div>
        <label htmlFor={name} className="mb-1.5 block text-sm font-bold">{label} <span aria-hidden="true" className="text-red-700">*</span></label>
        {children}
        <ErrorText error={error} id={name + "-error"} />
    </div>;
}

export default function HomeEnquiry({ submissionToken, suburbs, otherSuburb, furnishings, budgets, stays }) {
    const flash = usePage().props.flash;
    const { data, setData, post, errors, processing } = useForm({
        submission_token: submissionToken, full_name: "", email: "", phone: "",
        suburbs: [], other_suburb: "", home_size: "", household_size: "", furnishing: "",
        weekly_budget: "", move_in_date: "", stay_duration: "", requirements: "",
    });
    const suburbError = errors.suburbs || Object.entries(errors).find(([name]) => name.startsWith("suburbs."))?.[1];

    function control(name) {
        return {
            id: name, name, className: field, required: true, value: data[name],
            onChange: event => setData(name, event.target.value),
            "aria-invalid": Boolean(errors[name]), "aria-describedby": errors[name] ? name + "-error" : undefined,
        };
    }

    function selectSuburb(suburb, checked) {
        setData({
            ...data,
            suburbs: checked ? [...data.suburbs, suburb] : data.suburbs.filter(value => value !== suburb),
            other_suburb: suburb === otherSuburb && !checked ? "" : data.other_suburb,
        });
    }

    return <div className="flex min-h-screen flex-col bg-slate-50 font-urbanist text-slate-900">
        <Head title="Help Me Find a Home | Exalt Accommodation" />
        <Navbar />
        <main className="mx-auto w-full max-w-5xl flex-1 px-4 py-10 sm:px-8 sm:py-16">
            <Link href="/accommodation" className="text-sm font-semibold text-emerald-800 hover:underline">Back to Accommodation</Link>
            <h1 className="mt-4 text-4xl font-bold tracking-tight sm:text-5xl">Help Me Find a Home</h1>
            <p className="mt-3 text-slate-600">Tell Exalt what you’re looking for in a home in Auckland.</p>
            {flash?.success ? <p className="mt-6 rounded-xl bg-emerald-50 p-5 font-semibold text-emerald-900" role="status">{flash.success}</p> :
                <form className="mt-7 space-y-6 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-8"
                    onSubmit={event => { event.preventDefault(); post(path, { preserveScroll: true }); }}>
                    <p className="text-sm text-slate-600">All questions are required.</p>
                    <ErrorText error={errors.submission_token} id="submission-token-error" />
                    <div className="grid gap-5 sm:grid-cols-2">
                        <Field name="full_name" label="What is your full name?" error={errors.full_name}>
                            <input {...control("full_name")} autoComplete="name" maxLength={255} />
                        </Field>
                        <Field name="email" label="What is your email address?" error={errors.email}>
                            <input {...control("email")} type="email" autoComplete="email" maxLength={255} />
                        </Field>
                        <Field name="phone" label="What is your phone number?" error={errors.phone}>
                            <input {...control("phone")} type="tel" autoComplete="tel" maxLength={40} />
                        </Field>
                    </div>
                    <fieldset aria-describedby={"suburbs-help" + (suburbError ? " suburbs-error" : "")}>
                        <legend className="text-sm font-bold">Which Auckland suburbs would you prefer? <span aria-hidden="true" className="text-red-700">*</span></legend>
                        <p id="suburbs-help" className="mb-3 text-sm text-slate-600">Select at least one suburb or area.</p>
                        <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                            {suburbs.map(suburb => <label key={suburb} className="flex items-center gap-2 text-sm">
                                <input type="checkbox" name="suburbs[]" className="h-4 w-4 accent-emerald-800" checked={data.suburbs.includes(suburb)}
                                    onChange={event => selectSuburb(suburb, event.target.checked)} />
                                {suburb}
                            </label>)}
                        </div>
                        <ErrorText error={suburbError} id="suburbs-error" />
                        {data.suburbs.includes(otherSuburb) && <div className="mt-3">
                            <Field name="other_suburb" label="Please specify the other suburb or area" error={errors.other_suburb}>
                                <input {...control("other_suburb")} maxLength={255} />
                            </Field>
                        </div>}
                    </fieldset>
                    <div className="grid gap-5 sm:grid-cols-2">
                        <Field name="home_size" label="What size home are you looking for?" error={errors.home_size}>
                            <input {...control("home_size")} placeholder="e.g. 2–3 bedrooms" maxLength={255} />
                        </Field>
                        <Field name="household_size" label="How many people will live in the home?" error={errors.household_size}>
                            <input {...control("household_size")} type="number" min="1" step="1" />
                        </Field>
                    </div>
                    <fieldset aria-describedby={errors.furnishing ? "furnishing-error" : undefined}>
                        <legend className="mb-2 text-sm font-bold">What is your furnishing preference? <span aria-hidden="true" className="text-red-700">*</span></legend>
                        <div className="flex flex-wrap gap-x-6 gap-y-2">
                            {furnishings.map(option => <label key={option} className="flex items-center gap-2 text-sm">
                                <input type="radio" name="furnishing" required value={option} className="accent-emerald-800"
                                    checked={data.furnishing === option} onChange={() => setData("furnishing", option)} />
                                {option}
                            </label>)}
                        </div>
                        <ErrorText error={errors.furnishing} id="furnishing-error" />
                    </fieldset>
                    <div className="grid gap-5 sm:grid-cols-2">
                        <Field name="weekly_budget" label="What is your maximum weekly rent budget (NZD)?" error={errors.weekly_budget}>
                            <select {...control("weekly_budget")}>
                                <option value="">Select a weekly budget</option>
                                {budgets.map(amount => <option key={amount} value={amount}>{"$" + Number(amount).toLocaleString("en-NZ")}</option>)}
                            </select>
                        </Field>
                        <Field name="move_in_date" label="What is your preferred move-in date?" error={errors.move_in_date}>
                            <input {...control("move_in_date")} type="date" />
                        </Field>
                    </div>
                    <Field name="stay_duration" label="How long would you like to stay?" error={errors.stay_duration}>
                        <select {...control("stay_duration")}>
                            <option value="">Select a length of stay</option>
                            {stays.map(option => <option key={option}>{option}</option>)}
                        </select>
                    </Field>
                    <Field name="requirements" label="Is there anything else you’d like us to know about your household or what you need in a home?" error={errors.requirements}>
                        <textarea {...control("requirements")} rows={4} maxLength={4000} placeholder="Enter None if you have no additional requirements." />
                    </Field>
                    <button disabled={processing} className="w-full rounded-xl bg-emerald-800 px-5 py-3 font-bold text-white hover:bg-emerald-900 disabled:opacity-60">
                        {processing ? "Submitting…" : "Submit enquiry"}
                    </button>
                </form>}
        </main>
        <Footer />
    </div>;
}
