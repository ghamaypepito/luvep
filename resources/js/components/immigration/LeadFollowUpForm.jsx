import { useForm } from '@inertiajs/react';

const inputClass = 'w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm';

export default function LeadFollowUpForm({ leadId, options, noteId, onClose }) {
    const { data, setData, post, patch, processing, errors, reset, recentlySuccessful } = useForm({
        day: '', channel: '', activity: '', date: noteId ? '' : options.today, details: '',
    });

    function save(event) {
        event.preventDefault();
        const url = `/portal/immigration/leads/${leadId}`;
        const visit = {
            preserveScroll: true,
            onSuccess: () => noteId ? onClose() : reset(),
        };
        if (noteId) {
            patch(`${url}/notes/${noteId}/follow-up`, visit);
        } else {
            post(`${url}/follow-up`, visit);
        }
    }

    const choice = (name, label, values) => (
        <label className="space-y-1 text-sm font-medium">
            <span>{label}</span>
            <select name={name} className={inputClass} value={data[name]} required onChange={(event) => setData(name, event.target.value)}>
                <option value="">Select</option>
                {Object.entries(values).map(([value, text]) => <option key={value} value={value}>{text}</option>)}
            </select>
            {errors[name] && <span className="block text-red-700" role="alert">{errors[name]}</span>}
        </label>
    );

    const form = (
        <form className="mt-4 space-y-4" onSubmit={save}>
            <p className="text-sm text-gray-600">{noteId
                ? 'Choose the activity and its original New Zealand date to add this note to your report.'
                : 'Saves a staff note on this lead and counts it in your Immigration report.'}</p>
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                {choice('day', 'Follow-up stage', Object.fromEntries(options.days.map((day) => [day, `Day ${day}`])))}
                {choice('activity', 'Activity', options.activities)}
                {choice('channel', 'Channel', options.channels)}
                <label className="space-y-1 text-sm font-medium">
                    <span>Activity date (NZ)</span>
                    <input className={inputClass} name="date" type="date" required max={options.today} value={data.date} onChange={(event) => setData('date', event.target.value)} />
                    {errors.date && <span className="block text-red-700" role="alert">{errors.date}</span>}
                </label>
            </div>
            {!noteId && <label className="block space-y-1 text-sm font-medium">
                <span>Outcome or next step (optional)</span>
                <textarea className={inputClass} name="details" rows={3} maxLength={1800} value={data.details} onChange={(event) => setData('details', event.target.value)} />
                {errors.details && <span className="block text-red-700" role="alert">{errors.details}</span>}
            </label>}
            <div className="flex items-center gap-3">
                <button type="submit" disabled={processing} className="rounded-lg bg-teal-800 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60">
                    {processing ? 'Saving…' : 'Save activity'}
                </button>
                {recentlySuccessful && <span role="status" className="text-sm text-teal-800">Activity saved.</span>}
                {noteId && <button type="button" onClick={onClose} disabled={processing} className="text-sm text-gray-600">Cancel</button>}
            </div>
        </form>
    );
    if (noteId) return form;

    return (
        <details className="rounded-2xl border border-gray-200 bg-white p-4">
            <summary className="cursor-pointer font-semibold text-gray-900">Record new lead follow-up</summary>
            {form}
        </details>
    );
}
