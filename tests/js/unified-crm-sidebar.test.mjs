import { test } from 'node:test'
import assert from 'node:assert/strict'
import { build } from 'esbuild'
import { JSDOM } from 'jsdom'
import { searchSidebar } from '../../resources/unified-crm/sidebar-search.js'

const scopes = [['triage', 'All Contacts'], ['0', 'Education'], ['1', 'Immigration']]
const viewProvider = model => model?.views ?? []

test('search respects the available workflows and distinguishes saved views across services', () => {
    const db = { connected: true, canAccessContactProfile: true, contactViews: {
        0: { views: [{ name: 'Follow-ups', id: 'abc', access: 'personal' }] },
        1: { views: [{ name: 'Follow-ups', id: 'abc', access: 'locked' }] },
    } }
    const search = query => searchSidebar(query, scopes, db, viewProvider)
    assert.deepEqual(search('invoice').map(r => r.id), ['starter-invoices', 'starter-lodgement'])
    assert.equal(search('unassigned')[0].id, 'queue-unassigned')
    assert.deepEqual(search('follow ups').filter(r => r.id === 'abc').map(r => [r.scope, r.group]), [['0', 'mine'], ['1', 'shared']])
    assert.equal(search('immigration FOLLOW-UPS').find(r => r.id === 'abc').scope, '1')
    db.canAccessContactProfile = false
    assert.equal(search('invoice').some(r => r.id === 'starter-invoices'), false)
})

test('today reminder opens assigned tasks, advances after completion and clears the final reminder', async t => {
    const bundle = await build({
        stdin: {
            contents: `import React, {act} from 'react'
                import {createRoot} from 'react-dom/client'
                import {TodayReminder} from './resources/unified-crm/today-reminder.jsx'
                window.IS_REACT_ACT_ENVIRONMENT = true
                window.act = act
                const root = createRoot(document.querySelector('main'))
                window.mount = props => act(() => root.render(<TodayReminder {...props}/>))
                window.unmount = () => act(() => root.unmount())`,
            resolveDir: process.cwd(), loader: 'jsx',
        },
        bundle: true, write: false, format: 'iife',
    })
    const { window } = new JSDOM('<main></main>', { runScripts: 'outside-only', pretendToBeVisual: true })
    window.MessageChannel = class {
        port1 = { onmessage: null }
        port2 = { postMessage: () => setImmediate(() => this.port1.onmessage?.()) }
    }
    window.HTMLDialogElement.prototype.showModal = function () { this.open = true }
    window.eval(bundle.outputFiles[0].text)
    t.after(async () => { await window.unmount(); window.close() })
    const find = selector => window.document.querySelector(selector)
    const click = selector => window.act(async () => find(selector).click())
    let tasks = ['Check offer', 'Call school'].map((title, id) => ({ id, title, dueAt: new Date().toISOString(), leadIds: [7], shared: id === 0 }))
    const connection = {
        emailAccount: { userId: 4 },
        todayTasks: async () => ({ userId: 4, tasks }),
        completeTodayTask: async id => { tasks = tasks.filter(row => row.id !== id) },
    }
    await window.mount({ connection, db: { threads: [{ id: 0, name: 'Test lead', contactOnly: true }], people: [{ dbId: 7 }] } })
    assert.match(find('.today-reminder').textContent, /Check offer/)
    await click('.today-reminder')
    assert.match(find('dialog').textContent, /all assignees/)
    assert.equal(find('.today-contact').textContent, 'Test lead')
    await click('.today-task .primary')
    assert.match(find('.today-reminder').textContent, /Call school/)
    await click('.today-task .primary')
    assert.equal(find('.today-reminder'), null)
    assert.match(find('dialog').textContent, /No open tasks/)
})
