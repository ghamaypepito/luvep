import React, { useState } from 'react';

export default function ProgrammeBanner({ image, title }) {
    const [failed, setFailed] = useState(false);

    return image && !failed ? (
        <img src={image} alt={title} loading="lazy" onError={() => setFailed(true)} className="h-full w-full object-cover" />
    ) : (
        <div className="flex h-full items-center justify-center text-xs text-gray-500">Programme photo unavailable</div>
    );
}
