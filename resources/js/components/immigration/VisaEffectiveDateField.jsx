export default function VisaEffectiveDateField({ value, onChange, required = false }) {
    const max = new Date().toLocaleDateString("en-CA", { timeZone: "Pacific/Auckland" });
    return (
        <label className="block text-xs font-semibold text-gray-700">
            Effective date (NZ){required ? "" : " (if known)"}
            <input type="date" required={required} max={max} value={value} onChange={event => onChange(event.target.value)}
                className="mt-1 block rounded-md border border-gray-200 px-3 py-2 text-sm font-normal" />
        </label>
    );
}
