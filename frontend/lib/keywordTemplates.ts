export const TEMPLATE_TYPE_QUICK_RESPONSE = 'Quick Response';
export const TEMPLATE_TYPE_KEYWORD_AUTO_RESPONSE = 'Keyword Auto-Response';
export const MAX_KEYWORD_LEN = 64;
export const MAX_KEYWORDS_PER_RULE = 20;

export interface KeywordPreset {
    id: string;
    label: string;
    templateName: string;
    keywords: string;
    category: string;
    description: string;
    body: string;
}

export const KEYWORD_AUTO_RESPONSE_PRESETS: KeywordPreset[] = [
    {
        id: 'stop',
        label: 'STOP (Opt-Out)',
        templateName: 'STOP Auto-Response',
        keywords: 'STOP, UNSUBSCRIBE',
        category: 'Compliance',
        description: 'Automated acknowledgement when a recipient texts STOP or UNSUBSCRIBE.',
        body: 'Your opt-out request has been received. A team member will ensure you are removed from further text messages. Reply HELP for assistance.',
    },
    {
        id: 'help',
        label: 'HELP',
        templateName: 'HELP Auto-Response',
        keywords: 'HELP',
        category: 'Compliance',
        description: 'Automated support instructions when a recipient texts HELP.',
        body: 'For assistance, please reply with your question or call this number directly. Msg & data rates may apply. Reply STOP to request opt-out.',
    },
    {
        id: 'info',
        label: 'INFO',
        templateName: 'INFO Auto-Response',
        keywords: 'INFO',
        category: 'Compliance',
        description: 'Automated informational reply when a recipient texts INFO.',
        body: 'Thank you for reaching out. Reply with your question or call this number for more information. Reply HELP for support or STOP to request opt-out.',
    },
    {
        id: 'start',
        label: 'START (Opt-In)',
        templateName: 'START Auto-Response',
        keywords: 'START, UNSTOP',
        category: 'Compliance',
        description: 'Automated acknowledgement when a recipient texts START or UNSTOP.',
        body: 'Your opt-in request has been received. Reply with your message anytime, or reply HELP for assistance and STOP to opt out.',
    },
];

export function isKeywordAutoResponseType(templateType: unknown): boolean {
    return typeof templateType === 'string' &&
        templateType.trim().toLowerCase() === TEMPLATE_TYPE_KEYWORD_AUTO_RESPONSE.toLowerCase();
}

export function normalizeTriggerKeyword(raw: string): string {
    if (typeof raw !== 'string' || /[\r\n\0]/.test(raw)) {
        return '';
    }
    const trimmed = raw.trim();
    if (!trimmed) {
        return '';
    }
    const stripped = trimmed.replace(/[!?.:,;]+$/u, '').trim().replace(/\s+/gu, ' ');
    if (!stripped || Array.from(stripped).length > MAX_KEYWORD_LEN) {
        return '';
    }
    return stripped.toUpperCase();
}

export function parseTriggerKeywords(raw: string): string[] {
    if (typeof raw !== 'string' || !raw.trim() || raw.includes('\0')) {
        return [];
    }
    const seen = new Set<string>();
    const out: string[] = [];
    for (const part of raw.split(/[,;\r\n]+/)) {
        const norm = normalizeTriggerKeyword(part);
        if (!norm || seen.has(norm)) {
            continue;
        }
        seen.add(norm);
        out.push(norm);
        if (out.length >= MAX_KEYWORDS_PER_RULE) {
            break;
        }
    }
    return out;
}

export function formatTriggerKeywords(raw: string): string {
    return parseTriggerKeywords(raw).join(', ');
}

export function bodyMatchesAnyKeyword(body: string, keywords: string[]): boolean {
    const normBody = normalizeTriggerKeyword(body);
    if (!normBody) {
        return false;
    }
    return keywords.includes(normBody);
}
