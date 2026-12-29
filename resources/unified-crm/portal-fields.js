export const portalNames = ['Education', 'Immigration', 'English', 'Accommodation']
const keys = ['education', 'immigration', 'english', 'accommodation']

const catalogs = [
    [
        ['stage', 'Education stage', 'stage'],
        ['school', 'School', 'select', ['Auckland Institute', 'Harbour College', 'Southern Polytechnic']],
        ['course', 'Preferred course', 'select', ['Nursing', 'Business', 'IT']],
        ['intake', 'Intake date', 'date'],
    ],
    [
        ['stage', 'Immigration case stage', 'stage'],
        ['visa', 'Visa type', 'select', ['Student visa', 'Work visa', 'Visitor visa']],
        ['priority', 'Case priority', 'select', ['Standard', 'High', 'Urgent']],
        ['lodged', 'Lodgement date', 'date'],
    ],
    [
        ['stage', 'English stage', 'stage'],
        ['test', 'English test', 'select', ['PTE Academic', 'IELTS Academic']],
        ['score', 'Overall score', 'number'],
        ['class', 'Class enrolment', 'select', ['Morning review', 'Evening review', 'Weekend review']],
    ],
    [
        ['stage', 'Accommodation stage', 'stage'],
        ['property', 'Property', 'select', ['Kauri House', 'Harbour View', 'Campus Lodge']],
        ['tenancy', 'Tenancy status', 'select', ['Pending', 'Active', 'Notice given']],
        ['start', 'Contract start', 'date'],
        ['end', 'Contract end', 'date'],
    ],
]

export function portalFieldCatalog(stages, customFields, workspace, connected = false) {
    const remoteChoices = { priority: ['urgent', 'high', 'medium', 'low', 'done'] }
    const persistedKeys = [['stage', 'school', 'course', 'intake'], ['stage', 'visa', 'priority', 'lodged'], ['stage', 'test', 'score'], ['stage']]
    const builtIn = (catalogs[workspace] ?? []).filter(([key]) => !connected || persistedKeys[workspace].includes(key)).map(([key, label, type, choices]) => ({
        portal: workspace, sourceKey: key, isStage: type === 'stage',
        key: keys[workspace] + '.' + key, label, group: portalNames[workspace],
        type: type === 'stage' ? 'select' : connected && (key === 'intake' || type === 'select' && !remoteChoices[key]) ? 'text' : type,
        choices: type === 'stage' ? stages[workspace] : connected ? remoteChoices[key] : choices,
        value: person => type === 'stage' ? stages[workspace][person.work[workspace]] : person.portalData?.[workspace]?.[key],
    }))
    return [...builtIn, ...customFields.map(field => ({
        ...field, custom: true, value: person => person.customFieldValues?.[field.key],
    }))]
}

export function seedPortalFields(db) {
    if (db.portalFieldSamplesAdded) return
    const demoNames = new Set(['Isabel Reyes','James Chen','Alyssa Santos','Hana Park','Oliver Cruz','Marco Diaz',
        'Nina Villanueva','Ethan Navarro','Mei Tan','Camille Mendoza','Noah Sy','Tessa Ramos','Hugo Park','Lea Bautista',
        'Diego Aquino','Rina Koh','Lucas Dizon','Ella Fernandez','Ash Lee','Jules Cruz','Mika Reyes','Rafael Mateo','Serena Lim'])
    db.people.forEach((person, index) => {
        if (!demoNames.has(person.name)) return
        const choice = index % 3
        person.portalData ??= {}
        for (const [portal, stage] of Object.entries(person.work)) {
            const group = catalogs[portal]
            if (!group) continue
            let sample
            switch (portal) {
                case '0':
                    sample = { school: group[1][3][choice], course: group[2][3][choice],
                        intake: ['2027-02-15','2027-07-19','2027-10-04'][choice] }
                    break
                case '1':
                    sample = { visa: group[1][3][choice], priority: group[2][3][choice],
                        lodged: stage >= 3 ? '2026-12-' + String(10 + index % 12).padStart(2, '0') : '' }
                    break
                case '2':
                    sample = { test: choice === 1 ? 'IELTS Academic' : 'PTE Academic',
                        score: choice === 1 ? 6.5 + (index % 3) / 2 : 48 + index % 27,
                        class: group[3][3][choice] }
                    break
                case '3':
                    sample = { property: group[1][3][choice], tenancy: stage >= 3 ? 'Active' : 'Pending',
                        start: stage >= 2 ? '2026-12-15' : '', end: stage >= 2 ? '2027-06-15' : '' }
                    break
            }
            person.portalData[portal] = { ...sample, ...person.portalData[portal] }
        }
    })
    db.portalFieldSamplesAdded = true
}

export function convertCustomFieldValue(value, destination) {
    const parts = (Array.isArray(value) ? value : [value]).filter(item => item != null && item !== '').map(String)
    if (!parts.length) return { value: destination.type === 'multi-select' ? [] : '' }
    if (destination.type === 'multi-select') {
        if (!parts.every(item => destination.choices.includes(item))) return { error: 'Add the existing values as options first.' }
        return { value: [...new Set(parts)] }
    }
    if (destination.type === 'text') {
        const text = parts.join(', ')
        return text.length <= 240 ? { value: text } : { error: 'The converted text exceeds the field length.' }
    }
    if (parts.length > 1) return { error: 'This contact has multiple selections. Keep one value before converting.' }
    const text = parts[0].trim()
    if (destination.type === 'number') {
        const number = Number(text)
        if (!/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d+)?$/i.test(text) || !Number.isFinite(number)) {
            return { error: 'This value cannot be converted to a number.' }
        }
        return { value: String(number) }
    }
    if (destination.type === 'date') {
        const date = new Date(text + 'T00:00:00Z')
        if (!/^\d{4}-\d{2}-\d{2}$/.test(text) || !Number.isFinite(date.valueOf()) || date.toISOString().slice(0, 10) !== text) {
            return { error: 'This value needs a valid date in YYYY-MM-DD format.' }
        }
        return { value: text }
    }
    if (!destination.choices.includes(parts[0])) return { error: 'Add this existing value as a dropdown option first.' }
    return { value: parts[0] }
}
