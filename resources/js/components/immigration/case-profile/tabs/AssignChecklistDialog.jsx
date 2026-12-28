import { useEffect, useRef, useState } from "react";
import { createPortal } from "react-dom";
import { router } from "@inertiajs/react";
import { immBase } from "@/lib/caseRoutes";

export default function AssignChecklistDialog({ doc, leadId, items, onClose }) {
    const dialog = useRef(null);
    const [key, setKey] = useState("");
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState("");

    useEffect(() => {
        const opener = document.activeElement;
        const modal = dialog.current;
        modal.showModal();
        return () => { modal.close(); opener?.focus(); };
    }, []);

    const save = (event) => {
        event.preventDefault();
        if (!key || busy) return;
        setBusy(true);
        setError("");
        router.patch(`${immBase()}/cases/${leadId}/documents/${doc.id}/checklist`, { checklist_key: key }, {
            preserveScroll: true,
            only: ["documents", "checklist", "checklistGrouped", "checklistProgress", "unstructuredDocuments", "activity", "flash"],
            onSuccess: onClose,
            onError: errors => setError(Object.values(errors).flat().join(" ") || "Could not assign this document."),
            onFinish: () => setBusy(false),
        });
    };

    return createPortal(
        <dialog ref={dialog} aria-labelledby="assign-checklist-title"
            className="m-auto w-[calc(100%-2rem)] max-w-lg rounded-xl bg-white p-5 shadow-xl backdrop:bg-black/40"
            onCancel={event => { event.preventDefault(); if (!busy) onClose(); }}>
            <form onSubmit={save}>
                <h3 id="assign-checklist-title" className="text-base font-semibold">Assign to checklist</h3>
                <p className="mt-3 break-words text-sm text-gray-700">{doc.original_name}</p>
                <p className="mt-2 text-sm text-gray-600">Confirm the file belongs to this applicant. It keeps its verdict and follows the selected checklist item’s visibility.</p>
                <label className="mt-4 block text-sm font-medium">
                    Checklist item
                    <select required value={key} onChange={event => setKey(event.target.value)}
                        disabled={busy} className="mt-1 block w-full rounded-lg border border-gray-300 p-2 text-sm">
                        <option value="">Choose a checklist item</option>
                        {items.map(item => <option key={item.key} value={item.key}>{item.category} · {item.label}</option>)}
                    </select>
                </label>
                {error && <p role="alert" className="mt-3 text-sm text-red-700">{error}</p>}
                <div className="mt-5 flex justify-end gap-2">
                    <button type="button" disabled={busy} onClick={onClose} className="rounded-lg border px-3 py-2 text-sm">Cancel</button>
                    <button type="submit" disabled={!key || busy} className="rounded-lg bg-gray-900 px-3 py-2 text-sm text-white disabled:opacity-50">
                        {busy ? "Assigning…" : "Assign document"}
                    </button>
                </div>
            </form>
        </dialog>, document.body,
    );
}
