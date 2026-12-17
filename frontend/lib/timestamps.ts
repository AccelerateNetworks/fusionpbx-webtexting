import moment, { Moment } from 'moment';

export type TimestampInput = string | number | Date | Moment | null | undefined;

// Matches Postgres/SQL timestamps with optional fractional seconds and optional timezone offset
const SQL_TIMESTAMP_WITH_TZ = /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}(?::?\d{2})?)$/i;
const SQL_TIMESTAMP_NO_TZ = /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?$/;

/**
 * Parses ISO-8601, Postgres UTC strings, RFC 2822 strings, Dates, epoch ms,
 * or Moment objects into a valid UTC Moment, returning `null` if invalid.
 */
export function parseUtcTimestamp(input: TimestampInput): Moment | null {
    if (input === null || input === undefined) {
        return null;
    }
    if (moment.isMoment(input)) {
        const cloned = input.clone().utc();
        return cloned.isValid() ? cloned : null;
    }
    if (input instanceof Date) {
        const m = moment.utc(input.getTime());
        return m.isValid() ? m : null;
    }
    if (typeof input === 'number') {
        if (!Number.isFinite(input)) {
            return null;
        }
        const m = moment.utc(input);
        return m.isValid() ? m : null;
    }
    if (typeof input === 'string') {
        const trimmed = input.trim();
        if (trimmed === '') {
            return null;
        }
        if (SQL_TIMESTAMP_WITH_TZ.test(trimmed)) {
            // Normalize space separator and short Postgres offset (+00 -> +00:00) for ISO parsing
            let iso = trimmed.replace(' ', 'T');
            if (/[+-]\d{2}$/.test(iso)) {
                iso += ':00';
            }
            const m = moment.utc(iso, moment.ISO_8601);
            if (m.isValid()) {
                return m;
            }
        }
        if (SQL_TIMESTAMP_NO_TZ.test(trimmed)) {
            const iso = trimmed.replace(' ', 'T') + 'Z';
            const m = moment.utc(iso, moment.ISO_8601);
            if (m.isValid()) {
                return m;
            }
        }
        // Fallback for RFC 2822 or Date.toString() strings via native Date.parse
        const nativeMs = Date.parse(trimmed);
        if (!Number.isNaN(nativeMs)) {
            const m = moment.utc(nativeMs);
            if (m.isValid()) {
                return m;
            }
        }
    }
    return null;
}

/**
 * Converts any timestamp input into a canonical UTC ISO-8601 string,
 * falling back to `now` when invalid so previews never store invalid strings.
 */
export function toIsoUtcTimestamp(input: TimestampInput, fallbackNowMs: number = Date.now()): string {
    const parsed = parseUtcTimestamp(input);
    if (parsed) {
        return parsed.toISOString();
    }
    return moment.utc(fallbackNowMs).toISOString();
}

/**
 * Formats a sidebar thread preview timestamp for display:
 * - Never returns "Invalid date" (returns "" if missing/unparseable)
 * - Returns "now" for timestamps less than 60 seconds old (including small clock skew)
 * - Returns relative time (e.g. "2 minutes ago", "an hour ago") at >= 60 seconds
 */
export function formatPreviewTimestamp(input: TimestampInput, nowMs: number = Date.now()): string {
    const parsed = parseUtcTimestamp(input);
    if (!parsed) {
        return '';
    }
    const diffSeconds = Math.floor((nowMs - parsed.valueOf()) / 1000);
    if (diffSeconds < 60) {
        return 'now';
    }
    return parsed.from(moment.utc(nowMs));
}

/**
 * Safe descending comparator for sorting ThreadPreview entries newest-first.
 * Invalid/missing timestamps sort to the bottom instead of returning NaN.
 */
export function compareTimestampsDesc(a: TimestampInput, b: TimestampInput): number {
    const ma = parseUtcTimestamp(a);
    const mb = parseUtcTimestamp(b);
    const aMs = ma ? ma.valueOf() : -Infinity;
    const bMs = mb ? mb.valueOf() : -Infinity;
    if (aMs === bMs) {
        return 0;
    }
    return bMs - aMs;
}
