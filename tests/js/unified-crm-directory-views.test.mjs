import test from 'node:test'
import assert from 'node:assert/strict'
import { contactQueue, directorySources } from '../../resources/unified-crm/contact-queues.js'
import { crmParams, crmUrl, parseCrmLocation, lastView, rememberView } from '../../resources/unified-crm/crm-location.js'

test('custom contact views follow service assignment and keep their source on reload', () => {
    const person = { work: {} }
    const views = directorySources.map(source => ({ id: 'custom-' + source.id, sourceId: source.id }))
    views.push({ id: 'legacy' })
    const db = { people: [person], threads: [], contactViews: { triage: { views } } }
    const matches = () => views.map(view => {
        const location = parseCrmLocation(db, () => [], '?portal=triage&page=view&view=' + view.id)
        assert.equal(location.viewId, view.id)
        return contactQueue(location.route, view.id, db).matches(person)
    })
    assert.deepEqual(matches(), [true, true, false, true])
    person.work[0] = 0
    assert.deepEqual(matches(), [true, false, true, true])
    person.work[1] = 2
    delete person.work[0]
    assert.deepEqual(matches(), [true, false, true, true])
    delete person.work[1]
    assert.deepEqual(matches(), [true, true, false, true])
})

test('restore independent workspace views and fall back when access changes', t => {
    const db = { threads: [], contactViews: { triage: { views: [{ id: 'directory' }] }, 0: { views: [{ id: 'team' }] } } }
    const layouts = {}
    let time = 100
    t.mock.method(Date, 'now', () => ++time)
    const save = location => rememberView(location, db, layouts, () => {})
    const read = scope => parseCrmLocation(db, model => model?.views ?? [], lastView(layouts, scope))
    save({ route: 'intake', page: 5, viewId: 'directory' })
    save({ route: '0', page: 5, viewId: 'team' })
    save({ route: '1', page: 1 })
    save({ route: '2', page: 3 })
    save({ route: '3', page: 0, thread: 42 })
    save({ route: '3', page: 4, contact: 42 })
    assert.equal(read().route, '3')
    assert.equal(read().thread, null)
    assert.equal(read('triage').viewId, 'directory')
    assert.equal(read('education').viewId, 'team')
    assert.equal(read('1').page, 1)
    assert.equal(read('2').page, 3)
    db.contactViews = {}
    assert.equal(read('triage').viewId, 'queue-all')
    assert.equal(read('0').page, 1)
    save({ route: 'intake', page: 0, viewId: 'queue-all' })
    assert.equal(read().viewId, 'queue-all')
    assert.equal(read().page, 0)
    assert.equal(lastView(layouts, 'intake'), null)
})

test('paths preserve contact view, document filters and legacy links', () => {
    const db = { connected: true, people: [{dbId: 63, work: {0: 1}}], threads: [{id: 0, key: 'lead-63', contactOnly: true}] }
    const legacy = '?portal=triage&page=contact&contact=63&thread=lead-63&tab=documents&documentStatus=accepted&view=queue-all'
    globalThis.window = {location: new URL('http://localhost/portal/unified-crm' + legacy)}
    try {
        const location = parseCrmLocation(db, () => [])
        const url = crmUrl(location, db)
        assert.equal(url.pathname, '/portal/unified-crm/triage/contacts/63/documents')
        assert.equal(url.searchParams.has('thread'), false)
        assert.deepEqual(parseCrmLocation(db, () => [], crmParams(url)), {...location, thread: null})
        const view = crmUrl({...location, page: 5}, db)
        assert.equal(view.pathname, '/portal/unified-crm/triage/view/queue-all')
        assert.equal(view.search, '')
        assert.equal(parseCrmLocation(db, () => [], crmParams(view)).viewId, 'queue-all')
    } finally {
        delete globalThis.window
    }
})
