import { useState } from "react";

const MONTHS = [
    "January", "February", "March", "April", "May", "June",
    "July", "August", "September", "October", "November", "December",
];

const cardClass = "min-w-0 space-y-3 rounded-xl border border-gray-200 bg-white p-4";
const controlClass = "w-full min-w-0 rounded-lg border border-gray-300 bg-white px-2.5 py-2 text-sm text-gray-900";

function Filter({ label, value, onChange, children }) {
    return (
        <label className="min-w-0 space-y-1 text-xs font-medium text-gray-600">
            <span className="block">{label}</span>
            <select value={value} onChange={event => onChange(event.target.value)} className={controlClass}>
                {children}
            </select>
        </label>
    );
}

function AnnualTotals({ year, years, values, metric, label, qualifier }) {
    const previousYear = years.find(option => Number(option) < Number(year));

    return (
        <dl aria-label={label} className="flex flex-wrap gap-x-5 gap-y-1 border-t border-gray-100 pt-3 text-xs text-gray-600">
            {[year, previousYear].filter(Boolean).map(option => (
                <div className="flex items-baseline gap-1.5" key={option}>
                    <dt>{option} total{qualifier}</dt>
                    <dd className="font-semibold tabular-nums text-gray-900">{values[option][metric]}</dd>
                </div>
            ))}
        </dl>
    );
}

export default function IntakeReport({ data }) {
    if (!data) {
        return <p role="status" className="rounded-xl border border-gray-200 bg-white p-4 text-sm text-gray-700">Intake figures are unavailable. Refresh to try again.</p>;
    }

    return <IntakeFilters data={data} />;
}

function CourseCounts({ title, yearLabel, description, year, setYear, years, data, monthKey, totalKey, yearOptions }) {
    return (
        <section aria-label={`${title} counts`} className={cardClass}>
            <h3 className="text-sm font-semibold text-gray-900">{title}</h3>
            <div className="max-w-xs">
                <Filter label={yearLabel} value={year} onChange={setYear}>{yearOptions}</Filter>
            </div>
            <div aria-live="polite" className="space-y-3">
                <dl aria-label={`Monthly ${description} for ${year}`} className="grid grid-cols-2 gap-2 sm:grid-cols-3">
                    {MONTHS.map((month, index) => (
                        <div key={month} className="flex items-baseline justify-between gap-2 rounded-md bg-gray-50 px-2.5 py-2 text-sm">
                            <dt className="text-gray-700">{month}</dt>
                            <dd className="font-semibold tabular-nums text-gray-900">{data[year][monthKey][index]}</dd>
                        </div>
                    ))}
                </dl>
                <AnnualTotals year={year} years={years} values={data} metric={totalKey} label={`Annual ${description}`} />
            </div>
        </section>
    );
}

function IntakeFilters({ data }) {
    const [selectedStartYear, setStartYear] = useState(null);
    const [selectedCompletedYear, setCompletedYear] = useState(null);
    const [selectedEnrolmentYear, setEnrolmentYear] = useState(null);
    const years = Object.keys(data.years).sort((a, b) => Number(b) - Number(a));
    const startYear = data.years[selectedStartYear] ? selectedStartYear : String(data.current_year);
    const enrolmentYear = data.years[selectedEnrolmentYear] ? selectedEnrolmentYear : String(data.current_year);
    const completedYear = data.years[selectedCompletedYear] ? selectedCompletedYear : String(data.current_year);
    const enrolments = data.years[enrolmentYear];
    const yearOptions = years.map(year => <option key={year} value={year}>{year}</option>);

    return (
        <div className="space-y-3">
            <p className="text-xs leading-relaxed text-gray-600">
                Counts use the recorded intake month and current school from Intake Monitoring. Course counts use each student's current stage (Started Course or Completed) and recorded intake month.
                Enrolments count students with a current or recorded Education enrolment or course-start stage.
            </p>
            <div className="grid items-start gap-4 lg:grid-cols-2">
                <div className="min-w-0 space-y-4">
                    <CourseCounts title="Started Course" yearLabel="Course start year" description="course starts"
                        year={startYear} setYear={setStartYear} years={years} data={data.years}
                        monthKey="months" totalKey="started" yearOptions={yearOptions} />
                    <CourseCounts title="Completed Course" yearLabel="Completed course intake year" description="course completions"
                        year={completedYear} setYear={setCompletedYear} years={years} data={data.years}
                        monthKey="completed_months" totalKey="completed" yearOptions={yearOptions} />
                </div>
                <section aria-label="Enrolment counts" className={cardClass}>
                    <h3 className="text-sm font-semibold text-gray-900">Enrolments by school</h3>
                    <div className="max-w-xs">
                        <Filter label="Enrolment year" value={enrolmentYear} onChange={setEnrolmentYear}>{yearOptions}</Filter>
                    </div>
                    <div aria-live="polite" className="space-y-3">
                        <table aria-label={`School enrolments for ${enrolmentYear}`} className="w-full text-sm">
                            <thead className="bg-gray-50 text-gray-600">
                                <tr>
                                    <th scope="col" className="px-2.5 py-2 text-left font-medium">School</th>
                                    <th scope="col" className="px-2.5 py-2 text-right font-medium">Enrolled</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-100">
                                {data.schools.map(({ name, enrolled }) => (
                                    <tr key={name}>
                                        <th scope="row" className="break-words px-2.5 py-1.5 text-left font-normal text-gray-700">{name}</th>
                                        <td className="px-2.5 py-1.5 text-right font-semibold tabular-nums text-gray-900">{enrolled[enrolmentYear] ?? 0}</td>
                                    </tr>
                                ))}
                                {enrolments.missing_school > 0 && (
                                    <tr>
                                        <th scope="row" className="px-2.5 py-1.5 text-left font-normal text-gray-700">School not recorded</th>
                                        <td className="px-2.5 py-1.5 text-right font-semibold tabular-nums text-gray-900">{enrolments.missing_school}</td>
                                    </tr>
                                )}
                                {data.schools.length === 0 && enrolments.missing_school === 0 && (
                                    <tr><td colSpan={2} className="px-2.5 py-2 text-gray-600">No school enrolments recorded.</td></tr>
                                )}
                            </tbody>
                        </table>
                        <AnnualTotals year={enrolmentYear} years={years} values={data.years} metric="enrolled" label="Annual enrolments across all schools" qualifier=" (all schools)" />
                    </div>
                </section>
            </div>
            <p className="text-xs text-gray-600">
                Intake month or year unavailable · {data.unscheduled.started} Started Course · {data.unscheduled.enrolled} enrolled · {data.unscheduled.completed} Completed Course.
            </p>
        </div>
    );
}
