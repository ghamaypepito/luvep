import { useState } from 'react';
import catalogue from '@/data/intakeUploadTypes.json';

const CHECKLIST_TICKS = {
    passport_pdf: 'passport',
    current_nz_visa: 'visa_copies',
    visa_copies: 'visa_copies',
    contracts: 'contracts',
    payslips: 'payslips',
    ird_summary: 'ird_summary',
    graduate_certificate: 'education_certs',
    transcript: 'education_certs',
    education_certs: 'education_certs',
    cv: 'cv',
};

export function typedUploadLabel(key) {
    for (const [owner, person] of Object.entries(catalogue.owners)) {
        const prefix = `typed_${owner}_`;
        const type = key.startsWith(prefix) ? catalogue.types[key.slice(prefix.length)] : null;
        if (typeof type === 'string') return `${person} - ${type}`;
    }
    return null;
}

export default function TypedIntakeUploads({ data, setData, errors = {} }) {
    const [owner, setOwner] = useState('');
    const [type, setType] = useState('');
    const [error, setError] = useState('');
    const fileGroups = Object.entries(data.document_files || {}).filter(([key, files]) => typedUploadLabel(key) && files.length);
    const formats = type === 'passport_pdf' ? ['pdf'] : type === 'face_image' ? ['jpg', 'jpeg'] : ['pdf', 'jpg', 'jpeg', 'png'];
    const serverErrors = Object.entries(errors).filter(([field]) => field === 'document_files' || field.startsWith('document_files.typed_'));
    const inputClass = 'mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm';

    const attach = (event) => {
        const files = Array.from(event.target.files || []);
        event.target.value = '';
        if (!files.length || !owner || !type) return;
        const accepted = files.filter(file => formats.includes(file.name.split('.').at(-1)?.toLowerCase()) && file.size <= 10 * 1024 * 1024);
        setError(accepted.length < files.length ? `Use ${formats.join(', ').toUpperCase()} files up to 10 MB each.` : '');
        if (!accepted.length) return;
        const key = `typed_${owner}_${type}`;
        const tick = owner === 'applicant' ? CHECKLIST_TICKS[type] : null;
        setData(previous => ({
            ...previous,
            document_files: { ...previous.document_files, [key]: [...(previous.document_files?.[key] || []), ...accepted] },
            ...(tick ? { documents: { ...previous.documents, [tick]: true } } : {}),
        }));
    };

    const remove = (key, index) => setData(previous => ({
        ...previous,
        document_files: { ...previous.document_files, [key]: previous.document_files[key].filter((_, i) => i !== index) },
    }));

    return (
        <section aria-label="Supporting document uploads" className="space-y-4 rounded-2xl border border-gray-200 bg-white p-5">
            <h3 className="text-lg font-bold">Supporting documents</h3>
            <p className="text-sm text-gray-600">Choose who the file belongs to and the document type before attaching it. Upload together only files with the same person and type.</p>
            <div className="grid gap-3 sm:grid-cols-2">
                <label className="text-sm font-medium">Whose document is this?
                    <select className={inputClass} value={owner} onChange={event => setOwner(event.target.value)}>
                        <option value="">Select person</option>
                        {Object.entries(catalogue.owners).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
                    </select>
                </label>
                <label className="text-sm font-medium">Document type
                    <select className={inputClass} value={type} onChange={event => { setType(event.target.value); setError(''); }}>
                        <option value="">Select document type</option>
                        {Object.entries(catalogue.types).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
                    </select>
                </label>
            </div>
            <label className="block text-sm font-medium">Attach files
                <input className={inputClass} type="file" multiple disabled={!owner || !type}
                    accept={formats.map(format => `.${format}`).join(',')} onChange={attach} />
            </label>
            {error && <p role="alert" className="text-sm text-red-700">{error}</p>}
            {serverErrors.map(([field, message]) => <p key={field} role="alert" className="text-sm text-red-700">{message}</p>)}
            {fileGroups.length > 0 && <ul className="divide-y text-sm">
                {fileGroups.flatMap(([key, files]) => files.map((file, index) => (
                    <li key={`${key}-${index}`} className="flex flex-wrap items-center justify-between gap-2 py-2">
                        <span className="break-all">{file.name} <span className="text-gray-600">({typedUploadLabel(key)})</span></span>
                        <button type="button" aria-label={`Remove ${file.name}`} onClick={() => remove(key, index)}
                            className="text-sm text-gray-600 underline">Remove</button>
                    </li>
                )))}
            </ul>}
        </section>
    );
}
