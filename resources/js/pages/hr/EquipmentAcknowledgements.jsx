import { useForm } from "@inertiajs/react";
import { useRef, useState } from "react";
import { hrPath } from "@/lib/hrPath";
import { Errors } from "./Dtr";

export const acknowledgementLabels = {
    pending: "Awaiting signature",
    issue_raised: "Concern reported",
    signed: "Signed",
    cancelled: "Closed on return",
    draft: "Draft",
    cancelled_draft: "Cancelled draft",
};

function SignaturePad({ canvas, onChange }) {
    const pointer = useRef(null);
    const [marked, setMarked] = useState(false);
    const point = (event) => {
        const bounds = canvas.current.getBoundingClientRect();
        return [
            (event.clientX - bounds.left) * canvas.current.width / bounds.width,
            (event.clientY - bounds.top) * canvas.current.height / bounds.height,
        ];
    };
    const finish = (event) => {
        if (pointer.current !== event.pointerId) return;
        pointer.current = null;
        setMarked(true);
        onChange(canvas.current.toDataURL("image/png"));
    };
    return <>
        <canvas
            ref={canvas}
            width={720}
            height={220}
            aria-label="Draw your signature"
            style={{ width: "100%", maxWidth: 540, background: "white", border: "1px solid #a4b2bc", borderRadius: 8, touchAction: "none" }}
            onPointerDown={(event) => {
                if (pointer.current !== null || event.button !== 0) return;
                pointer.current = event.pointerId;
                canvas.current.setPointerCapture(event.pointerId);
                const context = canvas.current.getContext("2d");
                const [x, y] = point(event);
                context.strokeStyle = "#162631";
                context.lineWidth = 4;
                context.lineCap = "round";
                context.beginPath();
                context.moveTo(x, y);
                context.lineTo(x + 0.1, y);
                context.stroke();
            }}
            onPointerMove={(event) => {
                if (pointer.current !== event.pointerId) return;
                const context = canvas.current.getContext("2d");
                context.lineTo(...point(event));
                context.stroke();
            }}
            onPointerUp={finish}
            onPointerCancel={finish}
            onLostPointerCapture={finish}
        />
        <div><button type="button" className="hr-button-secondary" disabled={!marked} onClick={() => {
            canvas.current.getContext("2d").clearRect(0, 0, canvas.current.width, canvas.current.height);
            setMarked(false);
            onChange("");
        }}>Clear signature</button></div>
    </>;
}

function Sign({ record }) {
    const form = useForm({ revision: record.revision, method: "typed", name: "", drawing: "", consent: false });
    const canvas = useRef(null);
    const choose = (method) => form.setData({ ...form.data, method, drawing: "" });
    return <form className="hr-form" onSubmit={(event) => {
        event.preventDefault();
        form.post(hrPath(`/equipment/issuances/${record.id}/sign`), { preserveScroll: true });
    }}>
        <Errors errors={form.errors} />
        <fieldset disabled={form.processing}>
            <legend>Signature method</legend>
            <label style={{ display: "flex", alignItems: "center", gap: 8 }}>
                <input style={{ width: "auto" }} type="radio" name={`signature-${record.id}`} checked={form.data.method === "typed"} onChange={() => choose("typed")} />
                Type my full legal name
            </label>
            <label style={{ display: "flex", alignItems: "center", gap: 8 }}>
                <input style={{ width: "auto" }} type="radio" name={`signature-${record.id}`} checked={form.data.method === "drawn"} onChange={() => choose("drawn")} />
                Draw my signature
            </label>
        </fieldset>
        {form.data.method === "typed"
            ? <label>Full legal name<input autoComplete="name" required maxLength={255} value={form.data.name} onChange={(event) => form.setData("name", event.target.value)} /></label>
            : <SignaturePad canvas={canvas} onChange={(drawing) => form.setData("drawing", drawing)} />}
        <label style={{ display: "flex", alignItems: "baseline", gap: 8 }}>
            <input style={{ width: "auto" }} type="checkbox" required checked={form.data.consent} onChange={(event) => form.setData("consent", event.target.checked)} />
            <span>{record.consent}</span>
        </label>
        <div><button className="hr-button" disabled={form.processing || (form.data.method === "drawn" && !form.data.drawing)}>Sign acknowledgement</button></div>
    </form>;
}

