import React, { useState, useEffect, useRef } from 'react';
import { Head, useForm, usePage } from '@inertiajs/react';
import { router } from '@inertiajs/react';
import {
    GraduationCap, Briefcase, Plane, Heart, Home, HelpCircle, Globe,
    Pencil, X, History as HistoryIcon, ChevronDown, ChevronUp, ChevronRight, AlertTriangle, Save,
    Plus, Trash2, Copy, GripVertical,
} from 'lucide-react';
import { toast } from 'sonner';

const ICONS = { GraduationCap, Briefcase, Plane, Heart, Home, HelpCircle, Globe };
const ICON_OPTIONS = Object.keys(ICONS);

// "Visa Type" classification dropdown. Add more options here as needed.
const VISA_TYPE_OPTIONS = ['Fee Paying'];

// Strips the native number-input spinner arrows so they don't overlap the
// "$"/"NZD"/"minutes" adornments positioned inside the field.
const NO_SPIN = '[appearance:textfield] [&::-webkit-outer-spin-button]:appearance-none [&::-webkit-inner-spin-button]:appearance-none';

const fmt = (n) => n === null || n === undefined
    ? '—'
    : Number(n).toLocaleString('en-NZ', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

const fmtDate = (iso) => iso
    ? new Date(iso).toLocaleDateString('en-NZ', { day: 'numeric', month: 'short', year: 'numeric' })
    : '—';

const money = (n) =>
    n === null || n === undefined || n === '' || isNaN(Number(n))
        ? '—'
        : Number(n).toLocaleString('en-NZ', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

function VisaIcon({ name, size = 18, className = '' }) {
    const Cmp = ICONS[name] || Globe;
    return <Cmp size={size} className={className} />;
}

export default function VisaTypes({ visaTypes = [], permissions = {} }) {
    const rows = Array.isArray(visaTypes) ? visaTypes : [];
    const perms = permissions ?? {};
    const [editing, setEditing] = useState(null);
    const [creating, setCreating] = useState(false);
    const [deleting, setDeleting] = useState(null);
    const { props } = usePage();

    useEffect(() => {
        if (props.flash?.success) toast.success(props.flash.success);
    }, [props.flash?.success]);

    return (
        <>
            <Head title="Visas" />
            {/* Wider than the old list — the table carries both quoted
                totals plus the consultation fee. */}
            <div className="max-w-7xl mx-auto p-6">
                <header className="mb-8 flex items-start justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-bold text-gray-900">Visas</h1>
                        <p className="text-sm text-gray-500 max-w-xl">
                            Edit the consultation fee, duration, and description shown to applicants on the visa chooser.
                            Price changes are audited automatically.
                        </p>
                    </div>
                    {perms.canCreate && (
                        <button
                            type="button"
                            onClick={() => setCreating(true)}
                            className="px-4 py-2 bg-gray-900 text-white text-sm font-semibold rounded-xl hover:bg-black transition-colors flex items-center gap-2"
                        >
                            <Plus size={14} strokeWidth={2.5} /> Add new visa
                        </button>
                    )}
                </header>

                <div className="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
                    {rows.length === 0 ? (
                        <div className="p-12 text-center">
                            <p className="text-sm font-semibold text-gray-700">No visas yet</p>
                            <p className="text-xs text-gray-500 mt-1">Seed VisaTypeSeeder to populate the default set.</p>
                        </div>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-left min-w-[900px]">
                                <thead>
                                    <tr className="bg-gray-50 border-b border-gray-100 text-[10px] font-bold uppercase tracking-wider text-gray-500">
                                        <th className="px-6 py-2.5">Visa</th>
                                        <th className="px-3 py-2.5">Code</th>
                                        <th className="px-3 py-2.5 text-right">Consultation</th>
                                        {/* The two quoted totals — what staff are
                                            actually asked for on the phone. */}
                                        <th className="px-3 py-2.5 text-right">Discount</th>
                                        <th className="px-3 py-2.5 text-right">Normal</th>
                                        <th className="px-3 py-2.5 text-center">Checklist</th>
                                        <th className="px-3 py-2.5 text-center">Status</th>
                                        <th className="px-6 py-2.5 text-right">&nbsp;</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-50">
                                    {rows.map((v) => {
                                        const byTier = Object.fromEntries(
                                            (v.fee_breakdown || []).map((f) => [f.tier, f])
                                        );
                                        const byTierOff = Object.fromEntries(
                                            (v.fee_breakdown_offshore || []).map((f) => [f.tier, f])
                                        );
                                        return (
                                            <tr key={v.id} className="hover:bg-gray-50/40">
                                                <td className="px-6 py-3">
                                                    <div className="flex items-center gap-3 min-w-0">
                                                        <div className="w-9 h-9 rounded-xl bg-gray-100 flex items-center justify-center flex-shrink-0">
                                                            <VisaIcon name={v.icon} size={16} className="text-gray-700" />
                                                        </div>
                                                        <div className="min-w-0">
                                                            <p className="font-semibold text-gray-900 text-sm truncate">{v.name}</p>
                                                            {v.short_description && (
                                                                <p className="text-xs text-gray-500 truncate max-w-[320px]">{v.short_description}</p>
                                                            )}
                                                        </div>
                                                    </div>
                                                </td>

                                                <td className="px-3 py-3">
                                                    <span className="text-[10px] font-mono font-bold uppercase text-gray-500 bg-gray-100 px-1.5 py-0.5 rounded">
                                                        {v.code}
                                                    </span>
                                                </td>

                                                <td className="px-3 py-3 text-right whitespace-nowrap">
                                                    <p className="text-sm font-semibold text-gray-900 tabular-nums">${fmt(v.consultation_price_nzd)}</p>
                                                    <p className="text-[11px] text-gray-400">{v.consultation_duration_minutes} min</p>
                                                </td>

                                                <td className="px-3 py-3 text-right whitespace-nowrap">
                                                    <span className="text-sm font-bold text-slate-800 tabular-nums">
                                                        ${fmt(byTier.discounted?.total)}
                                                    </span>
                                                    {byTierOff.discounted?.total != null && (
                                                        <span className="block text-[10px] text-gray-400 tabular-nums"
                                                            title="Offshore price">
                                                            off ${fmt(byTierOff.discounted?.total)}
                                                        </span>
                                                    )}
                                                </td>

                                                <td className="px-3 py-3 text-right whitespace-nowrap">
                                                    <span className="text-sm font-bold text-orange-700 tabular-nums">
                                                        ${fmt(byTier.normal?.total)}
                                                    </span>
                                                    {byTierOff.normal?.total != null && (
                                                        <span className="block text-[10px] text-gray-400 tabular-nums"
                                                            title="Offshore price">
                                                            off ${fmt(byTierOff.normal?.total)}
                                                        </span>
                                                    )}
                                                </td>

                                                <td className="px-3 py-3 text-center">
                                                    <span className="text-xs text-gray-500 tabular-nums">
                                                        {(v.checklist_items || []).length || <span className="text-gray-300">—</span>}
                                                    </span>
                                                </td>

                                                <td className="px-3 py-3 text-center">
                                                    <span className={`text-[10px] font-bold uppercase px-1.5 py-0.5 rounded ${
                                                        v.active ? 'text-emerald-700 bg-emerald-50' : 'text-amber-700 bg-amber-50'
                                                    }`}>
                                                        {v.active ? 'Active' : 'Inactive'}
                                                    </span>
                                                </td>

                                                <td className="px-6 py-3">
                                                    <div className="flex items-center justify-end gap-1.5">
                                                        {perms.canUpdate && (
                                                            <button
                                                                type="button"
                                                                onClick={() => setEditing(v)}
                                                                className="flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-gray-700 border border-gray-200 rounded-xl hover:border-gray-900 hover:text-gray-900 transition-colors"
                                                            >
                                                                <Pencil size={13} /> Edit
                                                            </button>
                                                        )}
                                                        {perms.canDelete && (
                                                            <button
                                                                type="button"
                                                                onClick={() => setDeleting(v)}
                                                                title="Delete visa type"
                                                                className="flex items-center justify-center w-8 h-8 text-rose-500 border border-gray-200 rounded-xl hover:border-rose-300 hover:bg-rose-50 transition-colors"
                                                            >
                                                                <Trash2 size={13} />
                                                            </button>
                                                        )}
                                                    </div>
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    )}
                </div>
            </div>

            {editing && (
                <EditModal
                    visaType={editing}
                    onClose={() => setEditing(null)}
                    canViewHistory={perms.canViewHistory}
                />
            )}
            {creating && (
                <CreateModal onClose={() => setCreating(false)} />
            )}
            {deleting && (
                <DeleteModal visaType={deleting} onClose={() => setDeleting(null)} />
            )}
        </>
    );
}

function prepareChecklistSave(data) {
    const usedKeys = new Set(['svf', 'rfi', ...data.checklist_items.map((item) => item.key)]);

    return {
        ...data,
        checklist_items: data.checklist_items.map((item) => {
            if (item.key || !item.label?.trim()) return item;

            const base = item.label.normalize('NFKD').replace(/[\u0300-\u036f]/g, '')
                .toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 80) || 'document';
            let key = base;
            let sequence = 2;
            while (usedKeys.has(key)) {
                const suffix = `_${sequence++}`;
                key = base.slice(0, 80 - suffix.length) + suffix;
            }
            usedKeys.add(key);

            return { ...item, key };
        }),
    };
}

/**
 * Create-new-visa-type modal. Mirrors the EditModal's field set but
 * exposes `code` (required, immutable after create) and doesn't surface
 * pricing-reason / history affordances.
 */
function CreateModal({ onClose }) {
    const { data, setData, post, transform, processing, errors, reset, clearErrors } = useForm({
        code: '',
        name: '',
        short_description: '',
        category: 'work',
        visa_type: VISA_TYPE_OPTIONS[0],
        consultation_price_nzd: 250,
        professional_fees: '',
        professional_fees_discounted: '',
        professional_fees_offshore: '',
        professional_fees_discounted_offshore: '',
        offshore_rrp_incl_gst: true,
        inz_application_fee: '',
        inz_application_fee_offshore: '',
        consultation_duration_minutes: 60,
        estimated_minutes: 15,
        inz_form_refs: '',
        icon: 'Globe',
        active: true,
        checklist_items: [],
        filename_pattern: '{name} - {label} - {date}',
    });

    const [tab, setTab] = useState('fees');

    const submit = (e) => {
        e.preventDefault();
        clearErrors();
        transform(prepareChecklistSave);
        post(`/portal/immigration/visa-types`, {
            preserveScroll: true,
            onSuccess: () => { reset(); onClose(); },
            // Surface the pane the error is actually on — an error message
            // attached to a hidden field reads as a save that failed for no
            // reason.
            onError: (errs) => setTab(hasSettingsError(errs) ? 'fees' : 'checklist'),
        });
    };

    return (
        <div
            className="fixed inset-0 z-[100] bg-black/40 backdrop-blur-sm flex items-start justify-center p-3 sm:p-5 overflow-y-auto"
            onClick={(e) => { if (e.target === e.currentTarget) onClose(); }}
        >
            {/* Near-fullscreen, but still a modal — a thin gutter keeps the
                backdrop visible on every edge. */}
            <div className="bg-white rounded-2xl shadow-2xl w-full max-w-[1600px] my-2">
                <div className="px-6 py-4 border-b border-gray-100 flex items-center justify-between flex-shrink-0">
                    <h2 className="text-lg font-bold text-gray-900">New visa</h2>
                    <button type="button" onClick={onClose} className="p-1 text-gray-400 hover:text-gray-700">
                        <X size={18} />
                    </button>
                </div>

                <ModalTabs
                    active={tab}
                    onChange={setTab}
                    tabs={[
                        { key: 'fees', label: 'Visa and fees', hasError: hasSettingsError(errors) },
                        { key: 'checklist', label: 'Visa checklist', count: data.checklist_items.length, hasError: hasChecklistError(errors) },
                    ]}
                />

                {/* One form, two panes — the inactive pane is hidden, not
                    unmounted, so nothing typed is lost on a tab switch. */}
                <form onSubmit={submit}>
                    {/* Profile layout: a live summary of the visa, then one
                        card per concern — identity, consultation, fees, status. */}
                    <div className={`px-6 py-5 space-y-5 bg-gray-50 ${tab === 'fees' ? '' : 'hidden'}`}>
                        {errors.error && (
                            <div className="rounded-xl border border-red-100 bg-red-50/60 p-3 text-sm text-red-700">
                                {errors.error}
                            </div>
                        )}

                        <VisaProfileHeader data={data} />

                        <div className="grid grid-cols-1 lg:grid-cols-3 gap-5 items-start">
                            <Card title="Identity" className="lg:col-span-2"
                                bodyClass="grid grid-cols-1 sm:grid-cols-3 gap-x-5 gap-y-4">
                                <Field label="Display name" error={errors.name}>
                                    <input
                                        type="text"
                                        value={data.name}
                                        onChange={(e) => setData('name', e.target.value)}
                                        maxLength={100}
                                        autoFocus
                                        placeholder="e.g. Post Study Work Visa"
                                        className={inputClass(errors.name)}
                                    />
                                </Field>

                                <Field label="Code" hint="Uppercase letters / numbers / dashes only — cannot be changed later" error={errors.code}>
                                    <input
                                        type="text"
                                        value={data.code}
                                        onChange={(e) => setData('code', e.target.value.toUpperCase())}
                                        maxLength={32}
                                        placeholder="e.g. PSW"
                                        className={inputClass(errors.code) + ' font-mono uppercase'}
                                    />
                                </Field>

                                <Field label="Visa Type" error={errors.visa_type}>
                                    <select
                                        value={data.visa_type}
                                        onChange={(e) => setData('visa_type', e.target.value)}
                                        className={inputClass(errors.visa_type)}
                                    >
                                        {VISA_TYPE_OPTIONS.map((opt) => (
                                            <option key={opt} value={opt}>{opt}</option>
                                        ))}
                                    </select>
                                </Field>

                                <Field label="Short description" error={errors.short_description} full>
                                    <textarea
                                        value={data.short_description}
                                        onChange={(e) => setData('short_description', e.target.value)}
                                        maxLength={200}
                                        rows={2}
                                        className={inputClass(errors.short_description)}
                                    />
                                </Field>
                            </Card>

                            <Card title="Consultation & form" bodyClass="space-y-4">
                                <Field label="Consultation price (NZD)" error={errors.consultation_price_nzd}>
                                    <div className="relative">
                                        <span className="absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none text-sm text-gray-400">$</span>
                                        <input
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            max="5000"
                                            value={data.consultation_price_nzd}
                                            onChange={(e) => setData('consultation_price_nzd', e.target.value)}
                                            className={inputClass(errors.consultation_price_nzd, `!pl-9 !pr-14 ${NO_SPIN}`)}
                                        />
                                        <span className="absolute right-3 top-1/2 -translate-y-1/2 pointer-events-none text-xs text-gray-400 font-semibold">NZD</span>
                                    </div>
                                </Field>

                                <div className="grid grid-cols-2 gap-4">
                                    <Field label="Duration" error={errors.consultation_duration_minutes}>
                                        <div className="relative">
                                            <input
                                                type="number"
                                                min="15"
                                                max="180"
                                                step="15"
                                                value={data.consultation_duration_minutes}
                                                onChange={(e) => setData('consultation_duration_minutes', e.target.value)}
                                                className={inputClass(errors.consultation_duration_minutes, `!pr-14 ${NO_SPIN}`)}
                                            />
                                            <span className="absolute right-2 top-1/2 -translate-y-1/2 pointer-events-none text-[10px] text-gray-400 font-semibold">mins</span>
                                        </div>
                                    </Field>

                                    <Field label="Form time" hint="Shown on the chooser" error={errors.estimated_minutes}>
                                        <div className="relative">
                                            <input
                                                type="number"
                                                min="5"
                                                max="60"
                                                value={data.estimated_minutes}
                                                onChange={(e) => setData('estimated_minutes', e.target.value)}
                                                className={inputClass(errors.estimated_minutes, `!pr-14 ${NO_SPIN}`)}
                                            />
                                            <span className="absolute right-2 top-1/2 -translate-y-1/2 pointer-events-none text-[10px] text-gray-400 font-semibold">mins</span>
                                        </div>
                                    </Field>
                                </div>

                                <div className="grid grid-cols-2 gap-4">
                                    <Field label="INZ form ref" error={errors.inz_form_refs}>
                                        <input
                                            type="text"
                                            value={data.inz_form_refs}
                                            onChange={(e) => setData('inz_form_refs', e.target.value)}
                                            placeholder="INZ 1012"
                                            className={inputClass(errors.inz_form_refs)}
                                        />
                                    </Field>

                                    <Field label="Icon" error={errors.icon}>
                                        <select
                                            value={data.icon}
                                            onChange={(e) => setData('icon', e.target.value)}
                                            className={inputClass(errors.icon)}
                                        >
                                            {ICON_OPTIONS.map((name) => (
                                                <option key={name} value={name}>{name}</option>
                                            ))}
                                        </select>
                                    </Field>
                                </div>

                                <Field label="Category" hint="Used for grouping in the visa chooser" error={errors.category}>
                                    <select
                                        value={data.category}
                                        onChange={(e) => setData('category', e.target.value)}
                                        className={inputClass(errors.category)}
                                    >
                                        <option value="study">Study</option>
                                        <option value="work">Work</option>
                                        <option value="family">Family / Partnership</option>
                                        <option value="resident">Residence</option>
                                        <option value="visitor">Visitor</option>
                                        <option value="other">Other</option>
                                    </select>
                                </Field>
                            </Card>
                        </div>

                        {/* Two fee schedules — onshore (applicant in NZ) and
                            offshore (applying from abroad). Each carries its own
                            discounted/normal tiers AND its own INZ application
                            fee, since the government charge differs by location. */}
                        <div className="space-y-5">
                            {LOCATIONS.map((loc) => (
                                <Card key={loc.key} title={`${loc.label} fees`} hint={loc.sub} bodyClass="!p-0">
                                    <FeeScheduleTable
                                        data={data}
                                        setData={setData}
                                        errors={errors}
                                        location={loc.key}
                                        rrpInclGst={loc.key === 'offshore' ? data.offshore_rrp_incl_gst !== false : true}
                                        onToggleRrp={loc.key === 'offshore' ? (v) => setData('offshore_rrp_incl_gst', v) : null}
                                    />
                                </Card>
                            ))}
                        </div>

                        <Card title="Status">
                            <label className="flex items-start gap-2 cursor-pointer">
                                <input
                                    type="checkbox"
                                    checked={data.active}
                                    onChange={(e) => setData('active', e.target.checked)}
                                    className="mt-1"
                                />
                                <div>
                                    <p className="text-sm font-semibold text-gray-900">Active</p>
                                    <p className="text-xs text-gray-500">Inactive visa types are hidden from the applicant visa chooser but stay in admin tooling.</p>
                                </div>
                            </label>
                        </Card>
                    </div>

                    <div className={tab === 'checklist' ? '' : 'hidden'}>
                        <div className="px-6 py-5 bg-gray-50">
                            <ChecklistEditor
                                items={data.checklist_items}
                                onChange={(next) => setData('checklist_items', next)}
                                pattern={data.filename_pattern}
                                onPatternChange={(v) => setData('filename_pattern', v)}
                                errors={errors}
                            />
                        </div>
                    </div>

                    <div className="px-6 py-3 border-t border-gray-100 flex items-center justify-end gap-3 flex-shrink-0">
                        <button type="button" onClick={onClose} disabled={processing}
                            className="px-4 py-2 text-sm font-semibold text-gray-600 hover:text-gray-900 transition-colors">
                            Cancel
                        </button>
                        <button type="submit" disabled={processing}
                            className="inline-flex items-center gap-2 px-5 py-2 bg-gray-900 text-white text-sm font-bold rounded-xl hover:bg-black transition-colors disabled:opacity-50">
                            <Plus size={14} strokeWidth={2.5} /> {processing ? 'Creating…' : 'Create visa type'}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    );
}

/**
 * Delete-confirmation modal. Server may reject if active assessments
 * reference this visa type — error surfaces via flash.
 */
function DeleteModal({ visaType, onClose }) {
    const [processing, setProcessing] = useState(false);

    const confirm = () => {
        setProcessing(true);
        router.delete(`/portal/immigration/visa-types/${visaType.id}`, {
            preserveScroll: true,
            onFinish: () => setProcessing(false),
            onSuccess: () => onClose(),
        });
    };

    return (
        <div
            className="fixed inset-0 z-[100] bg-black/40 backdrop-blur-sm flex items-center justify-center p-4"
            onClick={(e) => { if (e.target === e.currentTarget) onClose(); }}
        >
            <div className="bg-white rounded-2xl shadow-2xl w-full max-w-md">
                <div className="px-6 py-5 border-b border-gray-100">
                    <div className="flex items-center gap-3">
                        <div className="w-10 h-10 rounded-full bg-rose-100 flex items-center justify-center">
                            <AlertTriangle size={18} className="text-rose-600" />
                        </div>
                        <div>
                            <h3 className="text-base font-bold text-gray-900">Delete visa type?</h3>
                            <p className="text-xs text-gray-500 mt-0.5">This action is soft — the row hides but can be restored from the database.</p>
                        </div>
                    </div>
                </div>
                <div className="px-6 py-5">
                    <p className="text-sm text-gray-700">
                        You're about to delete <span className="font-semibold text-gray-900">{visaType.name}</span>{' '}
                        <span className="font-mono text-[11px] text-gray-400">({visaType.code})</span>.
                    </p>
                    <p className="text-xs text-gray-500 mt-2">
                        Active assessments using this type will block the delete — switch them to another type or wait for them to complete.
                    </p>
                </div>
                <div className="px-6 py-4 border-t border-gray-100 bg-gray-50 rounded-b-2xl flex items-center justify-end gap-3">
                    <button type="button" onClick={onClose} disabled={processing}
                        className="px-4 py-2 text-sm font-semibold text-gray-600 hover:text-gray-900 transition-colors">
                        Cancel
                    </button>
                    <button type="button" onClick={confirm} disabled={processing}
                        className="inline-flex items-center gap-2 px-5 py-2 bg-rose-600 text-white text-sm font-bold rounded-xl hover:bg-rose-700 transition-colors disabled:opacity-50">
                        <Trash2 size={14} /> {processing ? 'Deleting…' : 'Delete visa type'}
                    </button>
                </div>
            </div>
        </div>
    );
}

function EditModal({ visaType, onClose, canViewHistory }) {
    const { data, setData, post, transform, processing, errors, reset, clearErrors, isDirty } = useForm({
        name: visaType.name,
        code: visaType.code || '',
        short_description: visaType.short_description || '',
        visa_type: visaType.visa_type || VISA_TYPE_OPTIONS[0],
        consultation_price_nzd: visaType.consultation_price_nzd,
        professional_fees: visaType.professional_fees ?? '',
        professional_fees_discounted: visaType.professional_fees_discounted ?? '',
        professional_fees_offshore: visaType.professional_fees_offshore ?? '',
        professional_fees_discounted_offshore: visaType.professional_fees_discounted_offshore ?? '',
        offshore_rrp_incl_gst: visaType.offshore_rrp_incl_gst ?? true,
        inz_application_fee: visaType.inz_application_fee ?? '',
        inz_application_fee_offshore: visaType.inz_application_fee_offshore ?? '',
        consultation_duration_minutes: visaType.consultation_duration_minutes,
        estimated_minutes: visaType.estimated_minutes,
        inz_form_refs: visaType.inz_form_refs || '',
        icon: visaType.icon || 'Globe',
        active: visaType.active,
        // Existing checklist (or empty array if the visa type was created
        // before the column existed) — fully editable inside the modal.
        checklist_items: Array.isArray(visaType.checklist_items)
            ? visaType.checklist_items
            : [],
        filename_pattern: visaType.filename_pattern ?? '',
        updated_at: visaType.updated_at || '',
    });

    const [historyOpen, setHistoryOpen] = useState(false);
    const [tab, setTab] = useState('fees');

    const submit = (e) => {
        e.preventDefault();
        clearErrors();
        transform(prepareChecklistSave);
        post(`/portal/immigration/visa-types/${visaType.id}`, {
            preserveScroll: true,
            onSuccess: () => { reset(); onClose(); },
            // Surface the pane the error is actually on — an error message
            // attached to a hidden field reads as a save that failed for no
            // reason.
            onError: (errs) => setTab(hasSettingsError(errs) ? 'fees' : 'checklist'),
        });
    };

    return (
        <div
            className="fixed inset-0 z-[100] bg-black/40 backdrop-blur-sm flex items-start justify-center p-3 sm:p-5 overflow-y-auto"
            onClick={(e) => { if (e.target === e.currentTarget) onClose(); }}
        >
            {/* Near-fullscreen, but still a modal — a thin gutter keeps the
                backdrop visible on every edge. */}
            <div className="bg-white rounded-2xl shadow-2xl w-full max-w-[1600px] my-2">
                <div className="px-6 py-4 border-b border-gray-100 flex items-start justify-between flex-shrink-0">
                    <div>
                        <p className="text-[11px] font-bold uppercase tracking-[0.15em] text-purple-600">Edit visa type</p>
                        <h2 className="text-xl font-bold text-gray-900">{visaType.name}</h2>
                    </div>
                    <button type="button" onClick={onClose} className="p-1 text-gray-400 hover:text-gray-700">
                        <X size={18} />
                    </button>
                </div>

                <ModalTabs
                    active={tab}
                    onChange={setTab}
                    tabs={[
                        { key: 'fees', label: 'Visa and fees', hasError: hasSettingsError(errors) },
                        { key: 'checklist', label: 'Visa checklist', count: data.checklist_items.length, hasError: hasChecklistError(errors) },
                    ]}
                />

                {/* One form, two panes — the inactive pane is hidden, not
                    unmounted, so nothing typed is lost on a tab switch. */}
                <form onSubmit={submit}>
                    {/* Profile layout: a live summary of the visa, then one
                        card per concern — identity, consultation, fees, status. */}
                    <div className={`px-6 py-5 space-y-5 bg-gray-50 ${tab === 'fees' ? '' : 'hidden'}`}>
                        {errors.error && (
                            <div className="rounded-xl border border-red-100 bg-red-50/60 p-3 text-sm text-red-700">
                                {errors.error}
                            </div>
                        )}

                        <VisaProfileHeader data={data} />

                        <div className="grid grid-cols-1 lg:grid-cols-3 gap-5 items-start">
                            <Card title="Identity" className="lg:col-span-2"
                                bodyClass="grid grid-cols-1 sm:grid-cols-3 gap-x-5 gap-y-4">
                                <Field label="Display name" error={errors.name}>
                                    <input
                                        type="text"
                                        value={data.name}
                                        onChange={(e) => setData('name', e.target.value)}
                                        maxLength={100}
                                        className={inputClass(errors.name)}
                                    />
                                </Field>

                                <Field label="Code" hint="Uppercase letters / numbers / dashes only — must stay unique" error={errors.code}>
                                    <input
                                        type="text"
                                        value={data.code}
                                        onChange={(e) => setData('code', e.target.value.toUpperCase())}
                                        maxLength={32}
                                        className={inputClass(errors.code) + ' font-mono uppercase'}
                                    />
                                </Field>

                                <Field label="Visa Type" error={errors.visa_type}>
                                    <select
                                        value={data.visa_type}
                                        onChange={(e) => setData('visa_type', e.target.value)}
                                        className={inputClass(errors.visa_type)}
                                    >
                                        {VISA_TYPE_OPTIONS.map((opt) => (
                                            <option key={opt} value={opt}>{opt}</option>
                                        ))}
                                    </select>
                                </Field>

                                <Field label="Short description" error={errors.short_description} full>
                                    <textarea
                                        value={data.short_description}
                                        onChange={(e) => setData('short_description', e.target.value)}
                                        maxLength={200}
                                        rows={2}
                                        className={inputClass(errors.short_description)}
                                    />
                                </Field>
                            </Card>

                            <Card title="Consultation & form" bodyClass="space-y-4">
                                <Field label="Consultation price (NZD)" error={errors.consultation_price_nzd}>
                                    <div className="relative">
                                        <span className="absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none text-sm text-gray-400">$</span>
                                        <input
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            max="5000"
                                            value={data.consultation_price_nzd}
                                            onChange={(e) => setData('consultation_price_nzd', e.target.value)}
                                            className={inputClass(errors.consultation_price_nzd, `!pl-9 !pr-14 ${NO_SPIN}`)}
                                        />
                                        <span className="absolute right-3 top-1/2 -translate-y-1/2 pointer-events-none text-xs text-gray-400 font-semibold">NZD</span>
                                    </div>
                                </Field>

                                <div className="grid grid-cols-2 gap-4">
                                    <Field label="Duration" error={errors.consultation_duration_minutes}>
                                        <div className="relative">
                                            <input
                                                type="number"
                                                min="15"
                                                max="180"
                                                step="15"
                                                value={data.consultation_duration_minutes}
                                                onChange={(e) => setData('consultation_duration_minutes', e.target.value)}
                                                className={inputClass(errors.consultation_duration_minutes, `!pr-14 ${NO_SPIN}`)}
                                            />
                                            <span className="absolute right-2 top-1/2 -translate-y-1/2 pointer-events-none text-[10px] text-gray-400 font-semibold">mins</span>
                                        </div>
                                    </Field>

                                    <Field label="Form time" hint="Shown on the chooser" error={errors.estimated_minutes}>
                                        <div className="relative">
                                            <input
                                                type="number"
                                                min="5"
                                                max="60"
                                                value={data.estimated_minutes}
                                                onChange={(e) => setData('estimated_minutes', e.target.value)}
                                                className={inputClass(errors.estimated_minutes, `!pr-14 ${NO_SPIN}`)}
                                            />
                                            <span className="absolute right-2 top-1/2 -translate-y-1/2 pointer-events-none text-[10px] text-gray-400 font-semibold">mins</span>
                                        </div>
                                    </Field>
                                </div>

                                <div className="grid grid-cols-2 gap-4">
                                    <Field label="INZ form ref" error={errors.inz_form_refs}>
                                        <input
                                            type="text"
                                            value={data.inz_form_refs}
                                            onChange={(e) => setData('inz_form_refs', e.target.value)}
                                            placeholder="INZ 1012"
                                            className={inputClass(errors.inz_form_refs)}
                                        />
                                    </Field>

                                    <Field label="Icon" error={errors.icon}>
                                        <select
                                            value={data.icon}
                                            onChange={(e) => setData('icon', e.target.value)}
                                            className={inputClass(errors.icon)}
                                        >
                                            {ICON_OPTIONS.map((name) => (
                                                <option key={name} value={name}>{name}</option>
                                            ))}
                                        </select>
                                    </Field>
                                </div>
                            </Card>
                        </div>

                        {/* Two fee schedules — onshore (applicant in NZ) and
                            offshore (applying from abroad). Each carries its own
                            discounted/normal tiers AND its own INZ application
                            fee, since the government charge differs by location. */}
                        <div className="space-y-5">
                            {LOCATIONS.map((loc) => (
                                <Card key={loc.key} title={`${loc.label} fees`} hint={loc.sub} bodyClass="!p-0">
                                    <FeeScheduleTable
                                        data={data}
                                        setData={setData}
                                        errors={errors}
                                        location={loc.key}
                                        rrpInclGst={loc.key === 'offshore' ? data.offshore_rrp_incl_gst !== false : true}
                                        onToggleRrp={loc.key === 'offshore' ? (v) => setData('offshore_rrp_incl_gst', v) : null}
                                    />
                                </Card>
                            ))}
                        </div>

                        <div className="grid grid-cols-1 lg:grid-cols-2 gap-5 items-start">
                            <Card title="Status">
                                <label className="flex items-start gap-2 cursor-pointer">
                                    <input
                                        type="checkbox"
                                        checked={data.active}
                                        onChange={(e) => setData('active', e.target.checked)}
                                        className="mt-1"
                                    />
                                    <div className="flex-1">
                                        <p className="text-sm font-semibold text-gray-900">Active (visible to applicants on the chooser page)</p>
                                        {!data.active && (
                                            <p className="text-xs text-amber-700 bg-amber-50/70 border border-amber-100 rounded-xl px-3 py-2 mt-2 flex items-start gap-2">
                                                <AlertTriangle size={13} className="flex-shrink-0 mt-0.5" />
                                                Existing assessments for this visa type will continue, but no new ones can be created.
                                            </p>
                                        )}
                                    </div>
                                </label>
                            </Card>

                            {canViewHistory && (
                                <Card title="Price history">
                                    <button
                                        type="button"
                                        onClick={() => setHistoryOpen((s) => !s)}
                                        className="flex items-center gap-2 text-xs font-semibold text-gray-500 hover:text-gray-900"
                                    >
                                        <HistoryIcon size={13} />
                                        {historyOpen ? 'Hide' : 'Show'} previous price changes
                                        {historyOpen ? <ChevronUp size={13} /> : <ChevronDown size={13} />}
                                    </button>
                                    {historyOpen && (
                                        <div className="mt-3 rounded-xl border border-gray-100 bg-gray-50/50 px-4 py-3">
                                            {visaType.price_history && visaType.price_history.length > 0 ? (
                                                <ul className="space-y-2.5">
                                                    {visaType.price_history.map((h) => (
                                                        <li key={h.id} className="text-xs">
                                                            <p className="text-gray-700">
                                                                <span className="font-semibold">
                                                                    {h.old_price_nzd === null ? '—' : `$${fmt(h.old_price_nzd)}`} → ${fmt(h.new_price_nzd)}
                                                                </span>
                                                                <span className="text-gray-400 ml-2">{fmtDate(h.changed_at)}</span>
                                                            </p>
                                                            <p className="text-gray-500 mt-0.5">
                                                                Changed by {h.changed_by || 'unknown'} · <span title={h.reason}>{h.reason.length > 100 ? h.reason.slice(0, 100) + '…' : h.reason}</span>
                                                            </p>
                                                        </li>
                                                    ))}
                                                </ul>
                                            ) : (
                                                <p className="text-xs text-gray-400">No previous price changes recorded</p>
                                            )}
                                        </div>
                                    )}
                                </Card>
                            )}
                        </div>
                    </div>

                    <div className={`px-6 py-5 bg-gray-50 ${tab === 'checklist' ? '' : 'hidden'}`}>
                        <ChecklistEditor
                            items={data.checklist_items}
                            onChange={(next) => setData('checklist_items', next)}
                            pattern={data.filename_pattern}
                            onPatternChange={(v) => setData('filename_pattern', v)}
                            errors={errors}
                        />
                    </div>
                </form>

                <div className="px-6 py-3 border-t border-gray-100 flex items-center justify-between gap-2 flex-shrink-0">
                    <span className={`text-[12px] ${isDirty ? 'text-amber-600 font-medium' : 'text-gray-400'}`}>
                        {isDirty ? 'Unsaved changes' : 'No unsaved changes'}
                    </span>
                    <div className="flex items-center gap-2">
                        <button
                            type="button"
                            onClick={onClose}
                            className="px-4 py-2 text-sm text-gray-500 hover:text-gray-900"
                        >
                            Cancel
                        </button>
                        <button
                            type="button"
                            onClick={submit}
                            disabled={processing}
                            className="flex items-center gap-2 px-5 py-2 bg-purple-600 text-white text-sm font-semibold rounded-xl hover:bg-purple-700 disabled:opacity-60"
                        >
                            <Save size={14} />
                            {processing ? 'Saving…' : (tab === 'checklist' ? 'Save checklist' : 'Save changes')}
                        </button>
                    </div>
                </div>
            </div>
        </div>
    );
}

/**
 * Form field. Cards lay their own grid out, so the default is to occupy one
 * cell; `full` spans whatever grid it lands in, `span` overrides explicitly.
 */
function Field({ label, hint, required, error, children, full = false, span = '' }) {
    return (
        <div className={full ? 'col-span-full' : span}>
            <label className="block text-sm font-semibold text-gray-800 mb-1">
                {label} {required && <span className="text-red-500">*</span>}
            </label>
            {children}
            {hint && !error && <p className="text-xs text-gray-500 mt-1">{hint}</p>}
            {error && <p className="text-xs text-red-500 mt-1">{error}</p>}
        </div>
    );
}

function Divider({ children }) {
    return (
        <div className="sm:col-span-2 lg:col-span-12 border-t border-gray-100 pt-4">
            <p className="text-[11px] font-bold uppercase tracking-[0.2em] text-gray-400">{children}</p>
        </div>
    );
}

// gray-300 rather than gray-200: on a white card the lighter border all but
// disappears, so fields read as floating text instead of inputs.
const inputClass = (error, extra = '') =>
    `w-full rounded-xl border bg-white ${error ? 'border-red-300' : 'border-gray-300'} px-3 py-2 text-sm text-gray-900 focus:outline-none focus:border-gray-900 focus:ring-1 focus:ring-gray-900 ${extra}`;

/**
 * Inline editor for the per-visa document checklist. Each row is one
 * `{ key, label, hint, required }` object inside the array; rows can be
 * added, removed, and reordered. Server-side validation errors land on
 * `checklist_items.0.key` style paths, which we surface inline.
 */
/**
 * Tab strip for the visa modals — "Visa and fees" vs "Visa checklist".
 *
 * Both panes belong to one form, so switching tabs must not lose anything:
 * the inactive pane is hidden with CSS, never unmounted. A tab carrying a
 * validation error is flagged, otherwise a failed save could point at a field
 * the staffer can't see.
 */
function ModalTabs({ tabs, active, onChange }) {
    return (
        <div className="px-6 border-b border-gray-100 flex gap-1">
            {tabs.map((t) => {
                const on = t.key === active;
                return (
                    <button
                        key={t.key}
                        type="button"
                        onClick={() => onChange(t.key)}
                        className={`relative -mb-px px-4 py-2.5 text-sm font-semibold border-b-2 transition-colors ${
                            on
                                ? 'border-gray-900 text-gray-900'
                                : 'border-transparent text-gray-400 hover:text-gray-700'
                        }`}
                    >
                        {t.label}
                        {t.count !== undefined && (
                            <span className={`ml-1.5 text-[11px] tabular-nums ${on ? 'text-gray-400' : 'text-gray-300'}`}>
                                {t.count}
                            </span>
                        )}
                        {t.hasError && (
                            <span className="absolute top-1.5 right-1 w-1.5 h-1.5 rounded-full bg-red-500"
                                title="This tab has a validation error" />
                        )}
                    </button>
                );
            })}
        </div>
    );
}

/** True when any validation error key belongs to the checklist editor. */
const hasChecklistError = (errors) =>
    Object.keys(errors || {}).some((k) => k.startsWith('checklist_items'));

/** True when any error belongs to the settings pane (i.e. isn't a checklist one). */
const hasSettingsError = (errors) =>
    Object.keys(errors || {}).some((k) => !k.startsWith('checklist_items'));

// NZ GST. Mirrors VisaType::GST_RATE — fees are entered exclusive of GST and
// the RRP adds it on top.
const GST_RATE = 0.15;

/** Colour identity per pricing tier — heading blocks only. */
const TIER_TONES = {
    discounted: { banner: 'bg-slate-800', head: 'bg-slate-800 text-white', headSub: 'text-white/60', chip: 'bg-slate-100 text-slate-700' },
    normal:     { banner: 'bg-orange-700', head: 'bg-orange-700 text-white', headSub: 'text-white/70', chip: 'bg-orange-100 text-orange-800' },
};

/**
 * Which form field holds the {location, tier} professional fee. Mirrors
 * VisaType::FEE_FIELDS on the server — onshore is the original pair, offshore
 * the parallel one.
 */
const FEE_FIELDS = {
    onshore:  { discounted: 'professional_fees_discounted', normal: 'professional_fees', inz: 'inz_application_fee' },
    offshore: { discounted: 'professional_fees_discounted_offshore', normal: 'professional_fees_offshore', inz: 'inz_application_fee_offshore' },
};

const LOCATIONS = [
    { key: 'onshore', label: 'Onshore', sub: 'Applicant in New Zealand' },
    { key: 'offshore', label: 'Offshore', sub: 'Applicant applying from abroad' },
];

/**
 * The two quoted tiers for a location, derived from the form state. Mirrors
 * VisaType::feeBreakdown() on the server — the header summary and the fee
 * table both read from here so they can never disagree.
 */
function computeTiers(data, location = 'onshore') {
    const fields = FEE_FIELDS[location] || FEE_FIELDS.onshore;

    const rawInz = data[fields.inz];
    const inz = rawInz === '' || rawInz === null || rawInz === undefined
        ? null
        : Number(rawInz);

    const build = (key, title, note, field) => {
        const raw = data[field];
        const excl = raw === '' || raw === null || raw === undefined ? null : Number(raw);
        const inclVal = excl === null || isNaN(excl) ? null : excl * (1 + GST_RATE);
        // The INZ fee is a government charge passed straight through, so no
        // GST is added to it — it joins the total after the uplift.
        const total = inclVal === null && inz === null ? null : (inclVal || 0) + (inz || 0);
        return { key, title, note, field, excl: excl === null || isNaN(excl) ? null : excl, incl: inclVal, total, tone: TIER_TONES[key] };
    };

    return {
        inz,
        tiers: [
            build('discounted', 'Discounted price', 'Pay now basis', fields.discounted),
            build('normal', 'Normal price', 'Payment plan', fields.normal),
        ],
    };
}

/**
 * Titled panel — one concern per card, the profile layout's building block.
 *
 * White card on the pane's grey canvas: white-on-white gave the sections no
 * edge at all, so the whole form read as one undifferentiated sheet.
 */
function Card({ title, hint, children, className = '', bodyClass = '' }) {
    return (
        <section className={`rounded-xl border border-gray-200 bg-white shadow-sm overflow-hidden ${className}`}>
            {title && (
                <header className="px-4 py-2.5 bg-slate-800">
                    <h3 className="text-[11px] font-bold uppercase tracking-[0.15em] text-white">{title}</h3>
                    {hint && <p className="text-[11px] text-white/60 mt-0.5">{hint}</p>}
                </header>
            )}
            <div className={`px-4 py-4 ${bodyClass}`}>{children}</div>
        </section>
    );
}

/**
 * Profile header — the visa as it currently reads, assembled live from the
 * form. Gives the pane something to be *about*, and puts the two quoted
 * totals in view while the fees below are being edited.
 */
function VisaProfileHeader({ data }) {
    return (
        <div className="rounded-xl border border-gray-200 bg-white shadow-sm px-5 py-4 flex flex-wrap items-center gap-x-6 gap-y-3">
            <div className="w-12 h-12 rounded-xl bg-gray-100 border border-gray-200 flex items-center justify-center flex-shrink-0">
                <VisaIcon name={data.icon} size={22} className="text-gray-700" />
            </div>

            <div className="min-w-0 flex-1">
                <div className="flex items-center gap-2 flex-wrap">
                    <p className="text-base font-bold text-gray-900 truncate">
                        {data.name || <span className="text-gray-300">Untitled visa</span>}
                    </p>
                    {data.code && (
                        <span className="text-[10px] font-mono font-bold uppercase text-gray-500 bg-gray-200/70 px-1.5 py-0.5 rounded">
                            {data.code}
                        </span>
                    )}
                    <span className={`text-[10px] font-bold uppercase px-1.5 py-0.5 rounded ${
                        data.active ? 'text-emerald-700 bg-emerald-100' : 'text-amber-700 bg-amber-100'
                    }`}>
                        {data.active ? 'Active' : 'Inactive'}
                    </span>
                </div>
                <p className="text-xs text-gray-500 mt-0.5 truncate">
                    {[data.visa_type, data.category, data.inz_form_refs].filter(Boolean).join(' · ') || 'No classification set'}
                </p>
            </div>

            {/* Live totals — what the applicant is actually quoted, per
                location so both schedules stay in view while editing. */}
            <div className="flex flex-wrap items-start gap-x-5 gap-y-2 flex-shrink-0">
                {LOCATIONS.map((loc) => {
                    const { tiers } = computeTiers(data, loc.key);
                    return (
                        <div key={loc.key} className="flex flex-col gap-1">
                            <p className="text-[9px] font-bold uppercase tracking-[0.15em] text-gray-400">{loc.label}</p>
                            <div className="flex items-center gap-2">
                                {tiers.map((t) => (
                                    <div key={t.key} className={`rounded-lg px-3 py-1.5 text-right ${t.tone.chip}`}>
                                        <p className="text-[9px] font-bold uppercase tracking-wider opacity-70">{t.note}</p>
                                        <p className="text-sm font-bold tabular-nums">${money(t.total)}</p>
                                    </div>
                                ))}
                            </div>
                        </div>
                    );
                })}
            </div>
        </div>
    );
}

/**
 * The visa's fee schedule, laid out exactly the way it is quoted: the two
 * pricing tiers side by side across one row, each with its own INZ fee,
 * professional fees (excl / incl GST) and total.
 *
 * Only the two GST-exclusive professional fees and the shared INZ fee are
 * editable — the RRP and totals come from computeTiers(), so they can't be
 * entered wrong or drift out of step with the header summary.
 */
function FeeScheduleTable({ data, setData, errors, location = 'onshore', rrpInclGst = true, onToggleRrp = null }) {
    const { inz, tiers } = computeTiers(data, location);
    const fields = FEE_FIELDS[location] || FEE_FIELDS.onshore;
    // Whether the RRP column shows the GST-inclusive figure (excl x 1.15) or
    // the raw GST-exclusive fee. The Total (fees + INZ) follows the same basis
    // so the row stays internally consistent.
    const rrpValue = (t) => (rrpInclGst ? t.incl : t.excl);
    const rrpLabel = rrpInclGst ? 'RRP incl GST' : 'RRP excl GST';
    const rowTotal = (t) => {
        const rrp = rrpValue(t);
        return rrp === null && inz === null ? null : (rrp || 0) + (inz || 0);
    };

    const priceInput = (field, error) => (
        <div className="relative">
            <span className="absolute left-2 top-1/2 -translate-y-1/2 pointer-events-none text-[11px] text-gray-400">$</span>
            <input
                type="number"
                step="0.01"
                min="0"
                value={data[field]}
                onChange={(e) => setData(field, e.target.value)}
                placeholder="0.00"
                className={inputClass(error, `!pl-5 !pr-2 !py-1.5 !text-xs font-bold text-center ${NO_SPIN}`)}
            />
        </div>
    );

    return (
        <div>
            {/* Sits flush inside its card — the card supplies the border. */}
            <div className="bg-white overflow-x-auto">
                <table className="w-full text-left table-fixed min-w-[720px]">
                    <thead>
                        {/* Tier banners spanning their four columns. */}
                        <tr>
                            {tiers.map((t, i) => (
                                <th
                                    key={t.key}
                                    colSpan={4}
                                    className={`px-3 py-2 text-center text-white ${t.tone.banner} ${i === 0 ? '' : 'border-l-2 border-white'}`}
                                >
                                    <span className="text-[11px] font-bold uppercase tracking-wider">{t.title}</span>
                                    <span className="ml-1.5 text-[10px] font-semibold opacity-75">[{t.note}]</span>
                                </th>
                            ))}
                        </tr>
                        {/* Headers are centred over their figures — a label
                            offset from the number under it leaves nothing to
                            read down the column. */}
                        <tr className="text-[10px] font-bold uppercase tracking-wider text-center">
                            {tiers.map((t, i) => (
                                <React.Fragment key={t.key}>
                                    <th className={`px-3 py-2 w-[12.5%] ${t.tone.head} ${i === 0 ? '' : 'border-l-2 border-white'}`}>
                                        INZ fee
                                        <span className={`block font-semibold normal-case tracking-normal ${t.tone.headSub}`}>&nbsp;</span>
                                    </th>
                                    <th className={`px-3 py-2 w-[12.5%] ${t.tone.head}`}>
                                        Prof fees
                                        <span className={`block font-semibold normal-case tracking-normal ${t.tone.headSub}`}>excl GST</span>
                                    </th>
                                    <th className={`px-3 py-2 w-[12.5%] ${t.tone.head}`}>
                                        Prof fees
                                        {onToggleRrp ? (
                                            <select
                                                value={rrpInclGst ? 'incl' : 'excl'}
                                                onChange={(e) => onToggleRrp(e.target.value === 'incl')}
                                                className={`block mx-auto mt-0.5 border-0 bg-transparent text-[10px] font-semibold normal-case tracking-normal cursor-pointer focus:outline-none focus:ring-0 ${t.tone.headSub}`}
                                            >
                                                <option value="incl" className="text-gray-900">RRP incl GST</option>
                                                <option value="excl" className="text-gray-900">RRP excl GST</option>
                                            </select>
                                        ) : (
                                            <span className={`block font-semibold normal-case tracking-normal ${t.tone.headSub}`}>{rrpLabel}</span>
                                        )}
                                    </th>
                                    <th className={`px-3 py-2 w-[12.5%] ${t.tone.head}`}>
                                        Total
                                        <span className={`block font-semibold normal-case tracking-normal ${t.tone.headSub}`}>fees + INZ</span>
                                    </th>
                                </React.Fragment>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {/* Column rules run through the data row so each figure
                            stays tied to the header above it. */}
                        <tr className="align-middle divide-x divide-gray-100">
                            {tiers.map((t, i) => (
                                <React.Fragment key={t.key}>
                                    {/* One INZ fee serves both tiers of THIS
                                        location — editable under Discounted,
                                        echoed under Normal so each side still
                                        totals up on its own. Onshore/offshore
                                        each carry their own INZ fee. */}
                                    <td className={`px-2 py-3 ${i === 0 ? '' : '!border-l-2 !border-gray-300'}`}>
                                        {i === 0 ? priceInput(fields.inz, errors[fields.inz]) : (
                                            <p className="text-xs font-bold tabular-nums text-center text-gray-400"
                                                title="The same INZ fee applies to both tiers at this location">
                                                {money(inz)}
                                            </p>
                                        )}
                                    </td>
                                    <td className="px-2 py-3">{priceInput(t.field, errors[t.field])}</td>
                                    {/* Derived, not editable — flat gray so it
                                        reads as a result, not an empty input. */}
                                    <td className="px-2 py-3 bg-gray-50/60">
                                        <p className="text-xs font-bold tabular-nums text-center text-gray-600">{money(rrpValue(t))}</p>
                                    </td>
                                    <td className="px-2 py-3 bg-gray-50/60">
                                        <p className="text-sm font-bold tabular-nums text-center text-gray-900">{money(rowTotal(t))}</p>
                                    </td>
                                </React.Fragment>
                            ))}
                        </tr>
                    </tbody>
                </table>
            </div>
            {/* The GST explanation lives on the card header now. Only this
                location's field errors surface here. */}
            {(() => {
                const msg = errors[fields.normal] || errors[fields.discounted] || errors[fields.inz];
                return msg ? (
                    <p className="text-xs text-red-500 px-4 py-2 bg-red-50 border-t border-red-100">{msg}</p>
                ) : null;
            })()}
        </div>
    );
}

/**
 * A checklist cell that behaves like a word processor: the text wraps and the
 * box grows taller to fit it, so a long hint or key is readable in full
 * without scrolling the table sideways.
 */
function GrowCell({ value, onChange, className = '', breakAll = false, ...rest }) {
    const ref = useRef(null);

    const fit = (el) => {
        if (! el) return;
        el.style.height = 'auto';
        // scrollHeight covers content + padding but NOT the border, while the
        // box is border-box — so assigning it raw leaves the text clipped by
        // exactly the border width. Measure the border and add it back.
        const border = el.offsetHeight - el.clientHeight;
        el.style.height = `${el.scrollHeight + border}px`;
    };

    // Re-fit on value change (template load, reorder) and once after mount,
    // since fonts/CSS may not have settled when the first measure runs.
    useEffect(() => { fit(ref.current); }, [value]);
    useEffect(() => {
        const id = requestAnimationFrame(() => fit(ref.current));
        return () => cancelAnimationFrame(id);
    }, []);

    // The checklist pane is rendered but display:none while the "Visa and
    // fees" tab is open, so the mount-time measure runs at zero height and the
    // text ends up clipped once the tab is shown. Watch the box: when its
    // WIDTH changes — which is what happens on hidden→visible — re-fit. Guarding
    // on width means our own height changes never re-trigger the observer.
    useEffect(() => {
        const el = ref.current;
        if (! el || typeof ResizeObserver === 'undefined') return;
        let lastW = el.clientWidth;
        const ro = new ResizeObserver(() => {
            const w = el.clientWidth;
            if (w !== lastW) { lastW = w; fit(el); }
        });
        ro.observe(el);
        return () => ro.disconnect();
    }, []);

    return (
        <textarea
            ref={ref}
            rows={1}
            value={value}
            onChange={(e) => { onChange(e); fit(e.target); }}
            // These are single-line values that only *display* wrapped —
            // don't let Enter smuggle a newline into the saved text.
            onKeyDown={(e) => { if (e.key === 'Enter') e.preventDefault(); }}
            className={`${className} resize-none overflow-hidden leading-snug ${breakAll ? 'break-all' : 'break-words'}`}
            {...rest}
        />
    );
}

// Placeholders offered for the filename pattern / overrides.
const FILENAME_VARS = [
    ['{name}', 'Applicant name'],
    ['{date}', "Today's date"],
    ['{visa}', 'Visa type'],
    ['{code}', 'Case reference'],
    ['{label}', 'This document'],
];
const DEFAULT_FILENAME_PATTERN = '{name} - {label} - {date}';

// Sample values used to preview how a pattern resolves for a real upload.
function previewFilename(template, label) {
    let dateSample;
    try { dateSample = new Date().toLocaleDateString('en-NZ', { day: 'numeric', month: 'short', year: 'numeric' }); }
    catch (e) { dateSample = ''; }
    const sample = { '{name}': 'Aroha Ngata', '{date}': dateSample, '{visa}': 'Work Visa', '{code}': 'IMM-0001' };
    const out = String(template || '')
        .replace(/\{name\}|\{date\}|\{visa\}|\{code\}|\{label\}/gi, (m) => {
            const key = m.toLowerCase();
            if (key === '{label}') return label || 'Document';
            return sample[key] ?? m;
        })
        .replace(/[\\/:*?"<>|]+/g, '-')
        .replace(/\s+/g, ' ')
        .trim();
    return out ? `${out}.pdf` : '';
}

function ChecklistEditor({ items = [], onChange, pattern = '', onPatternChange = () => {}, errors = {} }) {
    const set = (i, patch) =>
        onChange(items.map((it, idx) => (idx === i ? { ...it, ...patch } : it)));

    const remove = (i) => onChange(items.filter((_, idx) => idx !== i));

    // Insert a copy of item `i` right after it. Keys must stay unique, so the
    // clone's key gets a `_copy` suffix for the staffer to adjust.
    const duplicate = (i) => {
        const src = items[i] || {};
        const copy = { ...src, key: src.key ? `${src.key}_copy` : '' };
        onChange([...items.slice(0, i + 1), copy, ...items.slice(i + 1)]);
    };

    const addTo = (category) => {
        onChange([...items, { key: '', category: category || '', label: '', hint: '', required: true, filename: '' }]);
        setCollapsedSections((current) => ({ ...current, [category]: false }));
        setExpanded(items.length);
    };

    const moveToSection = (i, category) => set(i, { category });

    // Group items into sections by category, in first-appearance order.
    const sections = [];
    const sectionIndex = new Map();
    items.forEach((it, idx) => {
        const cat = (String(it.category || '').trim()) || 'General';
        if (! sectionIndex.has(cat)) { sectionIndex.set(cat, sections.length); sections.push({ name: cat, indices: [] }); }
        sections[sectionIndex.get(cat)].indices.push(idx);
    });
    // Sequential display numbers (01, 02, …) following the on-screen order.
    const flatOrder = sections.flatMap((s) => s.indices);
    const displayNo = (idx) => String(flatOrder.indexOf(idx) + 1).padStart(2, '0');

    const [expanded, setExpanded] = useState(null);
    const [collapsedSections, setCollapsedSections] = useState({});
    const draggedIndex = useRef(null);
    const [dropIndex, setDropIndex] = useState(null);
    const reorderHandles = useRef(new Map());

    const reorder = (indices, from, to) => {
        const fromPosition = indices.indexOf(from);
        const toPosition = indices.indexOf(to);
        if (fromPosition < 0 || toPosition < 0 || from === to) return;

        const order = [...indices];
        order.splice(fromPosition, 1);
        order.splice(toPosition, 0, from);
        const next = [...items];
        indices.forEach((index, position) => { next[index] = items[order[position]]; });
        setExpanded((current) => order.includes(current) ? indices[order.indexOf(current)] : current);
        onChange(next);
    };

    const clearDrag = () => {
        draggedIndex.current = null;
        setDropIndex(null);
    };

    const toggleSection = (name) => setCollapsedSections((c) => ({ ...c, [name]: ! c[name] }));
    const collapseAll = () => {
        const allCollapsed = sections.length > 0 && sections.every((s) => collapsedSections[s.name]);
        const next = {};
        if (! allCollapsed) sections.forEach((s) => { next[s.name] = true; });
        setCollapsedSections(next);
    };

    const newSection = () => {
        const name = (window.prompt('New section name (e.g. Identity, Employment)') || '').trim();
        if (! name) return;
        addTo(name);
    };

    // Totals for the summary card.
    const total = items.length;
    const requiredCount = items.filter((it) => it.required !== false).length;
    const optionalCount = total - requiredCount;
    const overrideCount = items.filter((it) => String(it.filename || '').trim() !== '').length;

    const errAt = (i, field) => errors[`checklist_items.${i}.${field}`];
    const saveError = Object.entries(errors).find(([key]) => key.startsWith('checklist_items'))?.[1];

    // ── Loadable templates ──────────────────────────────────────────────
    // Fetched lazily the first time the picker is focused. Applying one
    // replaces the current checklist (after a confirm when non-empty), so a
    // hand-made visa can adopt a ready checklist without touching the seeder.
    const [templates, setTemplates] = useState([]);
    const [loadingTemplates, setLoadingTemplates] = useState(false);
    const [templatesLoaded, setTemplatesLoaded] = useState(false);

    const loadTemplates = () => {
        if (templatesLoaded || loadingTemplates) return;
        setLoadingTemplates(true);
        fetch('/portal/immigration/visa-types/templates', { headers: { Accept: 'application/json' } })
            .then((r) => (r.ok ? r.json() : { templates: [] }))
            .then((d) => { setTemplates(d.templates || []); setTemplatesLoaded(true); })
            .catch(() => setTemplates([]))
            .finally(() => setLoadingTemplates(false));
    };

    const applyTemplate = (key) => {
        const tpl = templates.find((t) => t.key === key);
        if (! tpl) return;
        if (items.length > 0 && ! window.confirm(
            `Replace the current ${items.length} checklist item(s) with the "${tpl.label}" template (${tpl.count} items)?`
        )) return;
        onChange((tpl.items || []).map((it) => {
            // Legacy templates embed the section in the label as
            // "Section · Name" — split it out so the Section column is
            // populated either way.
            const [sec, ...rest] = String(it.label || '').split(' · ');
            const hasPrefix = rest.length > 0;
            return {
                key:         it.key || '',
                category:    it.category || (hasPrefix ? sec : ''),
                label:       hasPrefix ? rest.join(' · ') : (it.label || ''),
                hint:        it.hint || '',
                required:    it.required !== false,
                filename:    it.filename || '',
                file_code:   it.file_code || '',
                file_suffix: it.file_suffix || '',
            };
        }));
    };

    return (
        <div className="grid grid-cols-1 lg:grid-cols-4 gap-5 items-start">
            {/* ── Main column: sections + document rows ─────────────────── */}
            <div className="lg:col-span-3 min-w-0 space-y-4">
                <div className="flex items-start justify-between gap-3">
                    <p className="text-[12px] text-gray-500 leading-relaxed">
                        Drag the handle to reorder documents within a section. Add at least one named document to a section to show it on the case and client checklist.
                    </p>
                    <div className="flex items-center gap-2 flex-shrink-0">
                        <button type="button" onClick={collapseAll} className="text-[11px] font-medium text-gray-500 hover:text-gray-900 whitespace-nowrap">Collapse all</button>
                        <select
                            value=""
                            onMouseDown={loadTemplates}
                            onFocus={loadTemplates}
                            onChange={(e) => { applyTemplate(e.target.value); e.target.value = ''; }}
                            className="text-[11px] border border-gray-200 rounded-lg px-2.5 py-1.5 bg-white text-gray-700 hover:border-gray-300 cursor-pointer"
                        >
                            <option value="">{loadingTemplates ? 'Loading…' : 'Load template…'}</option>
                            {templates.map((t) => (
                                <option key={t.key} value={t.key}>{t.label} ({t.count})</option>
                            ))}
                        </select>
                    </div>
                </div>

                {saveError && <p role="alert" className="text-xs text-red-700">{saveError}</p>}

                {items.length === 0 && (
                    <div className="border-2 border-dashed border-gray-200 rounded-xl px-4 py-8 text-center bg-white">
                        <p className="text-xs text-gray-400">No documents yet — add a section, then documents to it.</p>
                    </div>
                )}

                {sections.map((section) => {
                    const isCollapsed = ! ! collapsedSections[section.name];
                    const secReq = section.indices.filter((idx) => items[idx].required !== false).length;
                    return (
                        <div key={section.name} className="space-y-2">
                            <button type="button" onClick={() => toggleSection(section.name)}
                                className="flex items-center gap-2 w-full text-left group">
                                {isCollapsed ? <ChevronRight size={14} className="text-gray-400" /> : <ChevronDown size={14} className="text-gray-400" />}
                                <span className="text-[12px] font-bold text-gray-800 uppercase tracking-wide">{section.name}</span>
                                <span className="text-[11px] text-gray-400">{section.indices.length} document{section.indices.length === 1 ? '' : 's'} · {secReq} required</span>
                            </button>

                            {! isCollapsed && section.indices.map((idx, position) => {
                                const it = items[idx];
                                const isOpen = expanded === idx;
                                const isOverride = String(it.filename || '').trim() !== '';
                                const canDrop = () => draggedIndex.current !== idx && section.indices.includes(draggedIndex.current);
                                const isDropTarget = dropIndex === idx;
                                return (
                                    <div key={idx}
                                        className={`rounded-xl border bg-white overflow-hidden ${isDropTarget ? 'border-purple-500 ring-1 ring-inset ring-purple-500' : 'border-gray-200'}`}
                                        onDragOver={(event) => {
                                            if (!canDrop()) return;
                                            event.preventDefault();
                                            event.dataTransfer.dropEffect = 'move';
                                            setDropIndex(idx);
                                        }}
                                        onDragLeave={(event) => {
                                            if (!event.currentTarget.contains(event.relatedTarget)) {
                                                setDropIndex((current) => current === idx ? null : current);
                                            }
                                        }}
                                        onDrop={(event) => {
                                            if (!canDrop()) return;
                                            event.preventDefault();
                                            reorder(section.indices, draggedIndex.current, idx);
                                            clearDrag();
                                        }}>
                                        {/* Collapsed row */}
                                        <div className="flex items-center pl-2">
                                            {section.indices.length > 1 && (
                                                <button type="button" draggable
                                                    ref={(element) => {
                                                        if (element) reorderHandles.current.set(idx, element);
                                                        else reorderHandles.current.delete(idx);
                                                    }}
                                                    aria-label={`Reorder ${it.label || 'untitled document'}`}
                                                    title="Drag or use the Up and Down arrow keys to reorder"
                                                    className="inline-flex h-8 w-7 shrink-0 cursor-grab items-center justify-center rounded text-gray-400 hover:bg-gray-100 hover:text-gray-800 active:cursor-grabbing"
                                                    onDragStart={(event) => {
                                                        event.dataTransfer.setData('application/x-visa-checklist-row', String(idx));
                                                        event.dataTransfer.effectAllowed = 'move';
                                                        draggedIndex.current = idx;
                                                    }}
                                                    onDragEnd={clearDrag}
                                                    onKeyDown={(event) => {
                                                        if (event.key !== 'ArrowUp' && event.key !== 'ArrowDown') return;
                                                        event.preventDefault();
                                                        const target = section.indices[position + (event.key === 'ArrowUp' ? -1 : 1)];
                                                        if (target === undefined) return;
                                                        reorder(section.indices, idx, target);
                                                        requestAnimationFrame(() => reorderHandles.current.get(target)?.focus());
                                                    }}>
                                                    <GripVertical size={16} aria-hidden="true" className="pointer-events-none" />
                                                </button>
                                            )}
                                            <button type="button" onClick={() => setExpanded(isOpen ? null : idx)}
                                                className="min-w-0 flex flex-1 items-center gap-3 px-3 py-2.5 text-left hover:bg-gray-50/60">
                                                <span className="font-mono text-[11px] text-gray-300 w-6 flex-shrink-0">{displayNo(idx)}</span>
                                                <div className="min-w-0 flex-1">
                                                    <p className="text-[13px] font-semibold text-gray-900 truncate">{it.label || <span className="text-gray-400 font-normal">Untitled document</span>}</p>
                                                    {it.hint && <p className="text-[11px] text-gray-400 truncate">{it.hint}</p>}
                                                </div>
                                                <span className="hidden sm:inline font-mono text-[10.5px] text-gray-500 bg-gray-100 rounded px-1.5 py-0.5 truncate max-w-[150px] flex-shrink-0">{it.key || '—'}</span>
                                                <span className="hidden md:inline text-[11px] truncate max-w-[190px] flex-shrink-0">
                                                    {isOverride
                                                        ? <span className="font-mono text-purple-600">{it.filename}</span>
                                                        : <span className="text-gray-400">Standard pattern</span>}
                                                </span>
                                                <span className={`text-[10.5px] font-semibold px-2 py-0.5 rounded-full flex-shrink-0 ${it.required !== false ? 'bg-blue-50 text-blue-700' : 'bg-gray-100 text-gray-500'}`}>
                                                    {it.required !== false ? 'Required' : 'Optional'}
                                                </span>
                                            </button>
                                        </div>

                                        {/* Expanded inline editor */}
                                        {isOpen && (
                                            <div className="border-t border-gray-100 bg-gray-50 px-4 py-4 space-y-4">
                                                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                                    <div>
                                                        <label className="block text-[10px] font-bold uppercase tracking-wider text-gray-500 mb-1">Label the client sees</label>
                                                        <input value={it.label || ''} onChange={(e) => set(idx, { label: e.target.value })}
                                                            placeholder="Passport (PDF)" aria-label="Label the client sees" autoFocus maxLength={120} className={inputClass(errAt(idx, 'label'))} />
                                                        {errAt(idx, 'label') && <p className="text-[10px] text-red-500 mt-0.5">{errAt(idx, 'label')}</p>}
                                                    </div>
                                                    <div>
                                                        <label className="block text-[10px] font-bold uppercase tracking-wider text-gray-500 mb-1">Match key <span className="text-gray-400 normal-case font-normal">· auto from label</span></label>
                                                        <input value={it.key || ''} onChange={(e) => set(idx, { key: e.target.value.toLowerCase().replace(/[^a-z0-9_]/g, '_') })}
                                                            placeholder="Generated when saved" aria-label="Match key" maxLength={80} className={inputClass(errAt(idx, 'key')) + ' font-mono'} />
                                                        {errAt(idx, 'key') && <p className="text-[10px] text-red-500 mt-0.5">{errAt(idx, 'key')}</p>}
                                                    </div>
                                                    <div>
                                                        <label className="block text-[10px] font-bold uppercase tracking-wider text-gray-500 mb-1">Helper text</label>
                                                        <textarea value={it.hint || ''} onChange={(e) => set(idx, { hint: e.target.value })} rows={3}
                                                            placeholder="Clear colour scan of your current, valid passport." className={inputClass(errAt(idx, 'hint')) + ' resize-y'} />
                                                    </div>
                                                    <div>
                                                        <label className="block text-[10px] font-bold uppercase tracking-wider text-gray-500 mb-1">Filename</label>
                                                        <div className="flex gap-1 mb-1.5">
                                                            <button type="button" onClick={() => set(idx, { filename: '' })}
                                                                className={`text-[11px] px-2.5 py-1 rounded-lg font-medium ${! isOverride ? 'bg-slate-800 text-white' : 'bg-white text-gray-600 border border-gray-200'}`}>Standard pattern</button>
                                                            <button type="button" onClick={() => set(idx, { filename: it.filename || pattern || DEFAULT_FILENAME_PATTERN })}
                                                                className={`text-[11px] px-2.5 py-1 rounded-lg font-medium ${isOverride ? 'bg-purple-600 text-white' : 'bg-white text-gray-600 border border-gray-200'}`}>Override</button>
                                                        </div>
                                                        {isOverride ? (
                                                            <>
                                                                <input value={it.filename || ''} onChange={(e) => set(idx, { filename: e.target.value })}
                                                                    placeholder={DEFAULT_FILENAME_PATTERN} className={inputClass(errAt(idx, 'filename')) + ' font-mono text-[12px]'} />
                                                                <div className="flex flex-wrap gap-1 mt-1.5">
                                                                    {FILENAME_VARS.map(([token]) => (
                                                                        <button key={token} type="button"
                                                                            onClick={() => set(idx, { filename: `${it.filename || ''}${token}` })}
                                                                            className="font-mono text-[10px] px-1.5 py-0.5 rounded border border-gray-200 bg-white text-gray-600 hover:border-purple-300 hover:text-purple-700">{token}</button>
                                                                    ))}
                                                                </div>
                                                                <p className="font-mono text-[11px] text-gray-500 mt-1.5">→ {previewFilename(it.filename, it.label) || '—'}</p>
                                                            </>
                                                        ) : (
                                                            <p className="text-[11px] text-gray-500">Follows the standard pattern → <span className="font-mono text-gray-700">{previewFilename(pattern || DEFAULT_FILENAME_PATTERN, it.label) || '—'}</span></p>
                                                        )}
                                                    </div>
                                                </div>

                                                <div className="flex flex-wrap items-center gap-3">
                                                    <button type="button" onClick={() => setExpanded(null)}
                                                        className="px-4 py-1.5 bg-gray-900 text-white text-[12px] font-semibold rounded-lg hover:bg-gray-800">Done</button>
                                                    <button type="button" onClick={() => duplicate(idx)}
                                                        className="text-[12px] text-gray-600 hover:text-gray-900">Duplicate</button>
                                                    <label className="text-[12px] text-gray-600 inline-flex items-center gap-1.5">
                                                        Move to section…
                                                        <select value={it.category || section.name}
                                                            onChange={(e) => moveToSection(idx, e.target.value)}
                                                            className="text-[11px] border border-gray-200 rounded-lg px-2 py-1 bg-white">
                                                            {sections.map((s) => <option key={s.name} value={s.name}>{s.name}</option>)}
                                                        </select>
                                                    </label>
                                                    <button type="button" onClick={() => { remove(idx); setExpanded(null); }}
                                                        className="ml-auto text-[12px] font-medium text-rose-600 hover:text-rose-800">Remove</button>
                                                </div>
                                            </div>
                                        )}
                                    </div>
                                );
                            })}

                            {! isCollapsed && (
                                <button type="button" onClick={() => addTo(section.name)}
                                    className="text-[12px] font-semibold text-purple-600 hover:text-purple-800">+ Add document to {section.name}</button>
                            )}
                        </div>
                    );
                })}

                <button type="button" onClick={newSection}
                    className="w-full text-left rounded-xl border border-dashed border-gray-300 bg-white px-4 py-3 hover:border-gray-900 transition-colors">
                    <span className="text-[13px] font-semibold text-gray-800">+ New section</span>
                    <span className="text-[11px] text-gray-400"> Sections group the checklist for the client.</span>
                </button>
            </div>

            {/* ── Sidebar: standard pattern, stats, overrides note ──────── */}
            <div className="lg:col-span-1 min-w-0 space-y-4">
                {/* Standard filename pattern */}
                <div className="rounded-xl border border-gray-200 bg-white overflow-hidden">
                    <div className="px-3 py-2 border-b border-gray-100 bg-gray-50">
                        <p className="text-[10px] font-bold uppercase tracking-[0.15em] text-gray-500">Standard filename pattern</p>
                    </div>
                    <div className="p-3 space-y-2.5">
                        <input value={pattern || ''} onChange={(e) => onPatternChange(e.target.value)}
                            placeholder={DEFAULT_FILENAME_PATTERN} className={inputClass(errors.filename_pattern) + ' font-mono text-[12px]'} />
                        <div className="flex flex-wrap gap-1">
                            {FILENAME_VARS.map(([token]) => (
                                <button key={token} type="button"
                                    onClick={() => onPatternChange(`${pattern || ''}${token}`)}
                                    className="font-mono text-[10px] px-1.5 py-0.5 rounded border border-purple-100 bg-purple-50 text-purple-700 hover:bg-purple-100">{token}</button>
                            ))}
                        </div>
                        <div className="pt-1">
                            <p className="text-[10px] text-gray-400">Every upload lands as</p>
                            <p className="font-mono text-[11px] text-gray-700 break-all">{previewFilename(pattern || DEFAULT_FILENAME_PATTERN, 'Passport (PDF)') || '—'}</p>
                        </div>
                        <ul className="space-y-1 pt-2 border-t border-gray-100">
                            {FILENAME_VARS.map(([token, desc]) => (
                                <li key={token} className="flex items-center justify-between gap-2">
                                    <span className="font-mono text-[10.5px] text-purple-700">{token}</span>
                                    <span className="text-[10px] text-gray-500">{desc}</span>
                                </li>
                            ))}
                        </ul>
                    </div>
                </div>

                {/* This checklist — counts + progress + per-section breakdown */}
                <div className="rounded-xl border border-gray-200 bg-white overflow-hidden">
                    <div className="px-3 py-2 border-b border-gray-100 bg-gray-50">
                        <p className="text-[10px] font-bold uppercase tracking-[0.15em] text-gray-500">This checklist</p>
                    </div>
                    <div className="p-3 space-y-2.5">
                        <p className="text-2xl font-bold text-gray-900 leading-none">{total} <span className="text-[12px] font-medium text-gray-400">documents</span></p>
                        <div className="h-1.5 rounded-full bg-gray-100 overflow-hidden">
                            <div className="h-full bg-purple-500" style={{ width: total ? `${Math.round((requiredCount / total) * 100)}%` : '0%' }} />
                        </div>
                        <p className="text-[11px]">
                            <span className="text-purple-600 font-medium">● {requiredCount} required</span>
                            <span className="text-gray-400 ml-2">● {optionalCount} optional</span>
                        </p>
                        {sections.length > 0 && (
                            <ul className="space-y-1 pt-2 border-t border-gray-100">
                                {sections.map((s) => (
                                    <li key={s.name} className="flex items-center justify-between gap-2">
                                        <span className="text-[11.5px] text-gray-700 truncate">{s.name}</span>
                                        <span className="text-[11px] text-gray-400 flex-shrink-0">{s.indices.length}</span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                </div>

                {/* Overrides note */}
                {overrideCount > 0 && (
                    <div className="rounded-xl border border-amber-200 bg-amber-50 p-3">
                        <p className="text-[12px] font-semibold text-amber-800">{overrideCount} filename override{overrideCount === 1 ? '' : 's'}</p>
                        <p className="text-[11px] text-amber-700 mt-0.5 leading-snug">Overrides stop following the standard pattern. Keep them for documents the client is told to name a specific way.</p>
                    </div>
                )}
            </div>
        </div>
    );
}
