const endpoint = '/portal/unified-crm'
const peopleKeys = ['contactGrids', 'contactViews', 'customContactFields', 'fieldAccess']
export function contactRow(person, index) {
    return { key: 'lead-' + person.dbId, id: index, name: person.name, contactOnly: true, messages: [] }
}

const contactMetadata = ['notes', 'timeline', 'tasks', 'emails', 'customFieldValues']
const conversationMetadata = ['routes', 'timeline', 'followUpDay', 'portalFollowUps']

function subset(object, keys) {
    return Object.fromEntries(keys.filter(key => object[key] !== undefined).map(key => [key, object[key]]))
}

async function request(path, body, keepalive = false) {
    const headers = { Accept: 'application/json' }
    if (body) {
        headers['Content-Type'] = 'application/json'
        headers['X-CSRF-TOKEN'] = document.querySelector('meta[name="csrf-token"]').content
    }
    const response = await fetch(endpoint + path, {
        cache: 'no-store', credentials: 'same-origin', headers, keepalive, method: body ? 'POST' : 'GET',
        ...(body ? { body: JSON.stringify(body) } : {}),
    })
    const data = await response.json().catch(() => ({}))
    if (!response.ok) {
        throw requestError(data, response.status)
    }
    return data
}

function requestError(data, status) {
    const error = Error(data?.message || 'The local CRM connection is unavailable.')
    error.httpStatus = status
    error.replyAccess = data?.status
    error.fields = data?.errors
    return error
}

function uploadContactFiles(id, files, batch, reportProgress, signal) {
    const form = new FormData()
    form.set('batch', batch)
    files.forEach(file => form.append('files[]', file))

    return new Promise((resolve, reject) => {
        if (signal?.aborted) {
            reject(signal.reason)
            return
        }
        const upload = new XMLHttpRequest()
        const abort = () => upload.abort()
        upload.open('POST', endpoint + '/contacts/' + id + '/files')
        upload.responseType = 'json'
        upload.setRequestHeader('Accept', 'application/json')
        upload.setRequestHeader('X-CSRF-TOKEN', document.querySelector('meta[name="csrf-token"]').content)
        upload.upload.addEventListener('progress', event => {
            if (event.lengthComputable) reportProgress(Math.floor(event.loaded / event.total * 100))
        })
        upload.upload.addEventListener('load', () => reportProgress(100))
        upload.addEventListener('load', () => {
            if (upload.status >= 200 && upload.status < 300 && upload.response?.files) resolve(upload.response)
            else reject(requestError(upload.response, upload.status))
        })
        upload.addEventListener('abort', () => reject(signal?.reason ?? new DOMException('Upload canceled', 'AbortError')))
        upload.addEventListener('loadend', () => signal?.removeEventListener('abort', abort), { once: true })
        signal?.addEventListener('abort', abort, { once: true })
        upload.addEventListener('error', () => reject(Error('The connection was interrupted. Review the files and try again.')))
        upload.send(form)
    })
}

function canonical(person) {
    const { affiliate, ...details } = person.details
    return { details, work: person.work, portalData: person.portalData ?? {} }
}

function changedFields(previous, next) {
    return Object.fromEntries(Object.entries(next).filter(([key, value]) =>
        JSON.stringify(previous?.[key]) !== JSON.stringify(value)))
}

