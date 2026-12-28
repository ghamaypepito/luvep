import { useEffect, useRef, useState } from "react";
import { ChevronDown } from "lucide-react";
import geography from "@/data/caseGeography.json";

const normalise = (text) => text.trim().replace(/\s+/g, " ").toLowerCase();
const choices = Object.fromEntries(["citizenship", "residence_country"].map((field) => [
    field, geography[field].map((label) => ({ label, search: normalise(label) })),
]));

export default function CaseGeographySelect({ id, field, value, onChange, className, disabled }) {
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState("");
    const [active, setActive] = useState(-1);
    const input = useRef(null);
    const list = useRef(null);
    const saved = choices[field].find((option) => option.search === normalise(value));
    const displayed = saved?.label ?? value;
    const hasLegacyValue = Boolean(value && !saved);
    const listId = `${id}-options`;
    const options = choices[field].filter((option) => option.search.includes(normalise(query)));
    const matches = query.trim() || !value ? options : [{ label: "Clear selection", clear: true }, ...options];

    useEffect(() => {
        list.current?.children[active]?.scrollIntoView({ block: "nearest" });
    }, [active, open]);

    function show() {
        setQuery("");
        setActive(-1);
        setOpen(true);
    }

    function select(option) {
        onChange(option.clear ? "" : option.label);
        setOpen(false);
    }

    function handleKeyDown(event) {
        if (event.key === "ArrowDown" || event.key === "ArrowUp") {
            event.preventDefault();
            if (!open) show();
            const last = matches.length - 1;
            setActive((index) => event.key === "ArrowDown"
                ? Math.min(index + 1, last)
                : index <= 0 ? last : index - 1);
        } else if (event.key === "Enter" && open) {
            event.preventDefault();
            if (matches[active]) select(matches[active]);
        } else if (event.key === "Escape" && open) {
            event.preventDefault();
            setOpen(false);
        }
    }

    return (
        <div className="relative">
            <div className="relative">
                <input
                    id={id}
                    ref={input}
                    role="combobox"
                    autoComplete="off"
                    aria-autocomplete="list"
                    aria-controls={open ? listId : undefined}
                    aria-expanded={open}
                    aria-activedescendant={open && matches[active] ? `${listId}-${active}` : undefined}
                    aria-describedby={hasLegacyValue ? `${id}-legacy` : undefined}
                    className={`${className} pr-9`}
                    disabled={disabled}
                    value={open ? query : displayed}
                    placeholder={open ? displayed || "Search options" : "Select an option"}
                    onFocus={show}
                    onClick={() => { if (!open) show(); }}
                    onBlur={() => setOpen(false)}
                    onChange={(event) => { setQuery(event.target.value); setActive(0); setOpen(true); }}
                    onKeyDown={handleKeyDown}
                />
                <button
                    type="button"
                    aria-label="Toggle options"
                    aria-controls={open ? listId : undefined}
                    aria-expanded={open}
                    tabIndex={-1}
                    disabled={disabled}
                    className="absolute inset-y-0 right-0 flex items-center px-3 text-gray-500"
                    onMouseDown={(event) => event.preventDefault()}
                    onClick={() => {
                        if (open) setOpen(false);
                        else { input.current?.focus(); show(); }
                    }}
                >
                    <ChevronDown size={14} aria-hidden="true" />
                </button>
            </div>
            {hasLegacyValue && (
                <p id={`${id}-legacy`} className="mt-1 text-[11px] text-gray-500">Choose a standard option to replace the saved value.</p>
            )}
            {open && !disabled && (
                <div className="absolute inset-x-0 top-full z-30 mt-1 rounded-lg border border-gray-200 bg-white shadow-lg">
                    <ul id={listId} ref={list} role="listbox" aria-labelledby={`${id}-label`} className="max-h-52 overflow-y-auto py-1">
                        {matches.map((option, index) => (
                            <li
                                key={option.label}
                                id={`${listId}-${index}`}
                                role="option"
                                aria-selected={option.label === saved?.label}
                                className={`cursor-pointer px-3 py-2 text-[13px] ${index === active ? "bg-teal-50" : "hover:bg-gray-50"}`}
                                onMouseDown={(event) => event.preventDefault()}
                                onClick={() => select(option)}
                            >
                                {option.label}
                            </li>
                        ))}
                    </ul>
                    {matches.length === 0 && <p role="status" className="px-3 py-2 text-xs text-gray-500">No matching options.</p>}
                </div>
            )}
        </div>
    );
}
