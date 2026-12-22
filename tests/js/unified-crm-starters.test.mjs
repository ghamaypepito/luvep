import test from 'node:test'
import assert from 'node:assert/strict'
import { starterViews } from '../../resources/unified-crm/starter-views.js'
import { matchesFilters } from '../../resources/unified-crm/contact-filter-rules.js'
import { parseCrmLocation, rememberView, lastView } from '../../resources/unified-crm/crm-location.js'

const db = { connected: true, canAccessContactProfile: true, educationHandoffStages: ['Endorsed to Immigration', 'For Relodgement'], threads: [] }
const workspaces = ['education', 'immigration', 'english', 'accommodation']
const scopes = ['triage', 'intake', '0', '1', '2', '3']
const grid = (scope, id) => starterViews(scope, db).find(item => item.id === 'starter-' + id).grid

test('fresh accounts can restore each starter without creating saved views', () => {
    const layouts = {}
    for (const scope of scopes) {
        const portal = workspaces[scope] ?? scope
        const views = starterViews(scope, db)
        assert.ok(views.length)
        for (const view of views) {
            const location = parseCrmLocation(db, () => [], new URLSearchParams({portal, page:'view', view:view.id}))
            assert.equal(location.viewId, view.id)
            rememberView(location, db, layouts, () => {})
            assert.equal(lastView(layouts, portal).get('view'), view.id)
            assert.ok(view.empty && view.description)
            assert.ok(view.grid.columnOrder.includes('contact'))
        }
    }
    assert.equal(db.contactViews, undefined)
})

test('education follows the portal stage independently of relationship, and uses the server handoff list', () => {
    const data = {relationship:['Client'], stage:['Pre-Screening Done']}
    assert.ok(matchesFilters(data, grid('0','screening')))
    assert.equal(matchesFilters(data, grid('0','proposals')), false)
    data.stage = ['For Proposal']
    assert.ok(matchesFilters(data, grid('0','proposals')))
    assert.equal(matchesFilters(data, grid('0','screening')), false)
    assert.equal(matchesFilters({stage:['Course Ongoing']}, grid('0','handoff')), false)
    for (const stage of db.educationHandoffStages) assert.ok(matchesFilters({stage:[stage]}, grid('0','handoff')))
})

test('review queues use either document status and either contract type, and exclude paid invoices', () => {
    for (const key of ['shared.documentReview','shared.documentAttention']) {
        const fields = [{key, type:'number'}]
        assert.ok(matchesFilters({[key]:['1']}, grid('triage','documents'), fields))
        assert.equal(matchesFilters({[key]:['0']}, grid('triage','documents'), fields), false)
    }
    for (const key of ['shared.proposalStatus', 'shared.agreementStatus']) {
        assert.ok(matchesFilters({[key]:['For verification']}, grid('triage','contracts')))
    }
    assert.equal(matchesFilters({}, grid('triage','contracts')), false)
    assert.equal(matchesFilters({'shared.unpaidInvoices':['0']}, grid('triage','invoices')), false)
    assert.ok(matchesFilters({'shared.unpaidInvoices':['2']}, grid('triage','invoices')))
})

test('routing requires a channel and no services, and restricted profiles have no protected starters', () => {
    assert.ok(matchesFilters({channel:['Messenger'], services:[]}, grid('intake','routing')))
    assert.equal(matchesFilters({channel:['Messenger'], services:['Education']}, grid('intake','routing')), false)
    assert.equal(matchesFilters({channel:[], services:[]}, grid('intake','routing')), false)
    const restricted = {...db, canAccessContactProfile:false}
    assert.deepEqual(starterViews('triage', restricted).map(view => view.id), ['starter-follow-up'])
    assert.equal(parseCrmLocation(restricted, () => [], '?portal=triage&page=view&view=starter-documents').viewId, 'queue-all')
    assert.ok(!starterViews('0', restricted).some(view => view.grid.extraVisible.includes('shared.programNotes')))
})
