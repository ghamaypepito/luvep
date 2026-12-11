const feeFormatter = new Intl.NumberFormat('en-NZ', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

export default function SchoolOfferings({ schools = [] }) {
    if (!schools.length) return null;

    return (
        <ul className="space-y-2 break-words">
            {schools.map(school => {
                const fees = (school.tuition_fees ?? []).filter(row => row.amount != null && row.amount !== '');
                const tuition = school.tuition_fee != null && school.tuition_fee !== ''
                    ? feeFormatter.format(school.tuition_fee)
                    : fees.map(row => [row.label, feeFormatter.format(row.amount)].filter(Boolean).join(' ')).join(', ');
                return (
                    <li key={school.id ?? school.name}>
                        <div className="font-semibold">{school.name}</div>
                        <dl className="text-xs text-gray-600">
                            {tuition && <div><dt className="inline font-medium">Tuition (NZD) </dt><dd className="inline">{tuition}</dd></div>}
                            {school.intake_months && <div><dt className="inline font-medium">Intake </dt><dd className="inline">{school.intake_months}</dd></div>}
                            {school.location && <div><dt className="inline font-medium">Campus </dt><dd className="inline">{school.location}</dd></div>}
                            {school.specialization?.trim() && <div><dt className="inline font-medium">Specialization </dt><dd className="inline">{school.specialization}</dd></div>}
                        </dl>
                    </li>
                );
            })}
        </ul>
    );
}
