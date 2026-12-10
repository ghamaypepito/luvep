import { useEffect, useId, useRef, useState } from "react";
import { ChevronRight, Plus } from "lucide-react";

const primary = "rounded-lg bg-[#35552D] px-4 py-2 text-sm font-semibold text-white disabled:opacity-50";
const secondary = "rounded-lg px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-100";
const field = "block w-full rounded-lg border border-gray-200 px-3 py-2 text-sm";

export default function DtrNotes({ date, notes, remarks, canAdd, onSaved }) {
    const [active, setActive] = useState(null);
    const heading = useId();
    const rows = remarks.trim() ? [...notes, { id: "remarks", title: "Existing remarks", body: remarks }] : notes;

    return <section aria-labelledby={heading} className="space-y-3 border-t border-gray-100 pt-4">
        <div className="flex items-center justify-between gap-3">
            <h3 id={heading} className="font-bold text-gray-900">Notes</h3>
            {canAdd && <button type="button" className={`${primary} inline-flex items-center gap-1.5`}
                onClick={() => setActive({ requestId: window.crypto.randomUUID() })}>
                <Plus size={15} /> Add note
            </button>}
        </div>
        {rows.length ? <ul className="space-y-2">
            {rows.map(note => <li key={note.id}>
                <button type="button" aria-label={note.title} onClick={() => setActive(note)}
                    className="flex w-full items-center gap-3 rounded-xl border border-gray-200 px-4 py-3 text-left hover:bg-gray-50">
                    <span className="min-w-0 flex-1">
                        <strong className="block break-words text-sm text-gray-900">{note.title}</strong>
                        <span className="block truncate text-sm text-gray-600">{note.body.replace(/\s+/g, " ")}</span>
                    </span>
                    <ChevronRight size={16} className="shrink-0 text-gray-500" />
                </button>
            </li>)}
        </ul> : <p className="text-sm text-gray-500">No notes for this day.</p>}
        {active && <NoteDialog key={active.id ?? active.requestId} note={active} date={date} onClose={() => setActive(null)}
            onSaved={note => { onSaved(note); setActive(null); }} />}
    </section>;
}

function NoteDialog({ note, date, onClose, onSaved }) {
    const dialog = useRef(null);
    const heading = useId();
    const [title, setTitle] = useState("");
    const [body, setBody] = useState("");
    const [saving, setSaving] = useState(false);
    const [errors, setErrors] = useState(null);
    const adding = Boolean(note.requestId);

    useEffect(() => {
        const element = dialog.current;
        const previous = document.activeElement;
        element.showModal();
        return () => {
            element.close();
            if (previous?.isConnected) previous.focus();
        };
    }, []);

    async function save(event) {
        event.preventDefault();
        if (saving) return;
        setSaving(true);
        setErrors(null);
        try {
            const { data } = await window.axios.post("/portal/accommodation/dtr/notes", {
                title, body, work_date: date, request_id: note.requestId,
            });
            onSaved(data);
        } catch (error) {
            setErrors(error.response?.data?.errors
                ? Object.values(error.response.data.errors).flat().join(" ")
                : "The note could not be saved. Reload if the work date has changed, or try again.");
        } finally {
            setSaving(false);
        }
    }

    return <dialog ref={dialog} aria-labelledby={heading} onCancel={event => { event.preventDefault(); if (!saving) onClose(); }}
        className="m-auto max-h-[85vh] w-[calc(100%-2rem)] max-w-xl overflow-y-auto rounded-2xl bg-white p-5 text-gray-900 shadow-xl backdrop:bg-black/40 sm:p-7">
        <h3 id={heading} className="break-words text-xl font-bold">{adding ? "Add note" : note.title}</h3>
        <time dateTime={date} className="mt-1 block text-sm text-gray-500">{date}</time>
        {adding ? <form onSubmit={save} className="mt-5 space-y-4">
            <label className="block space-y-1 text-sm font-semibold">
                <span>Title</span>
                <input autoFocus className={field} required maxLength={150} value={title} onChange={event => setTitle(event.target.value)} />
            </label>
            <label className="block space-y-1 text-sm font-semibold">
                <span>Note</span>
                <textarea className={field} required rows={7} maxLength={12000} value={body} onChange={event => setBody(event.target.value)} />
            </label>
            {errors && <p role="alert" className="text-sm text-rose-700">{errors}</p>}
            <div className="flex justify-end gap-2">
                <button type="button" disabled={saving} className={secondary} onClick={onClose}>Cancel</button>
                <button type="submit" disabled={saving || !title.trim() || !body.trim()} className={primary}>{saving ? "Saving…" : "Save note"}</button>
            </div>
        </form> : <>
            <p className="my-5 whitespace-pre-wrap break-words text-sm leading-relaxed">{note.body}</p>
            <div className="flex justify-end"><button autoFocus type="button" className={primary} onClick={onClose}>Close</button></div>
        </>}
    </dialog>;
}
