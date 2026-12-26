import test from 'node:test'
import assert from 'node:assert/strict'
import { connectCrm } from '../../resources/unified-crm/connected-crm.js'

test('fresh CRM clients restore per-view scroll without replacing column settings', async t => {
    const original = globalThis.document
    globalThis.document = { querySelector: () => ({ content: 'test' }) }
    t.after(() => { globalThis.document = original })
    const view = 'triage:queue-all'
    const layouts = { [view]: { organizeFields: true, hidden: ['phone'] } }
    t.mock.method(globalThis, 'fetch', async (url, options) => {
        if (url.endsWith('/data')) return Response.json({ people: [], threads: [], personalLayouts: layouts })
        assert.equal(url, '/portal/unified-crm/contact-layout')
        assert.equal(options.keepalive, true)
        const { key, grid } = JSON.parse(options.body)
        layouts[key] = grid
        return Response.json({ saved: true })
    })
    const first = await connectCrm()
    first.organizeScroll(view, assert.fail).save(235.5)
    first.organizeScroll('triage:queue-assigned', assert.fail).save(0)
    await new Promise(resolve => setImmediate(resolve))
    const second = await connectCrm()
    assert.equal(second.organizeScroll(view).top, 235.5)
    assert.equal(second.organizeScroll('triage:queue-assigned').top, 0)
    assert.equal(second.organizeScroll('education:contacts').top, undefined)
    assert.deepEqual(second.personalLayouts[view], { organizeFields: true, hidden: ['phone'] })
})
