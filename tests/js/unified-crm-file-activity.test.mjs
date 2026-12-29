import assert from 'node:assert/strict'
import test from 'node:test'
import { filesByService, resolveFileActivity } from '../../resources/unified-crm/file-activity.js'

const created = '2026-12-20T15:00:00Z'
const changed = '2026-12-20T16:00:00Z'
const later = '2026-12-20T17:00:00Z'
const status = { id: 'status', title: 'File status changed', filename: 'Old.pdf', at: changed }
const rename = (from, to, fileId) => ({
    id: to, title: 'File renamed', filename: to, fileId, at: later,
    changes: [{ label: 'File name', old: from, new: to }],
})

test('historical activity follows multiple renames, including entries with a stored file ID', () => {
    const file = { id: 1, name: 'Current.pdf', addedAt: created }
    const events = [rename('Intermediate.pdf', 'Current.pdf', 1), rename('Old.pdf', 'Intermediate.pdf'), status]
    const links = resolveFileActivity(events, [file])
    assert.deepEqual([...links.values()], [file, file, file])
})

test('a duplicate filename stays unlinked unless the activity has the file ID', () => {
    const first = { id: 1, name: 'Old.pdf', addedAt: created }
    const second = { id: 2, name: 'Old.pdf', addedAt: created }
    const links = resolveFileActivity([{ ...status, id: 'exact', fileId: 2 }, status], [first, second])
    assert.deepEqual([...links.entries()], [['exact', second]])
})

test('a deleted file and files added after the change cannot resolve a historical link', () => {
    const deletion = { id: 'deleted', title: 'File deleted', filename: 'Old.pdf', at: later }
    const replacement = { id: 2, name: 'Old.pdf', addedAt: later }
    assert.equal(resolveFileActivity([deletion, status], [replacement]).size, 0)
    assert.equal(resolveFileActivity([status], [replacement]).size, 0)
})

test('service filters count a file once per matching service and distinguish shared from unlinked', () => {
    const scopes = { test: ['Education', 'English'], degree: ['Education'], passport: ['Shared'], visa: ['Immigration'] }
    const multi = { checklistKeys: ['test', 'degree', 'passport'] }
    const visa = { checklistKey: 'visa' }
    const unlinked = { service: 'Education', checklistKeys: [] }
    const files = [multi, visa, unlinked, { checklistKeys: ['unknown'] }]
    const groups = filesByService(files, key => scopes[key] ?? [])
    for (const name of ['Education', 'English', 'Shared']) assert.deepEqual(groups.get(name), [multi])
    assert.deepEqual(groups.get('Immigration'), [visa])
    assert.deepEqual(groups.get('Unlinked'), [unlinked])
})
