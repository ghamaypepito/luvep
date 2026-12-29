import React, { useEffect, useRef, useState } from "react";
import { createPortal } from "react-dom";
import { Link } from "@inertiajs/react";
import { MoreHorizontal } from "lucide-react";

/**
 * Three-dot row action menu. Items are `{ key, label, icon, onClick?,
 * href?, native?, newTab? }`. Renders the popover in a React portal at body level so it
 * escapes any ancestor `overflow-hidden` on the table.
 */
export default function RowMenu({ items = [], label = "More actions" }) {
    const [open, setOpen] = useState(false);
    const [coords, setCoords] = useState({ top: 0, left: 0, openUp: false });
    const triggerRef = useRef(null);
    const menuRef = useRef(null);
    const MENU_W = 220;

    useEffect(() => {
        if (!open || !triggerRef.current) return;
        const place = () => {
            const r = triggerRef.current.getBoundingClientRect();
            // Anchor the menu's right edge to the trigger so it opens
            // leftward (the actions column lives at the right of the row).
            // Flip upward when there isn't room below (row near the viewport
            // bottom) so the menu never gets clipped by the window edge.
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

    return (
        <>
            <button
                ref={triggerRef}
                type="button"
                onClick={() => setOpen(!open)}
                title={label} aria-label={label} aria-expanded={open}
                className={`inline-flex items-center justify-center w-7 h-7 rounded-md transition-colors ${open ? 'bg-gray-100 text-gray-900' : 'text-gray-500 hover:text-gray-900 hover:bg-gray-100'}`}
            >
                <MoreHorizontal size={14} />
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
                        if (it.disabled) {
                            return (
                                <div key={it.key} className="flex items-center gap-2.5 px-3 py-2 text-xs text-gray-400 cursor-default select-none">
                                    {Icon && <Icon size={13} className="text-gray-300" />}
                                    {it.label}
                                </div>
                            );
                        }
                        // Destructive items (Archive, Delete) sit at the
                        // bottom of the menu separated by a divider.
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
                            <React.Fragment key={it.key}>
                                {showDivider && <div className="my-1 border-t border-gray-100" />}
                                {it.href && it.native ? (
                                    <a href={it.href} target={it.newTab ? "_blank" : undefined} rel={it.newTab ? "noopener noreferrer" : undefined}
                                        onClick={() => setOpen(false)} className="block">{inner}</a>
                                ) : it.href ? (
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
                            </React.Fragment>
                        );
                    })}
                </div>,
                document.body
            )}
        </>
    );
}
