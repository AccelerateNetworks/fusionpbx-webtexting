import { MessageData } from './global';
import { compareTimestampsDesc, toIsoUtcTimestamp } from './timestamps';

export interface SearchMessageHit {
    message_uuid: string;
    direction: string;
    from_number: string;
    to_number: string;
    group_uuid?: string | null;
    start_stamp: string;
    body: string;
}

export interface SearchMessagesResult {
    query: string;
    count: number;
    hasMore: boolean;
    messages: SearchMessageHit[];
}

export interface HighlightSegment {
    text: string;
    match: boolean;
}

/**
 * Splits `text` into literal non-HTML segments marking case-insensitive occurrences of `query`.
 * Rendered via Vue text interpolation + `<mark>` so there is zero `v-html` / XSS surface.
 */
export function buildHighlightSegments(text: string, query: string): HighlightSegment[] {
    const safeText = text ?? '';
    const trimmed = (query ?? '').trim();
    if (!safeText) {
        return [];
    }
    if (!trimmed) {
        return [{ text: safeText, match: false }];
    }

    const lowerText = safeText.toLowerCase();
    const lowerQuery = trimmed.toLowerCase();
    const segments: HighlightSegment[] = [];
    let cursor = 0;

    while (cursor < safeText.length) {
        const idx = lowerText.indexOf(lowerQuery, cursor);
        if (idx === -1) {
            segments.push({ text: safeText.slice(cursor), match: false });
            break;
        }
        if (idx > cursor) {
            segments.push({ text: safeText.slice(cursor, idx), match: false });
        }
        segments.push({ text: safeText.slice(idx, idx + trimmed.length), match: true });
        cursor = idx + trimmed.length;
    }

    return segments;
}

/**
 * Merges server DB search results with any already-loaded messages in the active conversation
 * (notably outbound group text CPIM messages whose text lives in `cpim.bodyText` rather than Postgres).
 */
export function mergeConversationSearchResults(
    serverHits: SearchMessageHit[],
    loadedMessages: MessageData[] | undefined,
    query: string,
): SearchMessageHit[] {
    const trimmed = (query ?? '').trim();
    const lowerQuery = trimmed.toLowerCase();
    const byId = new Map<string, SearchMessageHit>();

    for (const hit of serverHits || []) {
        if (!hit || !hit.message_uuid) {
            continue;
        }
        byId.set(hit.message_uuid, hit);
    }

    if (lowerQuery && Array.isArray(loadedMessages)) {
        for (const msg of loadedMessages) {
            if (!msg || !msg.id) {
                continue;
            }
            const candidateText =
                msg.cpim && typeof msg.cpim.bodyText === 'string' && msg.cpim.bodyText.length > 0
                    ? msg.cpim.bodyText
                    : msg.contentType !== 'message/cpim' && typeof msg.body === 'string'
                        ? msg.body
                        : '';
            if (!candidateText || !candidateText.toLowerCase().includes(lowerQuery)) {
                continue;
            }
            if (!byId.has(msg.id)) {
                byId.set(msg.id, {
                    message_uuid: msg.id,
                    direction: msg.direction,
                    from_number: msg.from,
                    to_number: msg.to,
                    group_uuid: msg.cpim?.headers?.['Group-UUID'] || msg.cpim?.headers?.['group-uuid'] || null,
                    start_stamp: toIsoUtcTimestamp(msg.timestamp),
                    body: candidateText,
                });
            }
        }
    }

    return Array.from(byId.values()).sort((a, b) =>
        compareTimestampsDesc(a.start_stamp, b.start_stamp),
    );
}

export const MIN_MESSAGE_SEARCH_LEN = 2;

export async function searchConversationMessages(params: {
    extensionUUID: string;
    query: string;
    remoteNumber?: string;
    groupUUID?: string;
    limit?: number;
    signal?: AbortSignal;
}): Promise<SearchMessagesResult> {
    const trimmed = (params.query ?? '').trim();
    if (trimmed.length < MIN_MESSAGE_SEARCH_LEN || !params.extensionUUID) {
        return { query: trimmed, count: 0, hasMore: false, messages: [] };
    }

    const qs = new URLSearchParams({
        extension_uuid: params.extensionUUID,
        query: trimmed,
    });
    if (params.groupUUID) {
        qs.set('group', params.groupUUID);
    } else if (params.remoteNumber) {
        qs.set('number', params.remoteNumber);
    }
    if (params.limit && params.limit > 0) {
        qs.set('limit', String(params.limit));
    }

    const resp = await fetch(`/app/webtexting/searchmessages.php?${qs.toString()}`, {
        signal: params.signal,
    });
    const contentType = resp.headers?.get?.('content-type') || '';
    if (contentType && !contentType.toLowerCase().includes('application/json')) {
        throw new Error('Session expired. Please reload the page.');
    }

    let data: any;
    try {
        data = await resp.json();
    } catch {
        throw new Error(
            resp.ok
                ? 'Session expired. Please reload the page.'
                : `Search failed (HTTP ${resp.status})`,
        );
    }
    if (!resp.ok) {
        throw new Error(data?.error || `Search failed (HTTP ${resp.status})`);
    }
    const messages = Array.isArray(data?.messages) ? data.messages : [];
    return {
        query: typeof data?.query === 'string' ? data.query : trimmed,
        count: typeof data?.count === 'number' ? data.count : messages.length,
        hasMore: Boolean(data?.hasMore),
        messages,
    };
}
