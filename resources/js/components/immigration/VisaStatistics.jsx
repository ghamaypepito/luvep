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
const PERCENT_CHANGE = new Intl.NumberFormat("en-NZ", {
    style: "percent",
    maximumFractionDigits: 1,
    signDisplay: "exceptZero",
});

function StatisticsTable({ heading, children, periodLabel }) {
    return (
        <div className="overflow-x-auto rounded-xl border border-gray-100">
            <table aria-labelledby={heading} className="w-full text-left text-sm">
                <thead className="bg-gray-50 text-gray-600">
                    <tr>
                        <th scope="col" className="px-4 py-2.5">{periodLabel}</th>
                        {METRICS.map(({ key, label }) => (
                            <th key={key} scope="col" className="px-4 py-2.5 text-right">{label}</th>
                        ))}
                    </tr>
                </thead>
                <tbody className="divide-y divide-gray-100">{children}</tbody>
            </table>
        </div>
    );
}

function AllMonths({ year, months }) {
    return (
        <>
            <h3 id="visa-monthly-breakdown" className="mb-2 text-sm font-semibold text-gray-700">Monthly breakdown for {year}</h3>
            <StatisticsTable heading="visa-monthly-breakdown" periodLabel="Month">
                {MONTHS.map((name, index) => (
                    <tr key={name}>
                        <th scope="row" className="whitespace-nowrap px-4 py-2.5 font-medium text-gray-800">{name} {year}</th>
                        {METRICS.map(({ key }) => (
                            <td key={key} className="px-4 py-2.5 text-right tabular-nums text-gray-900">
                                {months[index + 1][key].toLocaleString("en-NZ")}
                            </td>
                        ))}
                    </tr>
                ))}
            </StatisticsTable>
        </>
    );
}

function YearComparison({ years, currentYear }) {
    return (
        <section aria-labelledby="visa-year-comparison" className="mt-6 border-t border-gray-100 pt-5">
            <h3 id="visa-year-comparison" className="text-base font-semibold text-gray-900">Year-over-year comparison</h3>
            <p className="mb-3 mt-1 text-sm text-gray-500">
                Percentage changes compare with the previous calendar year. A dash means the previous count was zero or unavailable.
            </p>
            <StatisticsTable heading="visa-year-comparison" periodLabel="Year">
                {Object.entries(years).map(([year, { total }]) => {
                    const previous = years[Number(year) - 1]?.total;
                    return (
                        <tr key={year}>
                            <th scope="row" className="px-4 py-3 font-semibold text-gray-900">
                                {year}
                                {Number(year) === currentYear && <span className="block text-xs font-normal text-gray-500">In progress</span>}
                            </th>
                            {METRICS.map(({ key }) => (
                                <td key={key} className="px-4 py-3 text-right tabular-nums">
                                    <span className="block font-semibold text-gray-900">{total[key].toLocaleString("en-NZ")}</span>
                                    <span className="block text-xs text-gray-600">
                                        {previous?.[key] ? PERCENT_CHANGE.format((total[key] - previous[key]) / previous[key]) : "—"}
                                    </span>
                                </td>
                            ))}
                        </tr>
                    );
                })}
            </StatisticsTable>
        </section>
    );
}

export default function VisaStatistics({ statistics }) {
    const { years, defaultYear, defaultMonth } = statistics;
    const [year, setYear] = useState(String(defaultYear));
    const [period, setPeriod] = useState("yearly");
    const [month, setMonth] = useState(String(defaultMonth));
    const isMonthly = period === "monthly";
    const showAllMonths = isMonthly && month === "all";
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
                        <select aria-label="Year" className={`${SELECT} mt-1`} value={year} onChange={(event) => setYear(event.target.value)}>
                            {Object.keys(years).reverse().map((option) => <option key={option}>{option}</option>)}
                        </select>
                    </label>
                    <label className="block min-w-28 text-xs font-semibold text-gray-700">
                        Period
                        <select aria-label="Period" className={`${SELECT} mt-1`} value={period} onChange={(event) => setPeriod(event.target.value)}>
                            <option value="yearly">Yearly</option>
                            <option value="monthly">Monthly</option>
                        </select>
                    </label>
                    {isMonthly && (
                        <label className="col-span-2 block min-w-32 text-xs font-semibold text-gray-700">
                            Month
                            <select aria-label="Month" className={`${SELECT} mt-1`} value={month} onChange={(event) => setMonth(event.target.value)}>
                                <option value="all">All months</option>
                                {MONTHS.map((name, index) => <option key={name} value={index + 1}>{name}</option>)}
                            </select>
                        </label>
                    )}
                </div>
            </div>
            <div className="mt-5" aria-live="polite">
                {showAllMonths ? <AllMonths year={year} months={years[year].months} /> : (
                    <>
                        <h3 className="mb-2 text-sm font-semibold text-gray-700">{isMonthly ? `${MONTHS[Number(month) - 1]} ${year}` : `${year} totals`}</h3>
                        <dl className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                            {METRICS.map(({ key, label, color }) => (
                                <div key={key} className="rounded-xl bg-gray-50 px-4 py-3">
                                    <dt className="text-sm font-semibold text-gray-600">{label}</dt>
                                    <dd className={`mt-1 text-2xl font-bold tabular-nums ${color}`}>{counts[key].toLocaleString("en-NZ")}</dd>
                                </div>
                            ))}
                        </dl>
                    </>
                )}
            </div>
            <YearComparison years={years} currentYear={defaultYear} />
        </section>
    );
}
