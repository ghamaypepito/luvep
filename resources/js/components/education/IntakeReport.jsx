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

function IntakeFilters({ data }) {
    const [selectedStartYear, setStartYear] = useState(null);
    const [selectedEnrolmentYear, setEnrolmentYear] = useState(null);
    const [school, setSchool] = useState("");
    const years = Object.keys(data.years).sort((a, b) => Number(b) - Number(a));
    const startYear = data.years[selectedStartYear] ? selectedStartYear : String(data.current_year);
    const enrolmentYear = data.years[selectedEnrolmentYear] ? selectedEnrolmentYear : String(data.current_year);
    const starts = data.years[startYear];
    const enrolments = data.years[enrolmentYear];
    const schools = data.schools.filter(option => option.enrolled[enrolmentYear] !== undefined);
    const selectedSchool = schools.find(option => school === "school:" + option.name);
    const schoolMissing = school === "missing" && enrolments.missing_school > 0;
    const schoolValue = schoolMissing ? "missing" : (selectedSchool ? "school:" + selectedSchool.name : "");
    const enrolmentCount = schoolMissing ? enrolments.missing_school : (selectedSchool?.enrolled[enrolmentYear] ?? enrolments.enrolled);
    const yearOptions = years.map(year => <option key={year} value={year}>{year}</option>);

    return (
        <div className="space-y-3">
            <p className="text-xs leading-relaxed text-gray-600">
                Counts use the recorded intake month and current school from Intake Monitoring. Course starts count students currently marked Started Course.
                Enrolments count students with a current or recorded Education enrolment or course-start stage.
            </p>
            <div className="grid items-start gap-4 lg:grid-cols-2">
                <section aria-label="Started Course counts" className={cardClass}>
                    <h3 className="text-sm font-semibold text-gray-900">Started Course</h3>
                    <div className="max-w-xs">
                        <Filter label="Course start year" value={startYear} onChange={setStartYear}>{yearOptions}</Filter>
                    </div>
                    <div aria-live="polite" className="space-y-3">
                        <dl aria-label={`Monthly course starts for ${startYear}`} className="grid grid-cols-2 gap-2 sm:grid-cols-3">
                            {MONTHS.map((month, index) => (
                                <div key={month} className="flex items-baseline justify-between gap-2 rounded-md bg-gray-50 px-2.5 py-2 text-sm">
                                    <dt className="text-gray-700">{month}</dt>
                                    <dd className="font-semibold tabular-nums text-gray-900">{starts.months[index]}</dd>
                                </div>
                            ))}
                        </dl>
                        <AnnualTotals year={startYear} years={years} values={data.years} metric="started" label="Annual course starts" />
                    </div>
                </section>
                <section aria-label="Enrolment counts" className={cardClass}>
                    <h3 className="text-sm font-semibold text-gray-900">Enrolments by school</h3>
                    <div className="grid grid-cols-[minmax(0,1fr)_minmax(0,2fr)] gap-2">
                        <Filter label="Enrolment year" value={enrolmentYear} onChange={year => { setEnrolmentYear(year); setSchool(""); }}>{yearOptions}</Filter>
                        <Filter label="School" value={schoolValue} onChange={setSchool}>
                            <option value="">All schools</option>
                            {schools.map(({ name }) => <option key={name} value={"school:" + name}>{name}</option>)}
                            {enrolments.missing_school > 0 && <option value="missing">School not recorded</option>}
                        </Filter>
                    </div>
                    <p aria-live="polite" className="break-words text-sm text-gray-700">
                        {schoolMissing ? "School not recorded" : (selectedSchool?.name ?? "All schools")} · {enrolmentYear} <strong className="ml-1 tabular-nums text-gray-900">{enrolmentCount}</strong>
                    </p>
                    <AnnualTotals year={enrolmentYear} years={years} values={data.years} metric="enrolled" label="Annual enrolments across all schools" qualifier=" (all schools)" />
                </section>
            </div>
            <p className="text-xs text-gray-600">
                Intake month or year unavailable · {data.unscheduled.started} Started Course · {data.unscheduled.enrolled} enrolled.
            </p>
        </div>
    );
}
