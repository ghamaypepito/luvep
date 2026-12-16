import { router } from '@inertiajs/react';
import { useState } from 'react';

export default function PathwayStageSelect({ recordId, stage, stages, label = 'Pipeline stage' }) {
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');
    const select = (next) => {
        setError('');
        setSaving(true);
        router.patch(`/portal/accommodation/move-out/${recordId}/stage`, { stage: next }, {
            preserveScroll: true,
            onError: (errors) => setError(errors.stage || 'The pipeline stage could not be saved.'),
            onFinish: () => setSaving(false),
        });
    };

    return <>
        <select aria-label={label} value={stage ?? ''} disabled={saving} onChange={(event) => select(event.target.value)}
            className="rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm disabled:opacity-60">
            {!stage && <option value="" disabled>Select stage</option>}
            {Object.entries(stages).map(([key, name]) => <option key={key} value={key}>{name}</option>)}
        </select>
        {error && <p role="alert" className="mt-1 text-xs text-red-700">{error}</p>}
    </>;
}
