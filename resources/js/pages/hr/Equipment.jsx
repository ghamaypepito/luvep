import { hrPath } from "@/lib/hrPath";
import { Head, Link, useForm } from "@inertiajs/react";
import { useState } from "react";
import { Errors } from "./Dtr";
import EquipmentAcknowledgements, { acknowledgementLabels } from "./EquipmentAcknowledgements";

const categories = ["Laptop", "Headset", "Monitor", "Mobile", "Other"];
const statuses = {
    available: "Available", issued: "Issued", pending_return: "Pending return", returned: "Returned",
    maintenance: "Under maintenance", retired: "Retired", reserved: "Reserved in draft",
};
const assetFields = { asset_tag: "", description: "", category: "", serial_number: "", condition: "", details: {
    make: "", model: "", accessories: "", notes: "", expected_return: "",
} };
const yesNo = ["Yes", "No"];
const specificationFields = {
    Laptop: [["processor", "Processor"], ["ram", "RAM"], ["storage", "Storage capacity"], ["operating_system", "Operating system"], ["charger", "Charger included", yesNo], ["bag", "Laptop bag included", yesNo]],
    Headset: [["connection", "Connection type", ["Wired", "Wireless", "Bluetooth"]]],
    Monitor: [["screen_size", "Screen size"], ["resolution", "Resolution"], ["power_cable", "Power cable included", yesNo], ["display_cable", "Display cable included", yesNo]],
    Mobile: [["imei", "IMEI number"], ["mobile_number", "Assigned mobile / SIM number"], ["storage", "Storage capacity"], ["charger", "Charger included", yesNo], ["sim_card", "SIM card included", yesNo]],
};

