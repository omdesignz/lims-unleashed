/**
 * Whether a numeric result lies outside its reference interval. Text results
 * (qualitative, "< 1") and missing limits are never flagged.
 *
 * @param {string|number|null} value
 * @param {string|number|null} minimum
 * @param {string|number|null} maximum
 */
export function isOutsideReference(value, minimum, maximum) {
    const number = typeof value === 'number' ? value : Number(String(value ?? '').trim().replace(',', '.'))

    if (String(value ?? '').trim() === '' || !Number.isFinite(number)) {
        return false
    }

    const limit = (raw) => (raw === null || raw === undefined || String(raw).trim() === '' ? null : Number(String(raw).replace(',', '.')))
    const min = limit(minimum)
    const max = limit(maximum)

    return (min !== null && Number.isFinite(min) && number < min) || (max !== null && Number.isFinite(max) && number > max)
}
