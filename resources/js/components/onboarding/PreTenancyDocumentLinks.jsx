import React from "react";
import { Download, Eye } from "lucide-react";

export default function PreTenancyDocumentLinks({ base, documents, occupant, onPreview }) {
    const files = [["valid_id", "Valid ID"], ["visa", "Visa"]].filter(([kind]) => documents?.[kind]);
    if (files.length === 0) return null;

    return (
        <div className="flex flex-wrap gap-2">
            {files.map(([kind, label]) => {
                const downloadUrl = `${base}/${kind}/download${occupant === undefined ? "" : `?occupant=${occupant}`}`;
                const url = `${downloadUrl}${occupant === undefined ? "?" : "&"}inline=1`;
                return (
                    <span key={kind} className="inline-flex overflow-hidden rounded-lg border border-gray-200 bg-white">
                        <button type="button" onClick={() => onPreview(url, label, downloadUrl)} className="inline-flex items-center gap-1.5 px-3 py-1.5 text-sm font-semibold text-gray-700 hover:bg-gray-50">
                            <Eye size={14} /> {label}
                        </button>
                        <a href={downloadUrl} aria-label={`Download ${label}`} className="inline-flex items-center border-l border-gray-200 px-2.5 py-1.5 text-gray-500 hover:bg-gray-50">
                            <Download size={14} />
                        </a>
                    </span>
                );
            })}
        </div>
    );
}
