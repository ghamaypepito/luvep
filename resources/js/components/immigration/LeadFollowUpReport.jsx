import { Link } from '@inertiajs/react';

export default function LeadFollowUpReport({ report }) {
    const counts = [
        ['Distinct leads contacted', report.leadsContacted],
        ['Follow-ups made', report.followUpsMade],
        ['Responses received', report.responsesReceived],
    ];

    return (
        <section aria-labelledby="lead-follow-up-report" className="space-y-4 rounded-2xl border border-gray-200 bg-white p-5">
            <div>
                <h2 id="lead-follow-up-report" className="text-lg font-semibold">My new lead follow-ups</h2>
                <p className="text-sm text-gray-600">Activities you recorded within the selected dates, in New Zealand time.</p>
            </div>
            <dl className="grid gap-3 sm:grid-cols-3">
                {counts.map(([label, count]) => (
                    <div key={label} className="rounded-lg bg-gray-50 p-3">
                        <dt className="text-sm text-gray-600">{label}</dt>
                        <dd className="text-xl font-semibold">{count}</dd>
                    </div>
                ))}
            </dl>
            {report.entries.length === 0 ? <p className="text-sm text-gray-600">No follow-up activity recorded for this period. Open a lead to record an activity or add one of your existing notes to this report.</p> : (
                <div className="overflow-x-auto">
                    <table className="w-full text-left text-sm">
                        <thead className="border-b border-gray-200 text-gray-600">
                            <tr>
                                {['Date', 'Lead', 'Stage', 'Channel', 'Activity', 'Current lead status', 'Details'].map((label) => (
                                    <th key={label} scope="col" className="px-2 py-2 font-semibold">{label}</th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {report.entries.map((entry) => (
                                <tr key={entry.id} className="border-b border-gray-100 align-top">
                                    <td className="whitespace-nowrap px-2 py-2">{entry.date}</td>
                                    <td className="px-2 py-2">{entry.leadId ? <Link href={`/portal/immigration/leads/${entry.leadId}`} className="text-teal-800 underline">{entry.leadName}</Link> : entry.leadName}</td>
                                    <td className="whitespace-nowrap px-2 py-2">Day {entry.day}</td>
                                    <td className="px-2 py-2">{entry.channel}</td>
                                    <td className="px-2 py-2">{entry.activity}</td>
                                    <td className="px-2 py-2">{entry.status}</td>
                                    <td className="min-w-44 whitespace-pre-wrap break-words px-2 py-2">{entry.details}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </section>
    );
}