export async function connectCrm() {
    const data = await request('/data')
    let revision = data.revision
    let pending = Promise.resolve()
    let lockedError = null
    const baseline = new Map(data.people.map(person => [
        person.dbId, { version: person.version, values: structuredClone(canonical(person)) },
    ]))
    const makePerson = (person, state = {}) => ({
        ...person, ...subset(state, contactMetadata), stage: state.stage ?? person.stage,
        notes: state.notes ?? [],
    })
    const state = data.state ?? {}
    const leadActivity = data.leadActivity ?? {}
    const pathwayUpdates = new Map()
    const countryUpdates = new Map()
    const people = data.people.map(person => makePerson(person, state.people?.[person.dbId]))
    const contactIndex = new Map(people.map((person, index) => [person.dbId, index]))
    const threads = data.threads.map(thread => {
        const saved = state.threads?.[thread.key] ?? {}
        return {
            ...thread, ...subset(saved, conversationMetadata),
            routes: saved.routes ?? [],
            id: contactIndex.get(saved.leadId ?? thread.matchedLeadId) ?? null,
            time: thread.updatedAt ? new Date(thread.updatedAt).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '',
            messages: saved.drafts ?? [],
            historyLoaded: false,
        }
    })
    const db = {
        ...subset(state, peopleKeys), people, threads: [...threads, ...people.map(contactRow)], connected: true,
        educationHandoffStages: data.educationHandoffStages,
        inboxStatus: data.inboxStatus, canAccessContactProfile: data.canAccessContactProfile,
    }

    function save(workspace, newLead) {
        const next = structuredClone(workspace)
        const capturedPathways = new Map(pathwayUpdates)
        const capturedCountries = new Map(countryUpdates)
        const run = pending.then(async () => {
            if (lockedError) throw lockedError
            const changes = []
            const metadata = {}
            for (const person of next.people) {
                const previous = baseline.get(person.dbId)
                const pathway = pathwayUpdates.get(person.dbId)
                if (pathway && capturedPathways.get(person.dbId) !== pathway) {
                    for (const index of Object.keys(pathway.after.work)) {
                        if (person.work[index] === pathway.before.work[index]) person.work[index] = pathway.after.work[index]
                    }
                    for (const key of ['course', 'school']) {
                        if (person.portalData?.[0]?.[key] === pathway.before.portalData?.[0]?.[key]) {
                            person.portalData ??= {}
                            person.portalData[0] ??= {}
                            person.portalData[0][key] = pathway.after.portalData[0][key]
                        }
                    }
                }
                const country = countryUpdates.get(person.dbId)
                if (country && capturedCountries.get(person.dbId) !== country && person.details.country === country.before) {
                    person.details.country = country.after
                }
                const values = canonical(person)
                const diff = {
                    details: changedFields(previous.values.details, values.details),
                    work: changedFields(previous.values.work, {
                        ...Object.fromEntries(Object.keys(previous.values.work).map(key => [key, null])),
                        ...values.work,
                    }),
                    portalData: Object.fromEntries(Object.entries(values.portalData)
                        .map(([key, fields]) => [key, changedFields(previous.values.portalData[key], fields)])
                        .filter(([, fields]) => Object.keys(fields).length)),
                }
                if (Object.values(diff).some(fields => Object.keys(fields).length)) {
                    changes.push({ id: person.dbId, version: previous.version, ...diff })
                }
                metadata[person.dbId] = { ...subset(person, contactMetadata), stage: person.stage }
            }

            const threadState = Object.fromEntries(next.threads.filter(thread => !thread.contactOnly).map(thread => [thread.key, {
                ...subset(thread, conversationMetadata),
                leadId: state.threads?.[thread.key]?.leadId ?? (
                    next.people[thread.id]?.dbId === thread.matchedLeadId ? null : next.people[thread.id]?.dbId ?? null
                ),
                drafts: thread.messages.filter(message => message[3] === 'local-preview'),
            }]))
            for (const [key, saved] of Object.entries(state.threads ?? {})) {
                if (!(key in threadState)) threadState[key] = saved
            }

            try {
                const result = await request('/data', {
                    revision, changes, state: { ...subset(next, peopleKeys), people: metadata, threads: threadState },
                    ...(newLead ? { newLead } : {}),
                })
                revision = result.revision
                for (const [id, events] of Object.entries(result.leadActivity ?? {})) {
                    leadActivity[id] = [...events, ...(leadActivity[id] ?? [])]
                }
                state.threads = threadState
                for (const person of result.changed) {
                    const sent = next.people.find(contact => contact.dbId === person.dbId)
                    baseline.set(person.dbId, { version: person.version, values: canonical(sent) })
                }
                if (result.newLead) {
                    const person = makePerson(result.newLead)
                    baseline.set(person.dbId, { version: person.version, values: canonical(person) })
                    state.threads[newLead.key] = { ...threadState[newLead.key], leadId: person.dbId }
                    return person
                }
                return null
            } catch (error) {
                if (!newLead || /reload|unavailable/i.test(error.message)) lockedError = error
                throw error
            }
        })
        pending = run.catch(() => {})
        return run
    }

    function updateEducationPathway(person, changes) {
        const run = pending.then(async () => {
            if (lockedError) throw lockedError
            const previous = baseline.get(person.dbId)
            const before = structuredClone(canonical(person))
            const { contact, activity } = await request('/contacts/' + person.dbId + '/education-pathway', {
                version: previous.version, ...changes,
            })
            const after = canonical(contact)
            pathwayUpdates.set(person.dbId, { before, after })
            baseline.set(person.dbId, { version: contact.version, values: after })
            Object.assign(person, subset(contact, ['educationProgram', 'portalData', 'work', 'serviceDefaults', 'requiredServices', 'version']))
            if (activity) leadActivity[person.dbId] = [activity, ...(leadActivity[person.dbId] ?? [])]
            return activity
        })
        pending = run.catch(() => {})
        return run
    }

    function saveContactProfile(person, section, input) {
        const run = pending.then(async () => {
            if (lockedError) throw lockedError
            const result = await request('/contacts/' + person.dbId + '/' + section, input)
            const previous = baseline.get(person.dbId)
            if (previous.version === result.previousVersion) {
                previous.version = result.version
                person.version = result.version
                if (section === 'personal-information' && Object.hasOwn(input.fields, 'residence_country')) {
                    const before = previous.values.details.country
                    const after = result.fields.residence_country ?? ''
                    countryUpdates.set(person.dbId, { before, after })
                    previous.values.details.country = after
                    if (person.details.country === before) person.details = { ...person.details, country: after }
                }
            }
            if (section === 'personal-information') {
                person.name = result.name
                const row = db.threads.find(thread => thread.contactOnly && thread.key === 'lead-' + person.dbId)
                if (row) row.name = result.name
            }
            if (result.activity) leadActivity[person.dbId] = [result.activity, ...(leadActivity[person.dbId] ?? [])]
            return result
        })
        pending = run.catch(() => {})
        return run
    }

    function addUnassignedLead(details) {
        const run = pending.then(async () => {
            if (lockedError) throw lockedError
            const { contact, activity } = await request('/unassigned-leads', details)
            const person = makePerson(contact)
            baseline.set(person.dbId, { version: person.version, values: canonical(person) })
            if (activity) leadActivity[person.dbId] = [activity]
            return person
        })
        pending = run.catch(() => {})
        return run
    }

    function recordContactActivity(id, result) {
        const history = leadActivity[id] ?? []
        if (result.activity && !history.some(event => event.id === result.activity.id)) {
            leadActivity[id] = [result.activity, ...history]
        }
        return result
    }

    return {
        db, stages: data.stages, save,
        personalLayouts: data.personalLayouts ?? {},
        // Keep scroll writes independent so another device's column choices survive.
        organizeScroll(view, onError) {
            const key = 'organize-scroll:' + view
            return {
                top: this.personalLayouts[key]?.top,
                save: top => {
                    const grid = { top }
                    this.personalLayouts[key] = grid
                    this.saveLayout(key, grid, true).catch(onError)
                },
            }
        },
        saveLayout(key, grid, keepalive = false) {
            const run = pending.then(() => request('/contact-layout', { key, grid }, keepalive))
            pending = run.catch(() => {})
            return run
        },
        saveProgramNote: async (lead, program, note) => {
            await pending
            const result = recordContactActivity(lead, await request('/leads/' + lead + '/program-notes/' + program, note))
            return { notes: result.notes, programNotes: result.programNotes }
        },
        summaries: (ids, groups) => pending.then(() => request('/contact-summaries', { ids, groups })),
        emailAccount: data.emailAccount,
        todayTasks: timezone => request('/tasks/today?timezone=' + encodeURIComponent(timezone)),
        completeTodayTask: (id, timezone) => request('/tasks/' + id + '/complete', { timezone }),
        emailActivity: data.emailActivity,
        educationHandoffStages: data.educationHandoffStages,
        educationPrograms: query => request('/education-programs?q=' + encodeURIComponent(query)),
        updateEducationPathway,
        manageContactFile: async (id, document, input) =>
            recordContactActivity(id, await request('/contacts/' + id + '/files/' + document, input)),
        reviewDocument: async (id, input) =>
            recordContactActivity(id, await request('/contacts/' + id + '/documents', input)),
        reviewSubmission: (id, kind, input) => pending.then(async () =>
            recordContactActivity(id, await request('/contacts/' + id + '/proposals/' + kind + '/review', input))),
        submitForVerification: (id, input) => pending.then(() => request('/contacts/' + id + '/proposals', input)),
        saveAgreementServices: (id, input) => pending.then(async () =>
            recordContactActivity(id, await request('/contacts/' + id + '/proposals/services', input))),
        recordPayment: (id, record, input) => pending.then(async () =>
            recordContactActivity(id, await request('/contacts/' + id + '/payments/' + record, input))),
        contactPayments: id => pending.then(() => request('/contacts/' + id + '/payments')),
        contactProposals: id => pending.then(() => request('/contacts/' + id + '/proposals')),
        contactFiles: id => pending.then(() => request('/contacts/' + id + '/files')),
        uploadContactFiles: async (id, files, batch, progress, signal) =>
            recordContactActivity(id, await uploadContactFiles(id, files, batch, progress, signal)),
        personalInformation: id => request('/contacts/' + id + '/personal-information'),
        assessment: (id, edit = false) => request('/contacts/' + id + '/assessment' + (edit ? '?edit=1' : '')),
        employmentFinances: id => request('/contacts/' + id + '/employment-finances'),
        saveEmploymentFinances: (person, input) => saveContactProfile(person, 'employment-finances', input),
        educationDetails: id => pending.then(() => request('/contacts/' + id + '/education-details')),
        saveEducationDetails: (person, input) => saveContactProfile(person, 'education-details', input),
        saveAssessment: (person, input) => saveContactProfile(person, 'assessment', input),
        savePersonalInformation: (person, input) => saveContactProfile(person, 'personal-information', input),
        leadActivity,
        addUnassignedLead,
        linkHighLevelAccount: () => request('/email-account/link', {}),
        checkEmailConnection: () => request('/email-account/connection'),
        disconnectGmail: () => request('/gmail/disconnect', {}),
        saveEmailAccount: input => request('/email-account', input),
        checkReplyAccess: () => request('/reply-access'),
        sendSocialReply: (key, message, requestId) => request('/messages/' + encodeURIComponent(key) + '/reply', { message, requestId }),
        messages: key => request('/messages/' + encodeURIComponent(key)),
        emails: id => request('/contacts/' + id + '/emails'),
        sendEmail: (id, input) => request('/contacts/' + id + '/emails', input),
    }
}
