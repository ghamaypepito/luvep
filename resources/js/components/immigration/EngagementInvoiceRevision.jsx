import React, { useEffect, useRef, useState } from "react";
import { router } from "@inertiajs/react";
import axios from "axios";
import { toast } from "sonner";
import EngagementEmailReview from "./EngagementEmailReview";
import PdfDocumentPreview from "./PdfDocumentPreview";

function errorMessage(failure) {
    return Object.values(failure.response?.data?.errors ?? {}).flat().join(" ")
        || failure.response?.data?.message || "The request failed. Try again.";
}

export default function EngagementInvoiceRevision({ engagement, onClose }) {
    const root = "/admin/leads/" + engagement.case_id + "/engagement";
    const revisionUrl = root + "/invoices/" + engagement.revisable_invoice_id + "/revision";
    const dialog = useRef(null);
    const [source, setSource] = useState(null);
    const [items, setItems] = useState([]);
    const [prepared, setPrepared] = useState(null);
    const [review, setReview] = useState(null);
    const [dirty, setDirty] = useState(false);
    const [busy, setBusy] = useState("load");
    const [error, setError] = useState("");

    useEffect(() => {
        const element = dialog.current;
        const controller = new AbortController();
        element.showModal();
        axios.get(revisionUrl, { signal: controller.signal }).then(({ data }) => {
            setSource(data);
            setItems(data.items);
        }).catch((failure) => {
            if (!controller.signal.aborted) setError(errorMessage(failure));
        }).finally(() => {
            if (!controller.signal.aborted) setBusy(null);
        });
        return () => { controller.abort(); element.close(); };
    }, [revisionUrl]);

    const post = async (action, url, data, success) => {
        if (busy) return;
        setBusy(action);
        setError("");
        try {
            const result = await axios.post(url, data);
            success(result.data);
        } catch (failure) {
            setError(errorMessage(failure));
        } finally {
            setBusy(null);
        }
    };
    const updateItem = (index, field, value) => {
        setItems((previous) => previous.map((item, row) => row === index ? { ...item, [field]: value } : item));
        setPrepared(null);
        setDirty(true);
    };
    const preview = prepared?.documents[0]?.preview_url || (!dirty && source?.preview_url);
    const canReview = !dirty && !!source?.pack_id && !!engagement.email;
    const field = "w-full rounded-md border border-gray-300 px-2 py-1.5 text-sm";
    const button = "rounded-md border border-gray-300 px-3 py-2 text-sm font-semibold disabled:opacity-50";

    return <>
        <dialog ref={dialog} aria-label="Revise invoice" className="m-auto w-[min(1150px,96vw)] max-h-[92dvh] max-w-none rounded-xl p-0 backdrop:bg-black/50"
            onCancel={(event) => { event.preventDefault(); if (!busy) onClose(); }}>
            <header className="flex items-center justify-between border-b px-5 py-4">
                <div><h2 className="text-lg font-bold">Revise invoice {source?.number}</h2><p className="text-sm text-gray-600">{engagement.case_name}</p></div>
                <button type="button" className={button} onClick={onClose} disabled={!!busy && busy !== "load"}>Close</button>
            </header>
            {source && <div className="grid gap-5 p-5 lg:grid-cols-2">
                <section className="min-w-0 space-y-3">
                    <a href={source.original_url} target="_blank" rel="noreferrer" className="text-sm font-semibold text-teal-800 underline">View sent invoice</a>
                    {source.rebuilt && <p className="text-sm text-amber-800">These lines were restored from the saved engagement settings. Compare them with the sent PDF before revising.</p>}
                    <p className="text-sm text-gray-600">Edit the invoice amounts in {source.currency}. Verify &amp; Email sends the revised invoice only.</p>
                    {items.map((item, index) => <fieldset key={index} disabled={!!busy} className="space-y-2 rounded-lg border p-3">
                        <legend className="px-1 text-xs font-semibold text-gray-600">Line {index + 1}</legend>
                        <label className="block text-xs font-semibold">Description<textarea className={field} rows={2} value={item.description}
                            onChange={(event) => updateItem(index, "description", event.target.value)} /></label>
                        <div className="grid grid-cols-2 gap-2">
                            <label className="text-xs font-semibold">Quantity<input className={field} type="number" min="0.01" step="0.01" value={item.quantity}
                                onChange={(event) => updateItem(index, "quantity", event.target.value)} /></label>
                            <label className="text-xs font-semibold">Unit price<input className={field} type="number" step="0.01" value={item.unit_price}
                                onChange={(event) => updateItem(index, "unit_price", event.target.value)} /></label>
                        </div>
                        <label className="flex items-center gap-2 text-xs"><input type="checkbox" checked={!!item.includes_gst}
                            onChange={(event) => updateItem(index, "includes_gst", event.target.checked)} /> Amount already includes GST</label>
                    </fieldset>)}
                </section>
                <section className="min-w-0">
                    <h3 className="mb-2 text-sm font-semibold">{!prepared && preview ? "Saved draft " + source.number_draft : "Invoice preview"}</h3>
                    {prepared && <p className="mb-2 text-sm font-semibold">{source.currency} {Number(prepared.total).toLocaleString("en-NZ", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</p>}
                    {preview ? <PdfDocumentPreview title="Revised invoice preview" url={preview} className="h-[60dvh] w-full rounded-lg border" />
                        : <p className="rounded-lg border p-4 text-sm text-gray-600">Generate the revised invoice to preview the PDF.</p>}
                </section>
            </div>}
            <footer className="sticky bottom-0 flex flex-wrap items-center justify-end gap-2 border-t bg-white p-4">
                {error && !review && <p role="alert" className="w-full text-sm text-red-700">{error}</p>}
                {busy === "load" && <p role="status" className="mr-auto text-sm">Loading sent invoice…</p>}
                {source && <>
                    {canReview && <p className="mr-auto text-sm text-gray-600">Draft saved. Ready to review the email.</p>}
                    <button type="button" className={button} disabled={!!busy} onClick={() => post("prepare", revisionUrl,
                        { draft_id: source.draft_id, items }, (data) => { setPrepared(data); setDirty(true); })}>Generate invoice</button>
                    <button type="button" className={button} disabled={!!busy || !prepared || !dirty} onClick={() => post("save", root + "/save",
                        { token: prepared.token }, (data) => {
                            setSource((previous) => ({ ...previous, draft_id: data.draft_id, pack_id: data.pack_id, preview_url: data.documents[0]?.preview_url }));
                            setDirty(false);
                            toast.success("Revised invoice saved as a draft.");
                        })}>Save as Draft</button>
                    <button type="button" className={button + " bg-gray-900 text-white"} disabled={!!busy || !canReview}
                        onClick={() => post("review", root + "/review", { pack_id: source.pack_id }, setReview)}>Verify &amp; Email</button>
                </>}
            </footer>
        </dialog>
        {review && <EngagementEmailReview review={review} busy={busy === "send"} error={error}
            onClose={() => { setReview(null); setError(""); }}
            onSend={(token) => post("send", root + "/send-reviewed", { token }, (data) => {
                toast.success(data.message);
                onClose();
                router.reload({ only: ["generated"] });
            })} />}
    </>;
}
