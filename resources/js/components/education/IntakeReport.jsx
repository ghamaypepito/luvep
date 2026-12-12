const MONTHS = [
    "January", "February", "March", "April", "May", "June",
    "July", "August", "September", "October", "November", "December",
];

const headingClass = "px-4 py-2 text-left text-xs font-semibold text-gray-600";
const countClass = "px-4 py-2 text-right tabular-nums";

export default function IntakeReport({ data }) {
    if (!data) {
        return <p role="status" className="rounded-xl border border-gray-200 bg-white p-4 text-sm text-gray-700">Intake figures are unavailable. Refresh to try again.</p>;
    }

    const years = Object.entries(data.years);
    return (
        <div className="space-y-3">
            <p className="text-xs leading-relaxed text-gray-600">
                Figures use the student’s recorded intake month and current school from Intake Monitoring. Course starts count students currently marked Started Course.
                Enrolments count students with a current or recorded Education enrolment or course-start stage.
            </p>
            <div className="grid items-start gap-4 lg:grid-cols-2">
                <div className="overflow-x-auto rounded-xl border border-gray-200 bg-white">
                    <table className="w-full whitespace-nowrap text-sm" aria-label="Started Course by intake month">
                        <thead className="bg-gray-50">
                            <tr>
                                <th scope="col" className={headingClass}>Started Course</th>
                                {years.map(([year]) => <th scope="col" key={year} className={countClass}>{year}</th>)}
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-gray-100">
                            {MONTHS.map((month, index) => (
                                <tr key={month}>
                                    <th scope="row" className={headingClass}>{month}</th>
                                    {years.map(([year, values]) => <td key={year} className={countClass}>{values.months[index]}</td>)}
                                </tr>
                            ))}
                        </tbody>
                        <tfoot className="border-t border-gray-200 bg-gray-50 font-semibold">
                            <tr>
                                <th scope="row" className={headingClass}>Annual total</th>
                                {years.map(([year, values]) => <td key={year} className={countClass}>{values.started}</td>)}
                            </tr>
                        </tfoot>
                    </table>
                </div>
                <div className="overflow-x-auto rounded-xl border border-gray-200 bg-white">
                    <table className="w-full text-sm" aria-label="Enrolled students by school and intake year">
                        <thead className="bg-gray-50">
                            <tr>
                                <th scope="col" className={headingClass}>Enrolments by school</th>
                                {years.map(([year]) => <th scope="col" key={year} className={countClass}>{year}</th>)}
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-gray-100">
                            {data.schools.map(({ name, enrolled }) => (
                                <tr key={name}>
                                    <th scope="row" className={headingClass}>{name}</th>
                                    {years.map(([year]) => <td key={year} className={countClass}>{enrolled[year]}</td>)}
                                </tr>
                            ))}
                            <tr>
                                <th scope="row" className={headingClass}>School not recorded</th>
                                {years.map(([year, values]) => <td key={year} className={countClass}>{values.missing_school}</td>)}
                            </tr>
                        </tbody>
                        <tfoot className="border-t border-gray-200 bg-gray-50 font-semibold">
                            <tr>
                                <th scope="row" className={headingClass}>Annual total</th>
                                {years.map(([year, values]) => <td key={year} className={countClass}>{values.enrolled}</td>)}
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
            <p className="text-xs text-gray-600">
                Intake month or year unavailable · {data.unscheduled.started} Started Course · {data.unscheduled.enrolled} enrolled.
            </p>
        </div>
    );
}
