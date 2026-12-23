import { normalizeOutboundNumber } from './phoneSearch';

export interface ContactCardProfile {
    fullName: string;
    organization: string;
    title: string;
    phone: string;
    email: string;
    website: string;
    address: string;
    note: string;
}

const VCARD_STORAGE_PREFIX = 'webtexting:vcard:';
const VCARD_MIME_TYPES = new Set([
    'text/vcard',
    'text/x-vcard',
    'text/directory',
    'application/vcard',
]);

export function emptyContactCard(defaultPhone = ''): ContactCardProfile {
    return {
        fullName: '',
        organization: '',
        title: '',
        phone: defaultPhone,
        email: '',
        website: '',
        address: '',
        note: '',
    };
}

/**
 * Escapes RFC 2426 vCard 3.0 text property values (`\`, `;`, `,`, newlines)
 * and strips NUL/CR/control characters.
 */
export function escapeVCardValue(raw: string): string {
    return raw
        .replace(/\0/g, '')
        .replace(/\r\n/g, '\n')
        .replace(/\r/g, '\n')
        .replace(/[\x01-\x08\x0B\x0C\x0E-\x1F\x7F]/g, '')
        .replace(/\\/g, '\\\\')
        .replace(/;/g, '\\;')
        .replace(/,/g, '\\,')
        .replace(/\n/g, '\\n');
}

/**
 * Normalizes a website URL for vCard URL property. Only allows http(s) URLs.
 * Bare hostnames (including host:port like "example.com:8080") get prefixed with "https://".
 */
export function normalizeVCardWebsite(raw: string): string | null {
    const trimmed = raw.trim().replace(/[\r\n\0]/g, '');
    if (!trimmed) {
        return '';
    }
    let candidate = trimmed;
    if (!/^https?:\/\//i.test(trimmed)) {
        // Allow bare host:port (e.g. "example.com:8080/path") while rejecting explicit non-http schemes (e.g. "javascript:...", "ftp:...", "data:...")
        const looksLikeHostPort = /^[a-z0-9.-]+\.[a-z]{2,}:\d+(\/|$)/i.test(trimmed);
        const hasSchemePrefix = /^[a-z][a-z0-9+.-]*:/i.test(trimmed);
        if (hasSchemePrefix && !looksLikeHostPort) {
            return null;
        }
        candidate = `https://${trimmed}`;
    }
    try {
        const parsed = new URL(candidate);
        if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
            return null;
        }
        return parsed.toString().replace(/[\r\n\0]/g, '');
    } catch {
        return null;
    }
}

/**
 * Formats a phone number for vCard TEL: normalizes 10/11-digit NANP numbers to +E.164
 * (+1NXXNXXXXXX) while preserving international or short-code numbers cleanly.
 */
export function formatVCardPhone(raw: string): string {
    const trimmed = raw.trim();
    if (!trimmed) {
        return '';
    }
    const normalized = normalizeOutboundNumber(trimmed);
    if (normalized && normalized.length === 11 && normalized.startsWith('1')) {
        return `+${normalized}`;
    }
    return trimmed;
}

/**
 * Builds an RFC 2426 vCard 3.0 string (CRLF line endings) for universal MMS rendering on iOS & Android (#61).
 * Returns `{ ok: false, error }` if neither fullName nor organization is provided, or if website has a disallowed scheme.
 */
export function buildVCard30(
    profile: ContactCardProfile,
): { ok: true; vcard: string; filename: string } | { ok: false; error: string } {
    const fullName = (profile.fullName || '').trim();
    const org = (profile.organization || '').trim();
    const title = (profile.title || '').trim();
    const phone = formatVCardPhone(profile.phone || '');
    const email = (profile.email || '').trim();
    const address = (profile.address || '').trim();
    const note = (profile.note || '').trim();

    if (!fullName && !org) {
        return { ok: false, error: 'Please enter a name or company for your contact card.' };
    }

    const normalizedWebsite = normalizeVCardWebsite(profile.website || '');
    if (normalizedWebsite === null) {
        return { ok: false, error: 'Website must be a valid http:// or https:// URL.' };
    }

    const displayName = fullName || org;
    const nameParts = fullName ? fullName.split(/\s+/) : [];
    // Split on the last space so "Mary Ann Smith" -> first "Mary Ann", last "Smith"
    const firstName = nameParts.length > 1
        ? nameParts.slice(0, -1).join(' ')
        : (nameParts[0] || '');
    const lastName = nameParts.length > 1 ? nameParts[nameParts.length - 1] : '';

    const lines: string[] = [
        'BEGIN:VCARD',
        'VERSION:3.0',
        `N:${escapeVCardValue(lastName)};${escapeVCardValue(firstName)};;;`,
        `FN:${escapeVCardValue(displayName)}`,
    ];

    if (org) {
        lines.push(`ORG:${escapeVCardValue(org)}`);
    }
    if (!fullName && org) {
        // Hint for iOS Contacts to file company-only cards as a company
        lines.push('X-ABShowAs:COMPANY');
    }
    if (title) {
        lines.push(`TITLE:${escapeVCardValue(title)}`);
    }
    if (phone) {
        lines.push(`TEL;TYPE=WORK,VOICE:${escapeVCardValue(phone)}`);
    }
    if (email) {
        lines.push(`EMAIL;TYPE=INTERNET:${escapeVCardValue(email)}`);
    }
    if (normalizedWebsite) {
        // Emit URI raw (only CR/LF/NUL already stripped) — RFC 2426 URI values are not text-escaped
        lines.push(`URL:${normalizedWebsite}`);
    }
    if (address) {
        lines.push(`ADR;TYPE=WORK:;;${escapeVCardValue(address)};;;;`);
    }
    if (note) {
        lines.push(`NOTE:${escapeVCardValue(note)}`);
    }
    lines.push('END:VCARD');

    const slug = displayName
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 40) || 'contact';

    return {
        ok: true,
        vcard: lines.join('\r\n') + '\r\n',
        filename: `${slug}.vcf`,
    };
}

