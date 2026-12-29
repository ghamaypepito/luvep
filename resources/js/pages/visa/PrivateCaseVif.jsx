import { Head } from '@inertiajs/react';
import { AssessmentEditor } from '@/pages/portal/lead/VisaAssessment';

export default function PrivateCaseVif({ assessment }) {
    return (
        <main className="min-h-screen bg-gray-50 px-4 py-8">
            <Head title="Visa Information Form" />
            <div className="mx-auto max-w-3xl space-y-5">
                <h1 className="text-2xl font-bold text-gray-900">Visa Information Form</h1>
                {assessment ? <AssessmentEditor assessment={assessment} privateRequest /> : (
                    <p role="status" className="rounded-xl border border-teal-200 bg-white p-5 text-sm text-teal-900">
                        Your Visa Information Form has been submitted for adviser review.
                    </p>
                )}
            </div>
        </main>
    );
}
