import { useEffect, useRef } from 'react';
import { ArrowRight, X } from 'lucide-react';

export default function UnifiedCrmIntro({ onClose }) {
    const dialog = useRef(null);

    useEffect(() => {
        dialog.current.showModal();
    }, []);

    return (
        <dialog
            ref={dialog}
            aria-labelledby="unified-crm-intro-title"
            className="m-auto w-[min(92vw,30rem)] overflow-hidden rounded-3xl bg-white p-0 text-slate-900 shadow-2xl backdrop:bg-slate-950/45"
            onCancel={(event) => { event.preventDefault(); onClose(); }}
            onClick={(event) => { if (event.target === event.currentTarget) onClose(); }}
        >
            <div className="relative p-7 sm:p-9">
                <button type="button" aria-label="Close Unified CRM intro" onClick={onClose}
                    className="absolute right-4 top-4 rounded-lg p-2 text-slate-500 hover:bg-slate-100 hover:text-slate-900">
                    <X size={18}/>
                </button>
                <img src="/images/ep-logo.png" alt="Luvep" className="mb-5 h-12 w-24 object-contain object-left"/>
                <h2 id="unified-crm-intro-title" className="text-3xl font-bold tracking-tight">Unified CRM</h2>
                <p className="mt-2 flex items-center gap-2 text-sm font-medium text-emerald-800">
                    <img src="/unified-crm/pxlva.png" alt="" className="h-5 w-12 object-contain"/>
                    Built by PXLVA · PXLCODE
                </p>
                <p className="mt-4 text-sm leading-6 text-slate-600">
                    Open the shared inbox, contacts, and follow-up boards for Education, Immigration, English, and Accommodation.
                </p>
                <p className="mt-3 text-sm text-slate-500">Changes here update the same Luvep records used by your team.</p>
                <div className="mt-7 flex flex-wrap items-center justify-end gap-2">
                    <button type="button" onClick={onClose}
                        className="rounded-xl px-4 py-2.5 text-sm font-semibold text-slate-600 hover:bg-slate-100">
                        Stay here
                    </button>
                    <a href="/portal/unified-crm"
                        className="inline-flex items-center gap-2 rounded-xl bg-emerald-800 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-900">
                        Open Unified CRM <ArrowRight size={16} aria-hidden="true"/>
                    </a>
                </div>
            </div>
        </dialog>
    );
}
