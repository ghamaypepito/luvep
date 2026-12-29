import { useState } from "react";

import { ChevronDown, ChartNoAxesCombined, Table2, Info } from "lucide-react";

const MONTHS = [
    "January",
    "February",
    "March",
    "April",
    "May",
    "June",
    "July",
    "August",
    "September",
    "October",
    "November",
    "December",
];

const CLASSIC_METRICS = [
    { key: "lodged", label: "Visa Lodged", color: "text-gray-900" },
    { key: "approved", label: "Approved Visa", color: "text-emerald-700" },
    { key: "declined", label: "Declined Visa", color: "text-rose-700" },
];

const SELECT = "w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm text-gray-900";
const METRICS = [
    { key: "lodged", label: "Visas lodged", color: "#087b69" },
    { key: "approved", label: "Approved", color: "#729fe2" },
    { key: "declined", label: "Declined", color: "#e58749" },
];

const PERCENT_CHANGE = new Intl.NumberFormat("en-NZ", {
    style: "percent",
    maximumFractionDigits: 1,
    signDisplay: "exceptZero",
});

function StatisticsTable({ heading, children, periodLabel, classic }) {
    return (
        <div className="overflow-x-auto rounded-xl border border-gray-100">
            <table aria-labelledby={heading} className="w-full text-left text-sm">
                <thead className="bg-gray-50 text-gray-600">
                    <tr>
                        <th scope="col" className="px-4 py-2.5">
                            {periodLabel}
                        </th>
                        {(classic ? CLASSIC_METRICS : METRICS).map(({ key, label }) => (
                            <th key={key} scope="col" className="px-4 py-2.5 text-right">
                                {label}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody className="divide-y divide-gray-100">{children}</tbody>
            </table>
        </div>
    );
}

function AllMonths({ year, months, classic }) {
    return (
        <>
            <h3 id="visa-monthly-breakdown" className="mb-2 text-sm font-semibold text-gray-700">
                Monthly breakdown for {year}
            </h3>
            <StatisticsTable classic={classic} heading="visa-monthly-breakdown" periodLabel="Month">
                {MONTHS.map((name, index) => (
                    <tr key={name}>
                        <th scope="row" className="whitespace-nowrap px-4 py-2.5 font-medium text-gray-800">
                            {name}
                        </th>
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

function YearComparison({ years, currentYear, classic }) {
    return (
        <section aria-labelledby="visa-year-comparison" className="pt-2">
            <h3 id="visa-year-comparison" className="text-base font-semibold text-gray-900">
                Year-over-year comparison
            </h3>
            <p className="mb-3 mt-1 text-sm text-gray-500">
                Percentage changes compare with the previous calendar year. A dash means the previous count was zero or
                unavailable.
            </p>
            <StatisticsTable classic={classic} heading="visa-year-comparison" periodLabel="Year">
                {Object.entries(years).map(([year, { total }]) => {
                    const previous = years[Number(year) - 1]?.total;
                    return (
                        <tr key={year}>
                            <th scope="row" className="px-4 py-3 font-semibold text-gray-900">
                                {year}
                                {Number(year) === currentYear && (
                                    <span className="block text-xs font-normal text-gray-500">In progress</span>
                                )}
                            </th>
                            {METRICS.map(({ key }) => (
                                <td key={key} className="px-4 py-3 text-right tabular-nums">
                                    <span className="block font-semibold text-gray-900">
                                        {total[key].toLocaleString("en-NZ")}
                                    </span>
                                    <span className="block text-xs text-gray-600">
                                        {previous?.[key]
                                            ? PERCENT_CHANGE.format((total[key] - previous[key]) / previous[key])
                                            : "—"}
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

function Trend({ year, month, records }) {
    const months = MONTHS.map((name) => name.slice(0, 3));
    const labels = METRICS.map((metric) => metric.label);
    const palette = METRICS.map((metric) => metric.color);
    const [hover, setHover] = useState(null);
    const active = hover ?? month;
    const values = METRICS.map(({ key }) => months.map((_, i) => records[i + 1][key]));
    const max = Math.ceil(Math.max(1, ...values.flat()) / 5) * 5;
    const x = (i) => (660 * i) / 11;
    const y = (n) => 172 - (172 * n) / max;
    return (
        <div className="trend" onMouseLeave={() => setHover(null)}>
            <div className="plot">
                {Array.from({ length: 6 }, (_, i) => (
                    <div key={i} className="axis" style={{ top: i * 20 + "%" }}>
                        <span>{max - (i * max) / 5}</span>
                    </div>
                ))}
                <svg viewBox="0 0 660 172" preserveAspectRatio="none" aria-hidden="true">
                    <defs>
                        <linearGradient id="greenArea" x2="0" y2="1">
                            <stop stopColor="#52bda6" stopOpacity=".3" />
                            <stop offset="1" stopColor="#52bda6" stopOpacity=".015" />
                        </linearGradient>
                    </defs>
                    {values.map((series, j) => {
                        const line = series
                            .map((value, i) =>
                                i
                                    ? `C${x(i) - 32} ${y(series[i - 1])},${x(i) - 28} ${y(value)},${x(i)} ${y(value)}`
                                    : "M0 " + y(value),
                            )
                            .join(" ");
                        return (
                            <g key={j}>
                                {!j && <path d={line + "V172H0Z"} fill="url(#greenArea)" />}
                                <path
                                    d={line}
                                    stroke={palette[j]}
                                    fill="none"
                                    strokeWidth={j ? 2.3 : 2.8}
                                    vectorEffect="non-scaling-stroke"
                                    strokeLinecap="round"
                                />
                            </g>
                        );
                    })}
                </svg>
                {months.map((m, i) => {
                    const detail = labels.map((name, j) => name + " " + values[j][i]).join(", ");
                    return (
                        <button
                            key={m}
                            type="button"
                            className="month"
                            aria-label={m + " " + year + ", " + detail}
                            style={{ left: (i * 100) / 11 + "%" }}
                            onMouseEnter={() => setHover(i)}
                            onFocus={() => setHover(i)}
                            onBlur={() => setHover(null)}
                            onClick={() => setHover(i)}
                        >
                            <span>{m}</span>
                            {active === i && (
                                <>
                                    <i />
                                    {values.map((series, j) => (
                                        <b
                                            key={j}
                                            style={{ top: (y(series[i]) * 100) / 172 + "%", background: palette[j] }}
                                        />
                                    ))}
                                </>
                            )}
                        </button>
                    );
                })}
                {hover !== null && (
                    <div className="tip" style={{ left: `clamp(62px, ${(hover * 100) / 11}%, calc(100% - 65px))` }}>
                        <strong>
                            {months[hover]} {year}
                        </strong>
                        {labels.map((label, i) => (
                            <div key={label}>
                                {label}
                                <b>{values[i][hover]}</b>
                            </div>
                        ))}
                    </div>
                )}
            </div>
        </div>
    );
}

export default function VisaStatistics({ statistics, classic }) {
    const { years, defaultYear, defaultMonth } = statistics;
    const [year, setYear] = useState(String(defaultYear));
    const [period, setPeriod] = useState("yearly");
    const [month, setMonth] = useState(String(defaultMonth));
    const isMonthly = period === "monthly";
    const showAllMonths = isMonthly && month === "all";
    const counts = isMonthly ? years[year].months[month] : years[year].total;

    const [table, setTable] = useState(false);
    if (classic)
        return (
            <section
                aria-labelledby="visa-statistics-title"
                className="rounded-2xl border border-gray-100 bg-white p-5 sm:p-6"
            >
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h2 id="visa-statistics-title" className="text-lg font-bold tracking-tight text-gray-900">
                            Statistics
                        </h2>
                        <p className="mt-0.5 text-sm text-gray-500">
                            Counts use the saved lodgement, approval and decline dates.
                        </p>
                    </div>
                    <div className="grid w-full grid-cols-2 gap-3 sm:flex sm:w-auto">
                        <label className="block min-w-24 text-xs font-semibold text-gray-700">
                            Year
                            <select
                                aria-label="Year"
                                className={`${SELECT} mt-1`}
                                value={year}
                                onChange={(event) => setYear(event.target.value)}
                            >
                                {Object.keys(years)
                                    .reverse()
                                    .map((option) => (
                                        <option key={option}>{option}</option>
                                    ))}
                            </select>
                        </label>
                        <label className="block min-w-28 text-xs font-semibold text-gray-700">
                            Period
                            <select
                                aria-label="Period"
                                className={`${SELECT} mt-1`}
                                value={period}
                                onChange={(event) => setPeriod(event.target.value)}
                            >
                                <option value="yearly">Yearly</option>
                                <option value="monthly">Monthly</option>
                            </select>
                        </label>
                        {isMonthly && (
                            <label className="col-span-2 block min-w-32 text-xs font-semibold text-gray-700">
                                Month
                                <select
                                    aria-label="Month"
                                    className={`${SELECT} mt-1`}
                                    value={month}
                                    onChange={(event) => setMonth(event.target.value)}
                                >
                                    <option value="all">All months</option>
                                    {MONTHS.map((name, index) => (
                                        <option key={name} value={index + 1}>
                                            {name}
                                        </option>
                                    ))}
                                </select>
                            </label>
                        )}
                    </div>
                </div>
                <div className="mt-5" aria-live="polite">
                    {showAllMonths ? (
                        <AllMonths classic year={year} months={years[year].months} />
                    ) : (
                        <>
                            <h3 className="mb-2 text-sm font-semibold text-gray-700">
                                {isMonthly ? `${MONTHS[Number(month) - 1]} ${year}` : `${year} totals`}
                            </h3>
                            <dl className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                {CLASSIC_METRICS.map(({ key, label, color }) => (
                                    <div key={key} className="rounded-xl bg-gray-50 px-4 py-3">
                                        <dt className="text-sm font-semibold text-gray-600">{label}</dt>
                                        <dd className={`mt-1 text-2xl font-bold tabular-nums ${color}`}>
                                            {counts[key].toLocaleString("en-NZ")}
                                        </dd>
                                    </div>
                                ))}
                            </dl>
                        </>
                    )}
                </div>
                <YearComparison classic years={years} currentYear={defaultYear} />
            </section>
        );

    const monthIndex = isMonthly && !showAllMonths ? Number(month) - 1 : null;
    const displayed = counts ?? years[year].total;
    return (
        <section aria-labelledby="visa-statistics-title" className="panel stats">
            <div className="title">
                <h2 id="visa-statistics-title">Visa statistics</h2>
                <div className="controls">
                    <label className="select">
                        <select aria-label="Year" value={year} onChange={(event) => setYear(event.target.value)}>
                            {Object.keys(years)
                                .reverse()
                                .map((option) => (
                                    <option key={option}>{option}</option>
                                ))}
                        </select>
                        <ChevronDown size={14} />
                    </label>
                    <label className="select">
                        <select
                            aria-label="Period"
                            value={period}
                            onChange={(event) => {
                                setPeriod(event.target.value);
                                setTable(false);
                            }}
                        >
                            <option value="yearly">Yearly</option>
                            <option value="monthly">Monthly</option>
                        </select>
                        <ChevronDown size={14} />
                    </label>
                    {isMonthly && (
                        <label className="select">
                            <select
                                aria-label="Month"
                                value={month}
                                onChange={(event) => {
                                    setMonth(event.target.value);
                                    setTable(event.target.value === "all");
                                }}
                            >
                                <option value="all">All months</option>
                                {MONTHS.map((name, index) => (
                                    <option key={name} value={index + 1}>
                                        {name}
                                    </option>
                                ))}
                            </select>
                            <ChevronDown size={14} />
                        </label>
                    )}
                </div>
            </div>
            <dl className="totals" aria-live="polite">
                {METRICS.map(({ key, label, color }) => (
                    <div key={key}>
                        <dt>
                            <span>
                                <i style={{ background: color }} />
                                {label}
                            </span>
                        </dt>
                        <dd>
                            <strong>{displayed[key].toLocaleString("en-NZ")}</strong>
                        </dd>
                    </div>
                ))}
            </dl>
            {table ? (
                <div className="comparison">
                    {isMonthly ? (
                        <AllMonths year={year} months={years[year].months} />
                    ) : (
                        <YearComparison years={years} currentYear={defaultYear} />
                    )}
                </div>
            ) : (
                <Trend key={year + period + month} year={year} month={monthIndex} records={years[year].months} />
            )}
            <div className="foot">
                <span title="Counts use the saved lodgement, approval and decline dates.">
                    <Info size={14} />
                    {monthIndex !== null && MONTHS[monthIndex] + " "}
                    {year} totals
                </span>
                <button type="button" onClick={() => setTable(!table)}>
                    {table ? <ChartNoAxesCombined /> : <Table2 />}
                    {table ? "Show chart" : isMonthly ? "Monthly breakdown" : "Year-over-year comparison"}
                </button>
            </div>
        </section>
    );
}
