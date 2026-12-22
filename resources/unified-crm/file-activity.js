// Replay filename changes backwards from the current file list. Keep deleted
// files in the replay so an older entry never opens a replacement by name alone.
export function resolveFileActivity(events, files) {
    const known = new Map(files.filter(file => file.id != null).map(file => [file.id, {
        file, names: new Set([file.name]), addedAt: Date.parse(file.addedAt),
    }]))
    const candidates = [...known.values()]
    const links = new Map()

    for (const event of events) {
        if (!event.filename) continue
        if (event.title === 'File deleted') {
            const deleted = { names: new Set([event.filename]), addedAt: -Infinity }
            candidates.push(deleted)
            if (event.fileId != null) known.set(event.fileId, deleted)
            continue
        }

        const previousName = event.title === 'File renamed' ? event.changes?.find(change => change.label === 'File name')?.old : null
        const explicit = known.get(event.fileId)
        const occurred = Date.parse(event.at)
        const matches = event.fileId != null ? (explicit ? [explicit] : [])
            : candidates.filter(candidate => candidate.addedAt <= occurred && candidate.names.has(event.filename))
        const match = matches.length === 1 ? matches[0] : null
        if (match?.file && (explicit || match.names.size === 1)) links.set(event.id, match.file)
        if (!previousName) continue

        if (match && (explicit || match.names.size === 1)) {
            match.names = new Set([previousName])
        } else if (matches.length) {
            // Either file could have been renamed. Preserve both possibilities.
            for (const candidate of matches) candidate.names.add(previousName)
        } else {
            const unavailable = { names: new Set([previousName]), addedAt: -Infinity }
            candidates.push(unavailable)
            if (event.fileId != null) known.set(event.fileId, unavailable)
        }
    }

    return links
}

// Both the checklist and the timeline resolve links against the same contact files.
export function filesByRequirement(files) {
    const grouped = new Map()
    for (const file of files) {
        for (const key of file.checklistKeys ?? (file.checklistKey ? [file.checklistKey] : [])) {
            if (!grouped.has(key)) grouped.set(key, [])
            grouped.get(key).push(file)
        }
    }
    return grouped
}

// A file can satisfy several requirements for the same service.
export function filesByService(files, scopesForKey) {
    const groups = new Map()
    for (const file of files) {
        const keys = file.checklistKeys ?? (file.checklistKey ? [file.checklistKey] : [])
        const scopes = keys.length ? keys.flatMap(scopesForKey) : ['Unlinked']
        for (const scope of new Set(scopes)) {
            if (!groups.has(scope)) groups.set(scope, [])
            groups.get(scope).push(file)
        }
    }
    return groups
}
