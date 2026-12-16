import { useForm } from "@inertiajs/react";

export default function PortalAccessRequest({ agent }) {
    const form = useForm({});
    if (!agent.portal_access) return null;

    if (agent.portal_access === "requested") {
        return <span className="text-sm font-medium text-amber-800">Portal access requested</span>;
    }

    return <div>
        <button type="button" className="affiliate-button" disabled={form.processing}
            onClick={() => form.post(`/affiliate-partners/${agent.id}/portal-invitation`, { preserveScroll: true })}>
            {form.processing ? "Requesting…" : "Request portal access"}
        </button>
        {form.errors.error && <p role="alert" className="text-sm text-red-700">{form.errors.error}</p>}
    </div>;
}
