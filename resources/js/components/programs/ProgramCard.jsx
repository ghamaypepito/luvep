import React from 'react';
import { Link } from '@inertiajs/react';
import { ArrowRight } from 'react-feather';

import ProgrammeBanner from './ProgrammeBanner';
import SchoolLogos from './SchoolLogos';

export default function ProgramCard({ program }) {
    const schools = program.school_offerings?.length ? program.school_offerings : program.school_name ? [{
        id: null, name: program.school_name, logo_url: program.school_logo_url,
    }] : [];
    return (
        <Link
            href={`/program-details/${program.slug}`}
            className="group flex h-full flex-col border border-gray-200 bg-white transition-all duration-500 hover:border-gray-400 hover:shadow-[0_30px_60px_-15px_rgba(0,0,0,0.15)]"
        >
            <div className="relative h-56 w-full shrink-0 overflow-hidden bg-gray-100">
                <ProgrammeBanner key={program.image_url} image={program.image_url} title={program.title} />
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
                    <SchoolLogos schools={schools} />
                    <span className="flex items-center gap-2 text-[11px] font-bold uppercase tracking-[0.22em] text-[#282728] transition-all duration-300 group-hover:gap-3">
                        Explore Programme
                        <ArrowRight size={14} strokeWidth={2} className="transition-transform duration-300 group-hover:translate-x-1" />
                    </span>
                </div>
            </div>
        </Link>
    );
}
