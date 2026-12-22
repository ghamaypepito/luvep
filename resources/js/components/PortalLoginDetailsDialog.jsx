import { useEffect, useRef } from "react";
import { toast } from "sonner";

const button = "rounded-lg border px-3 py-2 text-sm font-semibold hover:bg-gray-50";

export default function PortalLoginDetailsDialog({ accounts, loginUrl, onClose, onReset }) {
    const dialog = useRef(null);

    useEffect(() => {
        const element = dialog.current;
        const trigger = document.activeElement;
        element.showModal();
        return () => {
            element.close();
            if (trigger?.isConnected) trigger.focus();
        };
    }, []);

    async function copy(email) {
        try {
            await navigator.clipboard.writeText(`Sign in: ${loginUrl}\nLogin email: ${email}`);
            toast.success("Login details copied.");
        } catch {
            toast.error("Could not copy the login details.");
        }
    }

    return <dialog ref={dialog} aria-labelledby="portal-login-details-title"
        className="mx-auto my-auto w-[calc(100%-2rem)] max-w-lg rounded-xl border bg-white p-6 shadow-xl backdrop:bg-black/40"
        onCancel={event => { event.preventDefault(); onClose(); }}>
        <h2 id="portal-login-details-title" className="text-lg font-bold">Login details</h2>
        <div className="mt-4 space-y-3">
            <div>
                <div className="text-xs font-semibold text-gray-600">Sign-in link</div>
                <a className="break-all text-sm font-medium text-teal-800 underline" href={loginUrl}>{loginUrl}</a>
            </div>
            {accounts.map(account => <div key={account.email} className="flex flex-wrap items-center justify-between gap-2 rounded-lg border p-3">
                <div>
                    <div className="text-sm font-semibold">{account.name}</div>
                    <div className="break-all text-sm text-gray-600">{account.email}</div>
                    {account.active === false && <div className="text-xs text-gray-600">Inactive</div>}
                </div>
                <button type="button" className={button} onClick={() => copy(account.email)}>Copy login details</button>
            </div>)}
        </div>
        <div className="mt-5 flex flex-wrap justify-end gap-2">
            <button type="button" className={button} onClick={onClose}>Close</button>
            {onReset && <button type="button" className={button} onClick={onReset}>Reset password</button>}
        </div>
    </dialog>;
}
