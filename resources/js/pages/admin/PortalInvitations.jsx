import { Fragment, useEffect, useMemo, useRef, useState } from "react";
import { createPortal } from "react-dom";
import { Head, Link, router, usePage } from "@inertiajs/react";
import { toast } from "sonner";
import axios from "axios";
import PortalLoginDetailsDialog from "@/components/PortalLoginDetailsDialog";
import {
    Search, UserCheck, UserX, Mail, Clock, Copy, Check, ExternalLink,
    KeyRound, ShieldOff, X, Eye, EyeOff, RefreshCw, AlertTriangle,
    MoreHorizontal,
} from "lucide-react";

const STATUS_STYLES = {
    pending:  { label: "Pending approval", chip: "bg-amber-100 text-amber-700 border-amber-200" },
    sent:     { label: "Invitation sent",  chip: "bg-blue-100 text-blue-700 border-blue-200" },
    accepted: { label: "Active",           chip: "bg-emerald-100 text-emerald-700 border-emerald-200" },
    revoked:  { label: "Revoked",          chip: "bg-gray-100 text-gray-500 border-gray-200" },
};

const fmt = (iso) => iso ? new Date(iso).toLocaleString("en-NZ", { day: "2-digit", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit" }) : "—";

export default function PortalInvitations({ invitations = [], canReviewFamilyAccess = false }) {
    const { flash, auth } = usePage().props;
    const [query, setQuery] = useState("");
    const [statusFilter, setStatusFilter] = useState("All");
    const [typeFilter, setTypeFilter] = useState("all");
    const [savingId, setSavingId] = useState(null);
    const [copiedFor, setCopiedFor] = useState(null);

    // Flash from approve() includes the setup URL so admin can share it
    // by hand if SMTP isn't configured — common during demo / staging.
    const flashLink = flash?.invitation_link;
    const flashLeadId = flash?.invitation_link_lead_id;

    // Keep generated passwords in this modal’s local state only.
    const [credsModal, setCredsModal] = useState(null);
    const [familyApproval, setFamilyApproval] = useState(null);
    const [loginDetails, setLoginDetails] = useState(null);

    const filtered = useMemo(() => {
        const q = query.trim().toLowerCase();
        return invitations.filter((inv) => {
            if (typeFilter !== "all" && (inv.type || "lead") !== typeFilter) return false;
            if (statusFilter !== "All" && inv.status !== statusFilter) return false;
            if (!q) return true;
            return [inv.name, inv.email, inv.lead_id].filter(Boolean).join(" ").toLowerCase().includes(q);
        });
    }, [invitations, query, statusFilter, typeFilter]);

    // Status counts respect the active type tab so the stat cards match the table.
    const counts = useMemo(() => {
        return invitations
            .filter((inv) => typeFilter === "all" || (inv.type || "lead") === typeFilter)
            .reduce((acc, inv) => { acc[inv.status] = (acc[inv.status] || 0) + 1; return acc; }, {});
    }, [invitations, typeFilter]);

    // Per-type totals for the tab badges (independent of the type tab itself).
    const typeCounts = useMemo(() => {
        return invitations.reduce((acc, inv) => {
            const t = inv.type || "lead";
            acc[t] = (acc[t] || 0) + 1;
            acc.all += 1;
            return acc;
        }, { all: 0, lead: 0, student: 0, case: 0 });
    }, [invitations]);

    const post = (url, leadId, data = {}) => {
        setSavingId(leadId);
        if (url.endsWith("/generate-credentials") || url.endsWith("/reset-password")) {
            axios.post(url, data, { headers: { Accept: "application/json" } }).then(({ data: result }) => {
                setFamilyApproval(null);
                setLoginDetails(null);
                setCredsModal(result.credentials);
                toast.success(result.message);
                router.reload({ only: ["invitations"] });
            }).catch(error => {
                const response = error.response?.data;
                toast.error(response?.errors?.error?.[0] || response?.message || "Could not issue credentials.");
            }).finally(() => setSavingId(null));
            return;
        }
        router.post(url, data, {
            onSuccess: () => setFamilyApproval(null),
            preserveScroll: true,
            // Surface the server's specific reason (e.g. email collision, already
            // active) instead of silently doing nothing when the action is
            // rejected via withErrors(['error' => ...]).
            onError: (errors) => toast.error(errors?.error || "That action couldn't be completed. Please try again."),
            onFinish: () => setSavingId(null),
        });
    };

    const openLoginDetails = async (inv) => {
        setSavingId(inv.id);
        try {
            const { data } = await axios.get(`/admin/leads/${inv.id}/portal-invitation/login-details`);
            setLoginDetails({ inv, account: data });
        } catch {
            toast.error("Could not load login details.");
        } finally {
            setSavingId(null);
        }
    };

    const reset = (inv) => {
        const reactivates = inv.status === "revoked";
        const msg = reactivates
            ? `Reactivate ${inv.name}'s account with a new passphrase?`
            : `Reset the password for ${inv.name}? The old password will stop working immediately.`;
        if (window.confirm(msg)) {
            post(`/admin/leads/${inv.id}/portal-invitation/reset-password`, inv.id, { confirm_reset: true });
        }
    };

    const copyLink = (url, leadId) => {
        navigator.clipboard?.writeText(url).then(() => {
            setCopiedFor(leadId);
            setTimeout(() => setCopiedFor(null), 2000);
        });
    };

    return (
        <div className="space-y-6 max-w-[1600px] mx-auto pb-12">
            <Head title="Portal Invitations" />

            {/* Header */}
            <div>
                <h1 className="text-2xl font-bold text-gray-900 tracking-tight flex items-center gap-2.5">
                    <KeyRound size={22} className="text-gray-500" />
                    Lead Portal Invitations
                </h1>
                <p className="text-sm text-gray-600 mt-1.5 max-w-2xl">
                    Sales agents request portal access; you approve so the invitation email is sent. Active accounts can be revoked any time.
                </p>
                {["admin", "super_admin"].includes(auth?.user?.role) &&
                    <Link className="mt-2 mr-4 inline-block text-sm font-semibold text-teal-800 underline" href="/admin/portal-invitations/affiliates">Affiliate Partner Invitations</Link>}
                {auth?.modules?.includes("employer_portal_invitation") &&
                    <Link className="mt-2 inline-block text-sm font-semibold text-teal-800 underline" href="/admin/portal-invitations/employers">Employer Portal Invitations</Link>}
            </div>

            {/* Type tabs — split the list by pipeline. A person converted to an
                immigration case shows under Cases, one converted to a student
                under Students, everyone else under Leads. */}
            <div className="flex flex-wrap gap-1 border-b border-gray-200">
                {[
                    { key: "all",     label: "All" },
                    { key: "lead",    label: "Leads" },
                    { key: "student", label: "Students" },
                    { key: "case",    label: "Cases" },
                ].map((t) => {
                    const active = typeFilter === t.key;
                    return (
                        <button
                            key={t.key}
                            type="button"
                            onClick={() => setTypeFilter(t.key)}
                            className={`relative px-4 py-2.5 text-sm font-semibold transition-colors -mb-px border-b-2 ${
                                active
                                    ? "border-gray-900 text-gray-900"
                                    : "border-transparent text-gray-500 hover:text-gray-800"
                            }`}
                        >
                            {t.label}
                            <span className={`ml-2 inline-flex items-center justify-center min-w-[20px] h-5 px-1.5 rounded-full text-[11px] font-bold ${
                                active ? "bg-gray-900 text-white" : "bg-gray-100 text-gray-500"
                            }`}>
                                {typeCounts[t.key] || 0}
                            </span>
                        </button>
                    );
                })}
            </div>

            {/* Flash banner — shows the setup link after approval so admin
                can copy/share it manually if mail driver is `log`. */}
            {flashLink && (
                <div className="bg-emerald-50 border border-emerald-200 rounded-2xl p-5 flex items-start gap-4">
                    <div className="w-10 h-10 rounded-xl bg-emerald-500 text-white flex items-center justify-center flex-shrink-0">
                        <Mail size={18} />
                    </div>
                    <div className="flex-1 min-w-0">
                        <p className="text-sm font-semibold text-emerald-900">
                            Invitation sent for {flashLeadId}
                        </p>
                        <p className="text-xs text-emerald-700 mt-1 mb-3">
                            The email is on its way. If your mail driver is set to <code className="bg-white/60 px-1 rounded">log</code>, copy the link below to share manually.
                        </p>
                        <div className="flex items-center gap-2">
                            <input
                                readOnly
                                value={flashLink}
                                className="flex-1 text-xs bg-white border border-emerald-200 rounded-lg px-3 py-2 font-mono text-gray-700 truncate"
                                onClick={(e) => e.target.select()}
                            />
                            <button
                                type="button"
                                onClick={() => copyLink(flashLink, "flash")}
                                className="inline-flex items-center gap-1.5 px-3 py-2 bg-emerald-600 text-white rounded-lg text-xs font-semibold hover:bg-emerald-700 transition-colors"
                            >
                                {copiedFor === "flash" ? <Check size={13} /> : <Copy size={13} />}
                                {copiedFor === "flash" ? "Copied" : "Copy"}
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {/* Stats */}
            <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
                <StatCard label="Pending" value={counts.pending || 0} icon={<Clock size={13} className="text-amber-500" />} />
                <StatCard label="Sent" value={counts.sent || 0} icon={<Mail size={13} className="text-blue-500" />} />
                <StatCard label="Active" value={counts.accepted || 0} icon={<UserCheck size={13} className="text-emerald-500" />} />
                <StatCard label="Revoked" value={counts.revoked || 0} icon={<ShieldOff size={13} className="text-gray-400" />} />
            </div>

            {/* Toolbar */}
            <div className="bg-white p-4 rounded-2xl shadow-sm border border-gray-100 flex flex-col lg:flex-row gap-3 lg:items-center lg:justify-between">
                <div className="relative w-full lg:w-96">
                    <Search className="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400" />
                    <input
                        type="text"
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        placeholder="Search name, email, or lead ID…"
                        className="block w-full pl-9 pr-3 py-2.5 border border-gray-200 rounded-xl bg-gray-50 text-sm placeholder-gray-400 focus:outline-none focus:bg-white focus:ring-2 focus:ring-blue-500 transition-all"
                    />
                </div>
                <div className="flex flex-wrap gap-1.5">
                    {["All", "pending", "sent", "accepted", "revoked"].map((s) => (
                        <button
                            key={s}
                            type="button"
                            onClick={() => setStatusFilter(s)}
                            className={`px-3.5 py-1.5 rounded-xl text-xs font-bold capitalize transition-all border ${
                                statusFilter === s
                                    ? "bg-gray-900 text-white border-gray-900"
                                    : "bg-white text-gray-600 border-gray-200 hover:bg-gray-50"
                            }`}
                        >
                            {s}
                        </button>
                    ))}
                </div>
            </div>

            {familyApproval && (
                <FamilyApproval {...familyApproval} saving={savingId === familyApproval.inv.id}
                    onClose={() => setFamilyApproval(null)} onSave={(data) => post(familyApproval.url, familyApproval.inv.id, data)} />
            )}

            {loginDetails && <PortalLoginDetailsDialog accounts={[loginDetails.account]} loginUrl={loginDetails.account.login_url}
                onClose={() => setLoginDetails(null)} onReset={loginDetails.account.active && savingId === null ? () => reset(loginDetails.inv) : null} />}

            {credsModal && (
                <CredentialsModal
                    credentials={credsModal}
                    onClose={() => setCredsModal(null)}
                />
            )}

            {/* Table */}
            <div className="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden">
                <div className="overflow-x-auto">
                    <table className="min-w-full text-sm">
                        <thead className="bg-gray-50/80 border-b border-gray-100">
                            <tr className="text-left text-xs font-bold text-gray-500 uppercase tracking-wider">
                                <th className="px-6 py-4">Lead</th>
                                <th className="px-6 py-4">Status</th>
                                <th className="px-6 py-4">Requested by</th>
                                <th className="px-6 py-4">Approved by</th>
                                <th className="px-6 py-4 text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-gray-50">
                            {filtered.length === 0 && (
                                <tr>
                                    <td colSpan={5} className="py-20 text-center">
                                        <div className="flex flex-col items-center gap-3 text-gray-400">
                                            <div className="w-14 h-14 rounded-2xl bg-gray-50 flex items-center justify-center">
                                                <KeyRound size={22} />
                                            </div>
                                            <p className="text-sm font-medium">
                                                {invitations.length === 0
                                                    ? "No invitations yet. Sales agents request access from the lead detail page."
                                                    : "No invitations match your filters."}
                                            </p>
                                        </div>
                                    </td>
                                </tr>
                            )}
                            {filtered.map((inv) => {
                                const style = STATUS_STYLES[inv.status] || STATUS_STYLES.pending;
                                return (
                                    <tr key={inv.id} className="hover:bg-gray-50/60 transition-colors">
                                        <td className="px-6 py-4">
                                            <div className="flex items-center gap-2">
                                                <span className="font-semibold text-gray-900">{inv.name}</span>
                                                <TypeBadge type={inv.type} />
                                            </div>
                                            <div className="text-xs text-gray-500 mt-0.5">{inv.email}</div>
                                            <div className="text-[11px] text-gray-300 font-mono mt-0.5">{inv.lead_id}</div>
                                        </td>
                                        <td className="px-6 py-4">
                                            <span className={`inline-flex px-2.5 py-1 rounded-md text-xs font-bold border ${style.chip}`}>
                                                {style.label}
                                            </span>
                                            {inv.status === "sent" && inv.expires_at && (
                                                <div className="text-[11px] text-gray-400 mt-1.5">
                                                    Expires {fmt(inv.expires_at)}
                                                </div>
                                            )}
                                            {inv.status === "accepted" && inv.accepted_at && (
                                                <div className="text-[11px] text-gray-400 mt-1.5">
                                                    Joined {fmt(inv.accepted_at)}
                                                </div>
                                            )}
                                        </td>
                                        <td className="px-6 py-4 text-xs text-gray-600">
                                            <div className="font-medium">{inv.requested_by || "—"}</div>
                                            <div className="text-gray-400 mt-0.5">{fmt(inv.requested_at)}</div>
                                        </td>
                                        <td className="px-6 py-4 text-xs text-gray-600">
                                            <div className="font-medium">{inv.approved_by || "—"}</div>
                                            <div className="text-gray-400 mt-0.5">{fmt(inv.approved_at)}</div>
                                        </td>
                                        <td className="px-6 py-4 text-right">
                                            <div className="inline-flex justify-end">
                                                <RowMenu label={`Actions for ${inv.name}`} items={rowActions(inv, post, canReviewFamilyAccess, setFamilyApproval, openLoginDetails, reset)} />
                                            </div>
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    );
}

// ── Row actions ──────────────────────────────────────────────────────────
// Builds the kebab-menu items for one invitation row. Same behaviour as the
// old inline buttons (confirm dialogs included) — just collapsed into the
// 3-dots menu. `post` is the page's inertia POST helper.
function rowActions(inv, post, canReviewFamilyAccess, openFamilyApproval, openLoginDetails, reset) {
    const url = (path) => `/admin/leads/${inv.id}/portal-invitation/${path}`;
    const items = [];
    const canReview = canReviewFamilyAccess && inv.type === "case" && !inv.shared_assessment_access;
    const openReview = (generate) => openFamilyApproval({
        inv, generate, reviewUrl: url("family-review"), url: url(generate ? "generate-credentials" : "family-cases"),
    });

    if (inv.status === "pending" || (canReview && inv.status === "revoked")) {
        items.push({
            key: "generate", label: inv.status === "revoked" ? "Grant access again" : "Generate credentials", icon: KeyRound,
            onClick: () => {
                if (canReview) {
                    openReview(true);
                    return;
                }
                if (confirm(`Generate login credentials for ${inv.name} and email them to ${inv.email}? The email includes their password and how to reset it. The password is also shown here once.`)) {
                    post(url("generate-credentials"), inv.id);
                }
            },
        });
    }

    if (canReview && inv.has_active_account && inv.status === "accepted") {
        items.push({ key: "family", label: "Review family access", icon: KeyRound, onClick: () => openReview(false) });
    }

    if (canReviewFamilyAccess && inv.has_account && !inv.shared_assessment_access) {
        items.push({ key: "details", label: "View login details", icon: Eye, onClick: () => openLoginDetails(inv) });
    }

    if (canReviewFamilyAccess && inv.has_account && !inv.shared_assessment_access && !(canReview && inv.status === "revoked")) {
        const reactivates = inv.status === "revoked";
        items.push({
            key: "reset",
            label: reactivates ? "Reset password & reactivate" : "Reset password",
            icon: RefreshCw,
            onClick: () => reset(inv),
        });
    }

    items.push({ key: "lead", label: "Open lead", icon: ExternalLink, href: `/admin/leads/${inv.id}` });

    // ── Destructive actions (rendered at the bottom under a divider) ──
    if (inv.status === "pending") {
        items.push({
            key: "reject", label: "Reject request", icon: UserX, danger: true,
            onClick: () => post(url("reject"), inv.id),
        });
    }
    if ((inv.status === "sent" || inv.status === "accepted") && (inv.has_account || inv.shared_assessment_access)) {
        items.push({
            key: "revoke", label: "Revoke access", icon: ShieldOff, danger: true,
            onClick: () => {
                const message = inv.shared_assessment_access
                    ? `Remove ${inv.name}'s assessment from the shared family login?`
                    : `Revoke portal access for ${inv.name}? Their login and shared family assessments will be disabled.`;
                if (confirm(message)) {
                    post(url("revoke"), inv.id);
                }
            },
        });
    }

    return items;
}

// ── Kebab (3-dots) row menu ──────────────────────────────────────────────
// Portalled to <body> so it's never clipped by the table's overflow. Mirrors
// the RowMenu used across the sales/education/immigration portal tables.
function FamilyApproval({ inv, reviewUrl, generate, saving, onClose, onSave }) {
    const [review, setReview] = useState(null);
    const [error, setError] = useState("");
    const [selected, setSelected] = useState([]);
    const [confirmRelease, setConfirmRelease] = useState(false);

    useEffect(() => {
        const request = new AbortController();
        axios.get(reviewUrl, { signal: request.signal, headers: { Accept: "application/json" } })
            .then(({ data }) => setReview(data))
            .catch((failure) => {
                if (!request.signal.aborted) setError(failure.response?.data?.message || "Could not review case matches. Close and try again.");
            });
        return () => request.abort();
    }, [reviewUrl]);

    const recovery = review?.recovery;
    const matchingCases = generate ? review?.candidates : review?.matching_cases;
    const eligibleIds = new Set(review?.candidates.map((item) => item.id));
    const submit = () => onSave({
        reviewed_email: review.email,
        family_case_ids: selected,
        ...(recovery && { release_revoked_case_id: recovery.case_id }),
    });

    return (
        <div className="fixed inset-0 z-50 grid place-items-center bg-black/50 p-4">
            <section role="dialog" aria-modal="true" aria-labelledby="family-approval-title" className="w-full max-w-lg rounded-xl bg-white p-6 shadow-xl">
                <h2 id="family-approval-title" className="font-bold text-gray-900">{generate ? "Generate portal access" : "Review family access"}</h2>
                {error && <p role="alert" className="mt-3 text-sm text-red-700">{error}</p>}
                {!review && !error && <p role="status" className="mt-3 text-sm text-gray-700">Checking current case emails…</p>}
                {review && <>
                    <p className="mt-2 text-sm text-gray-700">{!generate && "Primary login · "}{inv.name} · {review.email}</p>
                    {review.blocked && <p role="alert" className="mt-3 rounded-lg bg-red-50 p-3 text-sm text-red-800">
                        Another login holds this email. Verify the account in Portal Invitations before trying again.
                    </p>}
                    {recovery && <div className="mt-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">
                        <p className="font-semibold">A revoked login still holds this email</p>
                        <p className="mt-1">Former case {recovery.name} · {recovery.reference}. Releasing the email keeps the former login disabled and preserves its case history.</p>
                        <label className="mt-2 flex items-start gap-2">
                            <input type="checkbox" checked={confirmRelease} disabled={saving} onChange={(event) => setConfirmRelease(event.target.checked)} />
                            <span>I verified the intended account and approve releasing this email.</span>
                        </label>
                    </div>}
                    {matchingCases?.length ? <>
                        {review.candidates.length > 0 && <p className="mt-3 text-sm text-gray-700">Select only the confirmed family members who should share this login.</p>}
                        <fieldset className="mt-2 max-h-60 overflow-auto rounded-lg border border-gray-200">
                            <legend className="px-2 text-sm font-semibold">Matching cases</legend>
                            {matchingCases.map((item) => eligibleIds.has(item.id) ? (
                                <label key={item.id} className="flex items-center gap-3 p-3 text-sm">
                                    <input type="checkbox" checked={selected.includes(item.id)} disabled={saving}
                                        onChange={(event) => setSelected((current) => event.target.checked ? [...current, item.id] : current.filter((id) => id !== item.id))} />
                                    <span>
                                        {item.name} · {item.lead_id}
                                        {!generate && <span className="block text-gray-600">Needs approval</span>}
                                    </span>
                                </label>
                            ) : (
                                <div key={item.id} className="p-3 text-sm">
                                    <p>{item.name} · {item.lead_id}</p>
                                    <p className="text-gray-600">{item.approved
                                        ? item.assessment_available ? "Approved · Can fill out assessment" : "Approved · Assessment unavailable"
                                        : "Not approved · Ineligible for this login"}</p>
                                </div>
                            ))}
                        </fieldset>
                    </> : <p className="mt-3 text-sm text-gray-700">{generate ? "No eligible family cases share this email." : "No other cases share this email."}</p>}
                    {generate && !review.blocked && <p className="mt-3 text-sm text-gray-700">Generating credentials sends the login details to the email above.</p>}
                </>}
                <div className="mt-5 flex justify-end gap-3">
                    <button type="button" disabled={saving} onClick={onClose} className="px-3 py-2 text-sm">Cancel</button>
                    <button type="button" disabled={saving || !review || review.blocked || (recovery && !confirmRelease) || (!generate && !selected.length)} onClick={submit}
                        className="rounded-lg bg-gray-900 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">
                        {generate ? "Generate credentials" : "Approve family assessments"}
                    </button>
                </div>
            </section>
        </div>
    );
}

function RowMenu({ items = [], label }) {
    const [open, setOpen] = useState(false);
    const [coords, setCoords] = useState({ top: 0, left: 0, openUp: false });
    const triggerRef = useRef(null);
    const menuRef = useRef(null);
    const MENU_W = 220;

    useEffect(() => {
        if (!open || !triggerRef.current) return;
        const place = () => {
            const r = triggerRef.current.getBoundingClientRect();
            const menuH = Math.min(360, items.length * 38 + 16);
            const spaceBelow = window.innerHeight - r.bottom;
            const openUp = spaceBelow < menuH + 12 && r.top > spaceBelow;
            setCoords({
                top:  openUp ? r.top - 6 : r.bottom + 6,
                left: Math.min(r.right - MENU_W, window.innerWidth - MENU_W - 8),
                openUp,
            });
        };
        place();
        const onScroll = () => place();
        window.addEventListener('scroll', onScroll, true);
        window.addEventListener('resize', onScroll);
        return () => {
            window.removeEventListener('scroll', onScroll, true);
            window.removeEventListener('resize', onScroll);
        };
    }, [open]);

    useEffect(() => {
        if (!open) return;
        const onDocClick = (e) => {
            if (menuRef.current?.contains(e.target) || triggerRef.current?.contains(e.target)) return;
            setOpen(false);
        };
        const onKey = (e) => { if (e.key === 'Escape') setOpen(false); };
        document.addEventListener('mousedown', onDocClick);
        document.addEventListener('keydown', onKey);
        return () => {
            document.removeEventListener('mousedown', onDocClick);
            document.removeEventListener('keydown', onKey);
        };
    }, [open]);

    const handleClick = (item) => {
        setOpen(false);
        item.onClick?.();
    };

    if (items.length === 0) return null;

    return (
        <>
            <button
                ref={triggerRef}
                type="button"
                onClick={() => setOpen(!open)}
                title="More actions"
                aria-label={label || "Actions"}
                className={`inline-flex items-center justify-center w-8 h-8 rounded-md transition-colors ${open ? 'bg-gray-100 text-gray-900' : 'text-gray-500 hover:text-gray-900 hover:bg-gray-100'}`}
            >
                <MoreHorizontal size={16} />
            </button>

            {open && typeof document !== 'undefined' && createPortal(
                <div
                    ref={menuRef}
                    role="menu"
                    style={{
                        position: 'fixed',
                        top:    coords.openUp ? 'auto' : coords.top,
                        bottom: coords.openUp ? (window.innerHeight - coords.top) : 'auto',
                        left:   Math.max(8, coords.left),
                        width:  MENU_W,
                        maxHeight: 360,
                        overflowY: 'auto',
                    }}
                    className="z-[60] bg-white rounded-xl shadow-2xl border border-gray-100 py-1.5"
                >
                    {items.map((it, idx) => {
                        const Icon = it.icon;
                        // Destructive items sit at the bottom, separated by a divider.
                        const showDivider = it.danger && items[idx - 1] && ! items[idx - 1].danger;
                        const itemTone = it.danger
                            ? 'text-red-700 hover:bg-red-50'
                            : 'text-gray-700 hover:bg-gray-50';
                        const iconTone = it.danger ? 'text-red-400' : 'text-gray-400';
                        const inner = (
                            <span className={`flex items-center gap-2.5 px-3 py-2 text-xs cursor-pointer ${itemTone}`}>
                                {Icon && <Icon size={13} className={iconTone} />}
                                {it.label}
                            </span>
                        );
                        return (
                            <Fragment key={it.key}>
                                {showDivider && <div className="my-1 border-t border-gray-100" />}
                                {it.href ? (
                                    <Link href={it.href} onClick={() => setOpen(false)} className="block">
                                        {inner}
                                    </Link>
                                ) : (
                                    <button
                                        type="button"
                                        onClick={() => handleClick(it)}
                                        className="w-full text-left block"
                                    >
                                        {inner}
                                    </button>
                                )}
                            </Fragment>
                        );
                    })}
                </div>,
                document.body
            )}
        </>
    );
}

// ── Credentials reveal modal ─────────────────────────────────────────────
// Shows email + plain password ONCE. The password isn't stored in
// recoverable form — closing the modal means it's gone forever.

export function CredentialsModal({ credentials, onClose }) {
    const [showPassword, setShowPassword] = useState(false);
    const [copied, setCopied] = useState(null);

    const copy = (key, text) => {
        navigator.clipboard?.writeText(text).then(() => {
            setCopied(key);
            setTimeout(() => setCopied(null), 2000);
        });
    };

    const copyBoth = () => {
        const txt = `EP Portal\nLogin URL: ${credentials.login_url || `${window.location.origin}/login`}\nEmail: ${credentials.email}\nPassword: ${credentials.password}`;
        copy("both", txt);
    };

    return (
        <div role="dialog" aria-modal="true" aria-label="Account credentials" className="fixed inset-0 bg-black/70 backdrop-blur-sm z-[60] flex items-end sm:items-center justify-center p-0 sm:p-6">
            <div className="bg-white sm:rounded-2xl rounded-t-2xl w-full max-w-lg shadow-2xl">
                {/* Header */}
                <div className="p-6 border-b border-gray-100 flex items-start justify-between">
                    <div className="flex items-start gap-3">
                        <div className="w-10 h-10 rounded-xl bg-gray-900 text-white flex items-center justify-center flex-shrink-0">
                            <KeyRound size={18} />
                        </div>
                        <div>
                            <h3 className="text-lg font-bold text-gray-900">Account credentials</h3>
                            <p className="text-xs text-gray-500 mt-1">
                                Login details for <strong>{credentials.name}</strong> ({credentials.lead_id}).
                            </p>
                        </div>
                    </div>
                    <button type="button" onClick={onClose} className="w-8 h-8 rounded-full hover:bg-gray-100 flex items-center justify-center">
                        <X size={16} />
                    </button>
                </div>

                {/* One-shot warning */}
                <div className="mx-6 mt-5 bg-amber-50 border border-amber-200 rounded-xl p-4 flex items-start gap-3">
                    <AlertTriangle size={16} className="text-amber-500 flex-shrink-0 mt-0.5" />
                    <p className="text-xs text-amber-900 leading-relaxed">
                        <strong>Copy now.</strong> The password is hashed in the database and cannot be retrieved after you close this dialog. If lost, use <strong>Reset</strong> to generate a new one.
                    </p>
                </div>

                {/* Email row */}
                <div className="p-6 pb-3">
                    <label className="block text-[10px] font-bold uppercase tracking-[0.22em] text-gray-400 mb-2">Email</label>
                    <div className="flex items-center gap-2">
                        <input
                            readOnly
                            value={credentials.email}
                            onClick={(e) => e.target.select()}
                            className="flex-1 text-sm bg-gray-50 border border-gray-200 rounded-lg px-3.5 py-3 font-medium text-gray-900 cursor-pointer"
                        />
                        <button
                            type="button"
                            onClick={() => copy("email", credentials.email)}
                            className="inline-flex items-center gap-1.5 px-4 py-3 bg-gray-900 text-white rounded-lg text-xs font-bold hover:bg-gray-800 transition-colors"
                        >
                            {copied === "email" ? <Check size={13} /> : <Copy size={13} />}
                            {copied === "email" ? "Copied" : "Copy"}
                        </button>
                    </div>
                </div>

                {/* Password row */}
                <div className="px-6 pb-6">
                    <label className="block text-[10px] font-bold uppercase tracking-[0.22em] text-gray-400 mb-2">Password</label>
                    <div className="flex items-center gap-2">
                        <input
                            readOnly
                            type={showPassword ? "text" : "password"}
                            aria-label="Generated passphrase"
                            value={credentials.password}
                            onClick={(e) => e.target.select()}
                            className="flex-1 text-sm bg-gray-50 border border-gray-200 rounded-lg px-3.5 py-3 font-mono font-semibold tracking-wider text-gray-900 cursor-pointer"
                        />
                        <button
                            type="button"
                            onClick={() => setShowPassword(!showPassword)}
                            className="inline-flex items-center justify-center w-11 h-11 bg-white border border-gray-200 text-gray-600 rounded-lg hover:bg-gray-50 transition-colors"
                            title={showPassword ? "Hide" : "Show"}
                        >
                            {showPassword ? <EyeOff size={14} /> : <Eye size={14} />}
                        </button>
                        <button
                            type="button"
                            onClick={() => copy("password", credentials.password)}
                            className="inline-flex items-center gap-1.5 px-4 py-3 bg-gray-900 text-white rounded-lg text-xs font-bold hover:bg-gray-800 transition-colors"
                        >
                            {copied === "password" ? <Check size={13} /> : <Copy size={13} />}
                            {copied === "password" ? "Copied" : "Copy"}
                        </button>
                    </div>
                </div>

                {/* Footer */}
                <div className="px-6 pb-6 flex items-center gap-2">
                    <button
                        type="button"
                        onClick={copyBoth}
                        className="flex-1 inline-flex items-center justify-center gap-2 px-5 py-3 bg-emerald-500 text-white rounded-xl text-sm font-bold hover:bg-emerald-600 transition-colors"
                    >
                        {copied === "both" ? <Check size={14} /> : <Copy size={14} />}
                        {copied === "both" ? "Copied login URL + credentials" : "Copy URL + email + password"}
                    </button>
                    <button
                        type="button"
                        onClick={onClose}
                        className="px-5 py-3 bg-white border border-gray-200 text-gray-600 rounded-xl text-sm font-semibold hover:bg-gray-50 transition-colors"
                    >
                        Done
                    </button>
                </div>
            </div>
        </div>
    );
}

// Small pill showing which pipeline the person belongs to.
const TYPE_BADGE = {
    student: { label: "Student", cls: "bg-indigo-50 text-indigo-700 border-indigo-200" },
    case:    { label: "Case",    cls: "bg-violet-50 text-violet-700 border-violet-200" },
    lead:    { label: "Lead",    cls: "bg-gray-50 text-gray-500 border-gray-200" },
};

function TypeBadge({ type }) {
    const t = TYPE_BADGE[type] || TYPE_BADGE.lead;
    return (
        <span className={`inline-flex px-1.5 py-0.5 rounded text-[10px] font-bold uppercase tracking-wide border ${t.cls}`}>
            {t.label}
        </span>
    );
}

function StatCard({ label, value, icon }) {
    return (
        <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-5">
            <div className="text-[10px] font-bold uppercase tracking-[0.22em] text-gray-400 mb-2 flex items-center gap-1.5">
                {icon} {label}
            </div>
            <div className="text-2xl font-medium text-gray-900 tracking-tight tabular-nums">{value}</div>
        </div>
    );
}
