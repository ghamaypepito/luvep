import TypedIntakeUploads from './TypedIntakeUploads';

const ITEMS = [
    ['passport', 'Passport (all pages)'],
    ['visa_copies', 'All NZ visa copies'],
    ['contracts', 'NZ employment contracts and job description'],
    ['payslips', 'Payslips from the first two months and the most recent month'],
    ['ird_summary', 'IRD summary of earnings (monthly breakdown)'],
    ['education_certs', 'Education certificates and transcripts'],
    ['cv', 'CV covering NZ and overseas employment'],
];

export default function IntakeDocumentsStep({ data, setData, errors }) {
    const documents = data.documents || {};

    return (
        <div className="space-y-6">
            <div>
                <h2 className="text-3xl font-black text-[#282728]">Document Checklist</h2>
                <p className="mt-2 text-sm text-gray-600">Tick the documents you have and attach any that are ready to share.</p>
            </div>
            <div className="space-y-2">
                {ITEMS.map(([key, label]) => (
                    <label key={key} className="flex items-center gap-3 rounded-xl border border-gray-200 bg-white px-4 py-3 text-sm font-medium">
                        <input type="checkbox" checked={!!documents[key]} className="rounded text-[#00A693]"
                            onChange={event => setData('documents', { ...documents, [key]: event.target.checked })} />
                        {label}
                    </label>
                ))}
            </div>
            <TypedIntakeUploads data={data} setData={setData} errors={errors} />
        </div>
    );
}
