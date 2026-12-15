import { useState } from "react";

const MONTHS = [
    "January", "February", "March", "April", "May", "June",
    "July", "August", "September", "October", "November", "December",
];

const METRICS = [
    { key: "lodged", label: "Visa Lodged", color: "text-gray-900" },
    { key: "approved", label: "Approved Visa", color: "text-emerald-700" },
    { key: "declined", label: "Declined Visa", color: "text-rose-700" },
];

const SELECT = "w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm text-gray-900";

export default function VisaStatistics({ statistics }) {
    const { years, defaultYear, defaultMonth } = statistics;
    const [year, setYear] = useState(String(defaultYear));
    const [period, setPeriod] = useState("yearly");
    const [month, setMonth] = useState(String(defaultMonth));
    const isMonthly = period === "monthly";
    const counts = isMonthly ? years[year].months[month] : years[year].total;

    return (
        <section aria-labelledby="visa-statistics-title" className="rounded-2xl border border-gray-100 bg-white p-5 sm:p-6">
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h2 id="visa-statistics-title" className="text-lg font-bold tracking-tight text-gray-900">Statistics</h2>
                    <p className="mt-0.5 text-sm text-gray-500">Counts use the saved lodgement, approval and decline dates.</p>
                </div>
                <div className="grid w-full grid-cols-2 gap-3 sm:flex sm:w-auto">
                    <label className="block min-w-24 text-xs font-semibold text-gray-700">
                        Year
                        <select className={`${SELECT} mt-1`} value={year} onChange={(event) => setYear(event.target.value)}>
                            {Object.keys(years).reverse().map((option) => <option key={option}>{option}</option>)}
                        </select>
                    </label>
                    <label className="block min-w-28 text-xs font-semibold text-gray-700">
                        Period
                        <select className={`${SELECT} mt-1`} value={period} onChange={(event) => setPeriod(event.target.value)}>
                            <option value="yearly">Yearly</option>
                            <option value="monthly">Monthly</option>
                        </select>
                    </label>
                    {isMonthly && (
                        <label className="col-span-2 block min-w-32 text-xs font-semibold text-gray-700">
                            Month
                            <select className={`${SELECT} mt-1`} value={month} onChange={(event) => setMonth(event.target.value)}>
                                {MONTHS.map((name, index) => <option key={name} value={index + 1}>{name}</option>)}
                            </select>
                        </label>
                    )}
                </div>
            </div>
            <div className="mt-5" aria-live="polite">
                <h3 className="mb-2 text-sm font-semibold text-gray-700">{isMonthly ? `${MONTHS[Number(month) - 1]} ${year}` : `${year} totals`}</h3>
                <dl className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                    {METRICS.map(({ key, label, color }) => (
                        <div key={key} className="rounded-xl bg-gray-50 px-4 py-3">
                            <dt className="text-sm font-semibold text-gray-600">{label}</dt>
                            <dd className={`mt-1 text-2xl font-bold tabular-nums ${color}`}>{counts[key].toLocaleString("en-NZ")}</dd>
                        </div>
                    ))}
                </dl>
            </div>
        </section>
    );
}
