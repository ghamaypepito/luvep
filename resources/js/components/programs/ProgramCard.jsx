import React, { useState } from 'react';
import { Link } from '@inertiajs/react';
import { ArrowRight } from 'react-feather';

function SchoolBrand({ name, logoUrl }) {
    const [failed, setFailed] = useState(false);

    return (
        <div className="absolute inset-x-5 top-10 bottom-5 flex flex-col items-center justify-center gap-3 text-center">
            {logoUrl && !failed && (
                <img
                    src={logoUrl}
                    alt=""
                    loading="lazy"
                    decoding="async"
                    onError={() => setFailed(true)}
                    className="max-h-24 max-w-full object-contain"
                />
            )}
            <span className="text-sm font-semibold text-gray-700">{name || 'Provider not listed'}</span>
        </div>
    );
}

export default function ProgramCard({ program }) {
    return (
        <Link
            href={`/program-details/${program.slug}`}
            className="group flex h-full flex-col border border-gray-200 bg-white transition-all duration-500 hover:border-gray-400 hover:shadow-[0_30px_60px_-15px_rgba(0,0,0,0.15)]"
        >
            <div className="relative h-56 w-full shrink-0 overflow-hidden bg-gray-50">
                <SchoolBrand key={program.school_logo_url} name={program.school_name} logoUrl={program.school_logo_url} />
                <span className="absolute left-3 top-3 bg-white px-2 py-0.5 text-[9px] font-bold uppercase tracking-[0.18em] text-[#282728] shadow-sm">
                    Level {program.level}
                </span>
            </div>
            <div className="flex flex-grow flex-col p-7">
                <p className="mb-3 text-[10px] font-medium uppercase tracking-[0.25em] text-gray-500">
                    {program.intake_months || 'Intake TBA'}
                    {program.duration_months && <span className="mx-2 text-gray-300">·</span>}
                    {program.duration_months && `${program.duration_months} months`}
                </p>
                <h4 className="mb-3 text-xl font-medium leading-snug tracking-tight text-[#282728]">
                    {program.title}
                </h4>
                {program.description && (
                    <p className="mb-6 line-clamp-2 text-sm leading-relaxed text-gray-500">{program.description}</p>
                )}
                <div className="mt-auto border-t border-gray-200 pt-5">
                    <span className="flex items-center gap-2 text-[11px] font-bold uppercase tracking-[0.22em] text-[#282728] transition-all duration-300 group-hover:gap-3">
                        Explore Programme
                        <ArrowRight size={14} strokeWidth={2} className="transition-transform duration-300 group-hover:translate-x-1" />
                    </span>
                </div>
            </div>
        </Link>
    );
}