function AssetForm({ register = false, manage = false, employees = [], items = [], edit = null }) {
    const inventoryOnly = register || !!edit;
    const form = useForm(edit ? {
        ...assetFields, version: edit.version, asset_tag: edit.asset_tag, description: edit.description,
        category: edit.category ?? "", serial_number: edit.serial_number ?? "", condition: edit.condition ?? "",
        details: { ...assetFields.details, ...edit.details },
    } : register ? assetFields : { ...assetFields, employee_id: "", issued_at: "", attachments: [] });
    const detail = (key, value) => form.setData("details", { ...form.data.details, [key]: value });
    const available = items.filter((item) => item.source !== "self_reported" && ["available", "returned"].includes(item.status));
    const chooseAsset = (id) => {
        const asset = available.find((item) => String(item.id) === id);
        form.setData(asset ? {
            ...form.data, asset_tag: asset.asset_tag, description: asset.description,
            category: asset.category ?? "", serial_number: asset.serial_number ?? "",
            condition: asset.condition ?? "", details: { ...assetFields.details, ...asset.details },
        } : { ...form.data, ...assetFields });
    };
    return <details className="hr-panel">
        <summary><strong>{edit ? "Edit asset" : register ? "Add asset to register" : "Issue equipment"}</strong></summary>
        <form className="hr-form" onSubmit={(event) => {
            event.preventDefault();
            if (manage && !inventoryOnly) {
                const draft = event.nativeEvent.submitter?.value === "draft";
                form.transform((data) => ({ ...data, draft }));
            }
            if (edit) {
                form.patch(hrPath(`/equipment/${edit.id}`), { preserveScroll: true });
            } else {
                form.post(hrPath(register ? "/equipment/register" : "/equipment"), {
                    preserveScroll: true, onSuccess: () => form.reset(),
                });
            }
        }}>
            <Errors errors={form.errors} />
            {!inventoryOnly && <>
                <label>Employee<select required value={form.data.employee_id} onChange={(event) => form.setData("employee_id", event.target.value)}>
                    <option value="">Choose employee</option>
                    {employees.map((employee) => <option key={employee.id} value={employee.id}>{employee.name}</option>)}
                </select></label>
                {available.length > 0 && <label>Choose an available asset<select value={available.find((item) => item.asset_tag === form.data.asset_tag)?.id ?? ""} onChange={(event) => chooseAsset(event.target.value)}>
                    <option value="">Enter asset details manually</option>
                    {available.map((item) => <option key={item.id} value={item.id}>{item.asset_tag} · {item.description}</option>)}
                </select></label>}
                <label>Issue date<input type="date" value={form.data.issued_at} onChange={(event) => form.setData("issued_at", event.target.value)} /></label>
            </>}
            <label>Asset tag<input required readOnly={!!edit} maxLength={80} value={form.data.asset_tag} onChange={(event) => form.setData("asset_tag", event.target.value)} /></label>
            <label>Description<input required maxLength={500} value={form.data.description} onChange={(event) => form.setData("description", event.target.value)} /></label>
            <label>Category<select value={form.data.category} onChange={(event) => {
                const category = event.target.value;
                const known = new Set(Object.values(specificationFields).flat().map(([key]) => key));
                const valid = new Set((specificationFields[category] ?? []).map(([key]) => key));
                const details = Object.fromEntries(Object.entries(form.data.details).filter(([key]) => !known.has(key) || valid.has(key)));
                form.setData({ ...form.data, category, details });
            }}>
                <option value="">Select category</option>
                {categories.map((value) => <option key={value}>{value}</option>)}
            </select></label>
            <label>Make<input maxLength={120} value={form.data.details.make ?? ""} onChange={(event) => detail("make", event.target.value)} /></label>
            <label>Model<input maxLength={120} value={form.data.details.model ?? ""} onChange={(event) => detail("model", event.target.value)} /></label>
            <label>Serial number<input maxLength={100} value={form.data.serial_number} onChange={(event) => form.setData("serial_number", event.target.value)} /></label>
            <label>Date purchased<input type="date" value={form.data.details.purchased_at ?? ""} onChange={(event) => detail("purchased_at", event.target.value)} /></label>
            {(specificationFields[form.data.category] ?? []).map(([key, label, options]) => (
                <label key={key}>{label}{options
                    ? <select value={form.data.details[key] ?? ""} onChange={(event) => detail(key, event.target.value)}>
                        <option value="">Select</option>{options.map((option) => <option key={option}>{option}</option>)}
                    </select>
                    : <input maxLength={["imei", "mobile_number"].includes(key) ? 40 : 120} value={form.data.details[key] ?? ""} onChange={(event) => detail(key, event.target.value)} />}
                </label>
            ))}
            <label>Specifications<textarea maxLength={2000} value={form.data.details.specifications ?? ""} onChange={(event) => detail("specifications", event.target.value)} /></label>
            <label>Condition{!inventoryOnly && " at issue"}<textarea required={!inventoryOnly} maxLength={2000} value={form.data.condition} onChange={(event) => form.setData("condition", event.target.value)} /></label>
            <label>Accessories<textarea maxLength={2000} value={form.data.details.accessories ?? ""} onChange={(event) => detail("accessories", event.target.value)} /></label>
            <label>Notes<textarea maxLength={2000} value={form.data.details.notes ?? ""} onChange={(event) => detail("notes", event.target.value)} /></label>
            {!inventoryOnly && <label>Expected return<input type="date" value={form.data.details.expected_return ?? ""} onChange={(event) => detail("expected_return", event.target.value)} /></label>}
            {!inventoryOnly && <label>Supporting documents or photos (up to 3, 2 MB each)<input type="file" multiple accept=".pdf,.doc,.docx,.png,.jpg,.jpeg" onChange={(event) => form.setData("attachments", Array.from(event.target.files))} /></label>}
            <div style={{ display: "flex", gap: 8 }}>
                <button className="hr-button" disabled={form.processing}>{edit ? "Save asset details" : register ? "Register asset" : "Record assignment"}</button>
                {manage && !inventoryOnly && <button className="hr-button-secondary" value="draft" disabled={form.processing}>Save issuance draft</button>}
            </div>
        </form>
    </details>;
}

function InventoryStatus({ item }) {
    const form = useForm({ version: item.version, status: "" });
    const next = item.status === "issued" ? ["pending_return"] : ["available", "returned", "maintenance"].includes(item.status)
        ? ["available", "maintenance", "retired"].filter((status) => item.status !== status) : [];
    if (!next.length) return null;
    return <form className="hr-form" onSubmit={(event) => {
        event.preventDefault();
        form.post(hrPath(`/equipment/${item.id}/inventory-status`), { preserveScroll: true });
    }}>
        <Errors errors={form.errors} />
        <label>Inventory status<select required value={form.data.status} onChange={(event) => form.setData("status", event.target.value)}>
            <option value="">Select next status</option>
            {next.map((status) => <option key={status} value={status}>{statuses[status]}</option>)}
        </select></label>
        <div><button className="hr-button-secondary" disabled={form.processing}>Update inventory status</button></div>
    </form>;
}

function RegisterSummary({ items }) {
    const assets = items.filter((item) => item.source !== "self_reported");
    const count = (...values) => assets.filter((asset) => values.includes(asset.status)).length;
    const totals = {
        "Total equipment": assets.length,
        "Currently issued": count("issued", "pending_return"),
        "Available equipment": count("available", "returned"),
        "Pending acknowledgement": assets.filter((asset) => ["pending", "issue_raised"].includes(asset.acknowledgement)).length,
        "Pending return": count("pending_return"),
        "Under maintenance": count("maintenance"),
        "Retired": count("retired"),
    };
    return <section className="hr-panel"><h2>Inventory summary</h2><dl className="hr-profile-grid">
        {Object.entries(totals).map(([label, value]) => <div key={label}><dt>{label}</dt><dd><strong>{value}</strong></dd></div>)}
    </dl></section>;
}

