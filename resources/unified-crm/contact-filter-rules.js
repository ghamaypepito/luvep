export const emptyOperators = ['is empty', 'is not empty']

export function activeConditions(conditions = []) {
    return conditions.filter(rule => emptyOperators.includes(rule.operator) || String(rule.value ?? '').trim())
}

export function matchesFilters(data, grid, fields = []) {
    const conditions = activeConditions(grid.conditions)
    if (!conditions.length) return true
    const matches = conditions.map(({ field, operator, value }) => {
        const values = (data[field] ?? []).filter(Boolean).map(item => item.toLowerCase())
        const search = String(value ?? '').trim().toLowerCase()
        const type = fields.find(option => option.key === field)?.type
        const operand = input => type === 'number' ? Number(input) : input
        switch (operator) {
            case 'greater than':
            case 'is after': return values.some(item => operand(item) > operand(search))
            case 'less than':
            case 'is before': return values.some(item => operand(item) < operand(search))
            case 'is': return values.includes(search)
            case 'is not': return !values.includes(search)
            case 'is empty': return values.length === 0
            case 'is not empty': return values.length > 0
            case 'does not contain': return !values.some(item => item.includes(search))
            default: return values.some(item => item.includes(search))
        }
    })
    return grid.logic === 'any' ? matches.some(Boolean) : matches.every(Boolean)
}
