/** The same signed, decimal or scientific reading used on the server for uncertainty and limits. */
export function readingNumber(value) {
    if (typeof value !== 'string' && typeof value !== 'number') return null
    const text = String(value).trim().replace('−', '-').replace(',', '.')
    if (text.length > 100 || !/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d{1,2})?$/i.test(text)) return null
    return Number(text)
}

/**
 * Whether a numeric result lies outside its reference interval. Text results
 * (qualitative, "< 1") and missing limits are never flagged.
 *
 * @param {string|number|null} value
 * @param {string|number|null} minimum
 * @param {string|number|null} maximum
 */
export function isOutsideReference(value, minimum, maximum) {
    const number = readingNumber(value)
    const min = readingNumber(minimum)
    const max = readingNumber(maximum)

    return number !== null && ((min !== null && number < min) || (max !== null && number > max))
}