function RegisterTable({ items }) {
    const columns = ["Employee", "Employee ID", "Department", "Position", "Category", "Description", "Asset tag", "Serial number",
        "Date issued", "Condition", "Acknowledgement", "Equipment status", "Action"];
    return <div className="hr-table-wrap"><table>
        <thead><tr>{columns.map((label) => <th key={label}>{label}</th>)}</tr></thead>
        <tbody>{items.map((item) => <tr key={item.id}>
            {[
                item.employee_name, item.employee_number, item.department, item.position, item.category, item.description, item.asset_tag, item.serial_number,
                item.issued_at && new Date(item.issued_at).toLocaleDateString(), item.condition, acknowledgementLabels[item.acknowledgement], statuses[item.status],
            ].map((value, index) => <td key={columns[index]}>{value || "—"}</td>)}
            <td><a className="hr-text-link" href={`#asset-${item.id}`}>View asset</a></td>
        </tr>)}</tbody>
    </table></div>;
}
function Return({ item }) {
    const form = useForm({ version: item.version, condition: "" });
    return (
        <form
            className="hr-form"
            onSubmit={(e) => {
                e.preventDefault();
                form.post(hrPath(`/equipment/${item.id}/return`), {
                    preserveScroll: true,
                });
            }}
        >
            <Errors errors={form.errors} />
            <label>
                {item.source === "self_reported" ? "Condition / note" : "Condition at return"}
                <textarea
                    required
                    maxLength={2000}
                    value={form.data.condition}
                    onChange={(e) => form.setData("condition", e.target.value)}
                />
            </label>
            <div>
                <button
                    className="hr-button-secondary"
                    disabled={form.processing}
                >
                    {item.source === "self_reported" ? "Mark no longer in use" : "Record return"}
                </button>
            </div>
        </form>
    );
}
function AddOwnEquipment() {
    const form = useForm({ description: '' });
    return <details className="hr-panel"><summary><strong>Add my equipment</strong></summary>
        <p>Record equipment you use for work. Staff-added items are kept separate from HR-issued asset assignments.</p>
        <form className="hr-form" onSubmit={e => { e.preventDefault(); form.post(hrPath('/equipment/self'), { preserveScroll: true, onSuccess: () => form.reset() }); }}>
            <fieldset disabled={form.processing}><Errors errors={form.errors} />
                <label>Equipment details<textarea required maxLength={500} rows={3} value={form.data.description} onChange={e => form.setData('description', e.target.value)} placeholder="For example, laptop model, monitor or headset" /></label>
                <button className="hr-button">{form.processing ? 'Adding…' : 'Add equipment'}</button>
            </fieldset>
        </form>
    </details>;
}
export default function Equipment({ items, history, employees, issuances = [], manage = false, employeeProfile, scope, canAddOwn = false, canManageEquipment = false }) {
    const [search, setSearch] = useState("");
    const [status, setStatus] = useState("");
    const [category, setCategory] = useState("");
    const [department, setDepartment] = useState("");
    const [acknowledgement, setAcknowledgement] = useState("");
    const departments = [...new Set(items.map((item) => item.department).filter(Boolean))].sort();
    const query = search.trim().toLowerCase();
    const matchingItems = items.filter((item) => (!status || item.status === status) && (!category || item.category === category)
        && (!department || item.department === department) && (!acknowledgement || item.acknowledgement === acknowledgement)
        && [item.asset_tag, item.description, item.serial_number, item.employee_name, item.employee_number, item.department].some((value) => String(value ?? "").toLowerCase().includes(query)));
    const matchingIssuances = issuances.filter((record) => (!acknowledgement || record.status === acknowledgement)
        && (!department || record.snapshot.department === department)
        && (!category || record.snapshot.category === category)
        && ["asset_tag", "description", "serial_number", "employee", "employee_number", "department"].some((key) => String(record.snapshot[key] ?? "").toLowerCase().includes(query)));
    return (
        <>
            <Head title="Equipment · Luvep" />
            <div className="hr-page-heading">
                <h1>{manage ? "Equipment Issued" : "Equipment"}</h1>
                <p>
                    Track issued equipment and retain a clear custody history.
                </p>
            </div>
            {employeeProfile && <section className="hr-panel">
                <h2>{employeeProfile.name}</h2>
                <p>{[employeeProfile.employee_number, employeeProfile.department, employeeProfile.position, employeeProfile.office, employeeProfile.status].filter(Boolean).join(" · ")}</p>
                {employeeProfile.employment_start && <p>Date hired: {employeeProfile.employment_start.slice(0, 10)}</p>}
                <Link className="hr-text-link" href={hrPath("/equipment")}>View all equipment</Link>
            </section>}
            {scope === 'mine' && canManageEquipment && <p><Link className="hr-text-link" href={hrPath('/equipment')}>Manage employee equipment</Link></p>}
            {canAddOwn && <AddOwnEquipment />}
            {employees.length > 0 && <AssetForm manage={manage} employees={employees} items={items} />}
            {manage && <>
                <RegisterSummary items={items} />
                <AssetForm register />
                <section className="hr-panel hr-form">
                    <h2>Equipment register</h2>
                    <label>Search equipment or employee<input value={search} onChange={(event) => setSearch(event.target.value)} /></label>
                    <label>Equipment status<select value={status} onChange={(event) => setStatus(event.target.value)}>
                        <option value="">All statuses</option>
                        {Object.entries(statuses).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                    </select></label>
                    <label>Category<select value={category} onChange={(event) => setCategory(event.target.value)}>
                        <option value="">All categories</option>
                        {categories.map((value) => <option key={value}>{value}</option>)}
                    </select></label>
                    <label>Department<select value={department} onChange={(event) => setDepartment(event.target.value)}>
                        <option value="">All departments</option>
                        {departments.map((value) => <option key={value}>{value}</option>)}
                    </select></label>
                    <label>Acknowledgement status<select value={acknowledgement} onChange={(event) => setAcknowledgement(event.target.value)}>
                        <option value="">All acknowledgements</option>
                        <option value="pending">Awaiting signature</option><option value="issue_raised">Concern reported</option>
                        <option value="signed">Signed</option><option value="cancelled">Closed on return</option>
                        <option value="draft">Draft</option><option value="cancelled_draft">Cancelled draft</option>
                    </select></label>
                    <RegisterTable items={matchingItems.filter((item) => item.source !== "self_reported")} />
                </section>
            </>}
            <EquipmentAcknowledgements issuances={matchingIssuances} manage={manage} />
            {matchingItems.length ? (
                matchingItems.map((i) => (
                    <section className="hr-panel" key={i.id} id={`asset-${i.id}`}>
                        <div className="hr-section-bar">
                            <div>
                                <h2>{i.source === "self_reported" ? i.description : i.asset_tag}</h2>
                                <p>
                                    {i.source !== "self_reported" && <>{i.description} · </>}{i.employee_name}
                                    <br />{i.source === "self_reported" ? "Staff-added equipment" : [i.category, i.serial_number && `Serial ${i.serial_number}`, i.department].filter(Boolean).join(" · ")}
                                </p>
                            </div>
                            <span className="hr-status">{i.source === "self_reported" ? (i.status === "issued" ? "In use" : "No longer in use") : statuses[i.status] ?? i.status}</span>
                        </div>
                        <p>
                            {i.source === "self_reported" ? "Recorded" : "Issued"}{" "}
                            {i.issued_at
                                ? new Date(i.issued_at).toLocaleString()
                                : "Not recorded"}
                            {i.returned_at
                                ? ` · Returned ${new Date(i.returned_at).toLocaleString()}`
                                : ""}
                        </p>
                        {i.condition && <p>Condition: {i.condition}</p>}
                        {i.details?.make && <p>{i.details.make} {i.details.model}</p>}
                        {manage && i.source === "hr_issued" && !["issued", "pending_return", "reserved"].includes(i.status)
                            && <AssetForm key={`edit:${i.version}`} edit={i} />}
                        {manage && i.source !== "self_reported" && <InventoryStatus key={i.version} item={i} />}
                        {i.can_return && ["issued", "pending_return"].includes(i.status) && (
                            <Return key={`${i.id}:${i.version}`} item={i} />
                        )}
                    </section>
                ))
            ) : (
                <section className="hr-panel">
                    <p>No current equipment records are available to you.</p>
                </section>
            )}
            <section className="hr-panel">
                <h2>Custody history</h2>
                {history.length ? (
                    <div className="hr-table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Asset</th>
                                    <th>Action</th>
                                    <th>Date</th>
                                    <th>Condition</th>
                                </tr>
                            </thead>
                            <tbody>
                                {history.map((e) => (
                                    <tr key={e.id}>
                                        <td>
                                            {e.asset_tag} · {e.description}
                                        </td>
                                        <td>{e.action.replaceAll("_", " ")}</td>
                                        <td>
                                            {new Date(
                                                e.created_at,
                                            ).toLocaleString()}
                                        </td>
                                        <td>{e.condition || "—"}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                ) : (
                    <p>Assignment and return events will appear here.</p>
                )}
            </section>
        </>
    );
}
