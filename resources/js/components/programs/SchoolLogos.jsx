import React, { useState } from 'react';

function SchoolMark({ school }) {
    const [failed, setFailed] = useState(false);

    return school.logo_url && !failed ? (
        <span className="flex h-16 w-16 items-center justify-center overflow-hidden rounded-full border border-gray-200 bg-white">
            <img
                src={school.logo_url}
                alt={school.name}
                title={school.name}
                loading="lazy"
                decoding="async"
                onError={() => setFailed(true)}
                className="h-full w-full object-contain p-1"
            />
        </span>
    ) : (
        <span className="break-words rounded bg-gray-100 px-2 py-1 text-xs text-gray-700">{school.name}</span>
    );
}

export default function SchoolLogos({ schools = [] }) {
    if (!schools.length) return null;

    return (
        <ul aria-label="Offering schools" className="mb-4 flex flex-wrap items-center gap-2">
            {schools.map(school => (
                <li key={school.id ?? school.name} className="max-w-full">
                    <SchoolMark key={school.logo_url} school={school} />
                </li>
            ))}
        </ul>
    );
}