export function loadContactCard(extensionUUID: string | undefined, defaultPhone = ''): ContactCardProfile {
    const base = emptyContactCard(defaultPhone);
    if (!extensionUUID || typeof localStorage === 'undefined') {
        return base;
    }
    try {
        const raw = localStorage.getItem(`${VCARD_STORAGE_PREFIX}${extensionUUID}`);
        if (!raw) {
            return base;
        }
        const parsed = JSON.parse(raw);
        if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) {
            return base;
        }
        return {
            fullName: typeof parsed.fullName === 'string' ? parsed.fullName : '',
            organization: typeof parsed.organization === 'string' ? parsed.organization : '',
            title: typeof parsed.title === 'string' ? parsed.title : '',
            phone: typeof parsed.phone === 'string' && parsed.phone.trim() ? parsed.phone : defaultPhone,
            email: typeof parsed.email === 'string' ? parsed.email : '',
            website: typeof parsed.website === 'string' ? parsed.website : '',
            address: typeof parsed.address === 'string' ? parsed.address : '',
            note: typeof parsed.note === 'string' ? parsed.note : '',
        };
    } catch {
        return base;
    }
}

export function saveContactCard(extensionUUID: string | undefined, profile: ContactCardProfile): void {
    if (!extensionUUID || typeof localStorage === 'undefined') {
        return;
    }
    try {
        localStorage.setItem(`${VCARD_STORAGE_PREFIX}${extensionUUID}`, JSON.stringify(profile));
    } catch {
        // Ignore private-mode / quota errors cleanly
    }
}

/**
 * Strips MIME parameters (e.g. "; charset=utf-8") and lowercases the base media type.
 */
export function normalizeMediaType(contentType?: string | null): string {
    if (!contentType) {
        return '';
    }
    return contentType.split(';')[0].trim().toLowerCase();
}

export function isVCardAttachment(contentType?: string | null, urlOrFilename?: string | null): boolean {
    const baseType = normalizeMediaType(contentType);
    if (VCARD_MIME_TYPES.has(baseType)) {
        return true;
    }
    if (!urlOrFilename) {
        return false;
    }
    try {
        const pathname = urlOrFilename.includes('://') ? new URL(urlOrFilename).pathname : urlOrFilename;
        return pathname.toLowerCase().endsWith('.vcf');
    } catch {
        return urlOrFilename.split('?')[0].toLowerCase().endsWith('.vcf');
    }
}

/**
 * Validates that an attachment URL uses an allowed scheme (`http:`, `https:`, or optionally `blob:`
 * for optimistic local image previews). Blocks `javascript:`, `data:`, `vbscript:`, etc.
 */
export function sanitizeAttachmentUrl(raw?: string | null, allowBlob = false): string | null {
    if (!raw || typeof raw !== 'string') {
        return null;
    }
    const trimmed = raw.trim();
    if (!trimmed) {
        return null;
    }
    try {
        const parsed = new URL(trimmed);
        if (parsed.protocol === 'http:' || parsed.protocol === 'https:') {
            return trimmed;
        }
        if (allowBlob && parsed.protocol === 'blob:') {
            return trimmed;
        }
        return null;
    } catch {
        return null;
    }
}

/**
 * Extracts a clean display filename from an attachment URL (e.g. "jane-doe.vcf"),
 * or null if unavailable.
 */
export function extractAttachmentFilename(rawUrl?: string | null): string | null {
    if (!rawUrl || typeof rawUrl !== 'string') {
        return null;
    }
    try {
        const pathname = rawUrl.includes('://') ? new URL(rawUrl).pathname : rawUrl.split('?')[0];
        const seg = pathname.split('/').filter(Boolean).pop();
        if (!seg) {
            return null;
        }
        const decoded = decodeURIComponent(seg).trim();
        return decoded || null;
    } catch {
        return null;
    }
}
