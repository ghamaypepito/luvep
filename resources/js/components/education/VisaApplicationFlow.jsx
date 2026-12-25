import React from "react";
import { Head } from "@inertiajs/react";

const STEPS = [
    "Pre-screening",
    "Evaluation & assessment",
    "Goal setting",
    "School enrolment",
    "Visa application process",
    "Visa outcome",
    "Settlement in NZ",
];

export default function VisaApplicationFlow({ currentStep = null }) {
    return (
        <section aria-labelledby="visa-application-process-title" className="mx-auto w-full max-w-6xl px-4 py-8 sm:px-6">
            <Head title="Visa Application Process" />
            <h1 id="visa-application-process-title" className="text-2xl font-semibold text-gray-900 sm:text-3xl">Visa Application Process</h1>
            {currentStep === null && <p className="mt-2 text-sm text-gray-600">Your current step is unavailable.</p>}
            <ol className="mt-6 grid grid-cols-1 gap-3 sm:grid-cols-2 sm:gap-4 xl:grid-cols-4">
                {STEPS.map((label, index) => (
                    <li key={label} aria-current={currentStep === index + 1 ? "step" : undefined}
                        className={currentStep === index + 1
                            ? "flex min-h-20 items-center gap-3 rounded-xl border border-emerald-700 bg-emerald-50 p-4 ring-1 ring-emerald-700"
                            : "flex min-h-20 items-center gap-3 rounded-xl border border-gray-200 bg-white p-4"}>

                        <span aria-hidden="true" className="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-emerald-800 text-sm font-semibold text-white">
                            {index + 1}
                        </span>
                        <div className="min-w-0">
                            <span className="font-medium text-emerald-950">{label}</span>
                            {currentStep === index + 1 && <span className="block text-xs font-medium text-emerald-800">Current step</span>}
                        </div>
                    </li>
                ))}
            </ol>
        </section>
    );
}
