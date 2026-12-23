/**
 * Due dates are calendar days ("2026-12-30") with no time zone. new Date()
 * reads those as midnight UTC, which is still the evening of Dec 29 in
 * Houston — so read them as local midnight instead. Anything with a time
 * passes through unchanged.
 */
export function parseDate(value) {
    return new Date(/^\d{4}-\d{2}-\d{2}$/.test(value) ? `${value}T00:00:00` : value);
}
