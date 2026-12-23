/**
 * Phone number & search query normalization helpers for WebTexting.
 *
 * Keeps search/outbound rules aligned with server-side `Canonical::wire`:
 * - 10-digit valid NANP -> 11-digit `1NXXNXXXXXX`
 * - 11-digit valid NANP -> `1NXXNXXXXXX`
 * - 5- or 6-digit short codes -> preserved verbatim
 */

const INVISIBLE_FORMAT_CHARS = /[\u200B-\u200F\u202A-\u202E\u2066-\u2069\uFEFF]/g;
const UNICODE_DASHES = /[\u2010-\u2015\u2212]/g;
const PHONE_LIKE_PATTERN = /^[\d\s\-()+.]+$/;
const NANP_10_PATTERN = /^[2-9]\d{2}[2-9]\d{6}$/;
const NANP_11_PATTERN = /^1[2-9]\d{2}[2-9]\d{6}$/;

function sanitizePhoneDecorations(raw: string): string {
    return raw
        .replace(INVISIBLE_FORMAT_CHARS, '')
        .replace(/\u00A0/g, ' ')
        .replace(UNICODE_DASHES, '-')
        .trim();
}

/**
 * Strips formatting characters (spaces, dashes, parens, plus, dots, iOS bidi marks)
 * when the search input looks like a phone number, while leaving name/text queries
 * untouched (aside from trimming surrounding whitespace).
 */
export function normalizeSearchQuery(raw: string | null | undefined): string {
    if (typeof raw !== 'string') {
        return '';
    }
    const cleaned = sanitizePhoneDecorations(raw);
    if (cleaned === '') {
        return '';
    }
    if (PHONE_LIKE_PATTERN.test(cleaned) && /\d/.test(cleaned)) {
        return cleaned.replace(/\D/g, '');
    }
    return raw.trim();
}

export interface FilterablePreview {
    displayName?: string | null;
    remoteNumber?: string | null;
    groupMembers?: Array<string> | null;
}

/**
 * Matches a thread preview against the user's search filter, supporting both
 * formatted phone numbers (e.g. "(206) 858-8757") and contact/group names.
 */
export function previewMatchesFilter(
    key: string,
    preview: FilterablePreview | null | undefined,
    filterString: string | null | undefined,
): boolean {
    if (!preview || preview.displayName == null) {
        return false;
    }
    const normalized = normalizeSearchQuery(filterString);
    if (normalized === '') {
        return true;
    }

    const lowerFilter = normalized.toLowerCase();
    if (preview.displayName.toLowerCase().includes(lowerFilter)) {
        return true;
    }
    // Only match against map key for solo number threads (avoid random matches inside group UUIDs)
    if (preview.remoteNumber && key && key.toLowerCase().includes(lowerFilter)) {
        return true;
    }
    if (preview.remoteNumber && preview.remoteNumber.toLowerCase().includes(lowerFilter)) {
        return true;
    }
    if (Array.isArray(preview.groupMembers)) {
        for (const member of preview.groupMembers) {
            if (typeof member === 'string' && member.toLowerCase().includes(lowerFilter)) {
                return true;
            }
        }
    }

    if (/^\d+$/.test(normalized)) {
        // Avoid matching random digits inside group UUID keys
        const keyDigits = preview.remoteNumber ? (key || '').replace(/\D/g, '') : '';
        const remoteDigits = (preview.remoteNumber || '').replace(/\D/g, '');
        const nameDigits = preview.displayName.replace(/\D/g, '');
        if (
            (keyDigits && keyDigits.includes(normalized)) ||
            (remoteDigits && remoteDigits.includes(normalized)) ||
            (nameDigits && nameDigits.includes(normalized))
        ) {
            return true;
        }
    }

    return false;
}

/**
 * Validates and canonicalizes an outbound SMS destination:
 * - 5- or 6-digit short codes (no leading '+') -> returned as 5-6 digits
 * - 10-digit valid NANP (no leading '+') -> normalized to `1NXXNXXXXXX`
 * - 11-digit valid NANP (optional leading '+') -> normalized to `1NXXNXXXXXX`
 * - Everything else -> `null`
 */
export function normalizeOutboundNumber(raw: string | number | null | undefined): string | null {
    if (raw === null || raw === undefined) {
        return null;
    }
    const trimmed = sanitizePhoneDecorations(String(raw));
    if (trimmed === '' || !PHONE_LIKE_PATTERN.test(trimmed)) {
        return null;
    }
    // Reject stray '+' anywhere after index 0
    if (trimmed.slice(1).includes('+')) {
        return null;
    }

    const hasPlus = trimmed.startsWith('+');
    const digits = trimmed.replace(/\D/g, '');
    if (digits === '') {
        return null;
    }

    if (!hasPlus && (digits.length === 5 || digits.length === 6)) {
        return digits;
    }
    if (!hasPlus && digits.length === 10 && NANP_10_PATTERN.test(digits)) {
        return '1' + digits;
    }
    if (digits.length === 11 && NANP_11_PATTERN.test(digits)) {
        return digits;
    }

    return null;
}

/**
 * Normalizes a candidate group MMS recipient. Unlike 1:1 SMS, carrier group MMS
 * requires valid 10/11-digit NANP numbers (5/6-digit short codes cannot join groups).
 */
export function normalizeGroupRecipient(raw: string | number | null | undefined): string | null {
    const normalized = normalizeOutboundNumber(raw);
    if (!normalized || normalized.length !== 11) {
        return null;
    }
    return normalized;
}

/**
 * Deduplicates and normalizes a list of group recipients, optionally excluding the user's own number.
 */
export function collectUniqueGroupRecipients(
    entries: Array<string>,
    ownNumber?: string | null,
): string[] {
    const ownCanon = ownNumber ? normalizeOutboundNumber(ownNumber) : null;
    const seen = new Set<string>();
    const out: string[] = [];
    for (const entry of entries) {
        const canon = normalizeGroupRecipient(entry);
        if (!canon || canon === ownCanon || seen.has(canon)) {
            continue;
        }
        seen.add(canon);
        out.push(canon);
    }
    return out;
}