function ReviewAction({ record, action }) {
    const form = useForm({
        revision: record.revision, reason: "", condition: record.snapshot.condition ?? "",
        accessories: record.snapshot.details.accessories ?? "",
    });
    const labels = {
        concern: "Report a concern",
        reopen: "Correct details and reopen",
        remind: "Send reminder",
        publish: "Issue and request signature",
        cancel: "Cancel draft",
    };
    const submit = (event) => {
        event.preventDefault();
        form.post(hrPath(`/equipment/issuances/${record.id}/${action}`), { preserveScroll: true });
    };
    if (["remind", "publish", "cancel"].includes(action)) {
        return <form onSubmit={submit} style={{ marginBlock: 4 }}>
            <button className="hr-button-secondary" disabled={form.processing}>{labels[action]}</button>
        </form>;
    }
    return <details>
        <summary>{labels[action]}</summary>
        <form className="hr-form" onSubmit={submit}>
            <Errors errors={form.errors} />
            {action === "concern"
                ? <label>Describe the issue<textarea required maxLength={2000} value={form.data.reason} onChange={(event) => form.setData("reason", event.target.value)} /></label>
                : <>
                    <label>Condition at issue<textarea required maxLength={2000} value={form.data.condition} onChange={(event) => form.setData("condition", event.target.value)} /></label>
                    <label>Accessories<textarea maxLength={2000} value={form.data.accessories} onChange={(event) => form.setData("accessories", event.target.value)} /></label>
                </>}
            <div><button className="hr-button-secondary" disabled={form.processing}>{labels[action]}</button></div>
        </form>
    </details>;
}

export default function EquipmentAcknowledgements({ issuances, manage }) {
    if (!issuances.length) return null;
    return <section className="hr-panel">
        <h2>Equipment acknowledgements</h2>
        {issuances.map((record) => {
            const asset = record.snapshot;
            return <details key={`${record.id}:${record.revision}:${record.status}`} className="hr-panel">
                <summary>
                    <strong>{asset.asset_tag} · {asset.description}</strong>
                    {manage && <> · {asset.employee}</>} · {acknowledgementLabels[record.status]}
                </summary>
                <dl style={{ display: "grid", gridTemplateColumns: "minmax(100px, 1fr) 3fr", gap: "4px 12px" }}>
                    {Object.entries({
                        Employee: asset.employee, "Employee ID": asset.employee_number, Department: asset.department,
                        Position: asset.position, "Issue date": asset.date_issued, "Issued by": asset.issuer, Category: asset.category,
                        "Serial number": asset.serial_number, "Condition at issue": asset.condition || "Unspecified",
                        Accessories: asset.details.accessories || "Unspecified", ...record.detail_values,
                    }).filter(([, value]) => value).map(([label, value]) => (
                        <div key={label} style={{ display: "contents" }}><dt>{label}</dt><dd style={{ margin: 0, whiteSpace: "pre-wrap" }}>{value}</dd></div>
                    ))}
                </dl>
                {record.files?.length > 0 && <ul>
                    {record.files.map((file) => <li key={file.id}>
                        <a className="hr-text-link" href={hrPath(`/equipment/issuances/${record.id}/files/${file.id}`)}>{file.original_filename}</a>
                    </li>)}
                </ul>}
                {record.status === "draft" && manage && <>
                    <ReviewAction record={record} action="publish" />
                    <ReviewAction record={record} action="cancel" />
                </>}
                {record.status === "pending" && <p>{record.declaration}</p>}
                {record.status === "pending" && record.can_sign && <><Sign record={record} /><ReviewAction record={record} action="concern" /></>}
                {record.status === "pending" && manage && <ReviewAction record={record} action="remind" />}
                {record.status === "issue_raised" && <>
                    <p style={{ whiteSpace: "pre-wrap" }}>{record.concern}</p>
                    {manage && <ReviewAction record={record} action="reopen" />}
                </>}
                {record.status === "signed" && <>
                    <p>Signed {new Date(record.signed_at).toLocaleString()} · {record.signature_method === "drawn" ? "Drawn signature" : "Typed full legal name"}</p>
                    <a className="hr-button-secondary" href={hrPath(`/equipment/issuances/${record.id}/pdf`)}>Download signed PDF</a>
                </>}
            </details>;
        })}
    </section>;
}
