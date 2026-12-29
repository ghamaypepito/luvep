export const TASK_ATTACHMENT_MAX_MB = 20;

export function selectTaskAttachments(files) {
    const maxBytes = TASK_ATTACHMENT_MAX_MB * 1024 * 1024;
    const selected = Array.from(files || []);
    const oversized = selected.filter((file) => file.size > maxBytes);

    return {
        accepted: selected.filter((file) => file.size <= maxBytes),
        error: oversized.length
            ? `Exceeds the ${TASK_ATTACHMENT_MAX_MB} MB per-file limit: ${oversized.map((file) => file.name).join(", ")}.`
            : "",
    };
}
