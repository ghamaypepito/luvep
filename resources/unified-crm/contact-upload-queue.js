export function createContactUploadQueue({ upload, onUploaded, onChange }) {
    let entries = []
    let activeUpload = null

    function replace(next) {
        entries = next
        onChange(entries)
    }

    function update(id, patch) {
        replace(entries.map(entry => entry.id === id ? { ...entry, ...patch } : entry))
    }

    function cancel(id) {
        const entry = entries.find(item => item.id === id)
        if (!entry || !['waiting', 'uploading'].includes(entry.status)) return

        update(id, { status: 'canceled', percent: 0 })
        if (activeUpload?.id === id) activeUpload.controller.abort()
    }

    async function run(next) {
        replace(next)
        for (const { id, file } of next) {
            if (entries.find(entry => entry.id === id)?.status !== 'waiting') continue

            const controller = new AbortController()
            activeUpload = { id, controller }
            update(id, { status: 'uploading' })
            try {
                const result = await upload([file], id, percent => {
                    if (controller.signal.aborted) return
                    update(id, { status: percent === 100 ? 'saving' : 'uploading', percent: Math.min(percent, 99) })
                }, controller.signal)
                onUploaded(result)
                update(id, { status: 'complete', percent: 100 })
            } catch (failure) {
                if (!controller.signal.aborted) {
                    const error = failure.httpStatus === 413 ? 'The server rejected the file size.' : failure.message
                    update(id, { status: 'failed', error, percent: 0 })
                }
            } finally {
                activeUpload = null
            }
        }
    }

    return {
        start: files => run(files.map(file => ({ id: crypto.randomUUID(), file, status: 'waiting', percent: 0 }))),
        retry: () => run(entries.map(entry => entry.status === 'failed' ? { ...entry, status: 'waiting', error: '' } : entry)),
        dismiss: () => replace([]),
        cancel,
    }
}
