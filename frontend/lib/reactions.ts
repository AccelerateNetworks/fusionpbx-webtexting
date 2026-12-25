import { MessageData } from './global';

export interface ParsedReaction {
    action: 'add' | 'remove';
    emoji: string;
    label: string;
    targetKind: 'text' | 'media';
    targetText: string;
    isTruncated: boolean;
}

export interface ReactionSummary {
    emoji: string;
    count: number;
    senders: string[];
    tooltip: string;
}

export interface DecoratedMessage {
    message: MessageData;
    reactions: readonly ReactionSummary[];
}

export interface ReactionResolution {
    items: DecoratedMessage[];
    /** Maps a collapsed reaction message's id -> the visible target message's id (for search jump, #67 + #38). */
    collapsedTargetById: Map<string, string>;
}

const EMPTY_REACTIONS: readonly ReactionSummary[] = Object.freeze([]);
const MAX_MEDIA_LOOKBACK = 25;

// Strip invisible directional/zero-width padding used by Google Messages SMS fallback reactions
// (NEVER strip U+200D ZWJ, which is required for compound emojis like 👨‍👩‍👧‍👦 and ❤️‍🔥).
const INVISIBLE_PADDING_REGEX = /[\u200B\u200E\u200F\u2060\uFEFF]/g;

const IOS_ADD_PREFIXES: Array<{ regex: RegExp; emoji: string; label: string }> = [
    { regex: /^Liked\s+(.+)$/s, emoji: '👍', label: 'Liked' },
    { regex: /^Loved\s+(.+)$/s, emoji: '❤️', label: 'Loved' },
    { regex: /^Disliked\s+(.+)$/s, emoji: '👎', label: 'Disliked' },
    { regex: /^Laughed at\s+(.+)$/s, emoji: '😂', label: 'Laughed at' },
    { regex: /^Emphasized\s+(.+)$/s, emoji: '‼️', label: 'Emphasized' },
    { regex: /^Questioned\s+(.+)$/s, emoji: '❓', label: 'Questioned' },
];

const IOS_REMOVE_PREFIXES: Array<{ regex: RegExp; emoji: string; label: string }> = [
    { regex: /^Removed a like from\s+(.+)$/s, emoji: '👍', label: 'Removed like' },
    { regex: /^Removed a (?:heart|love) from\s+(.+)$/s, emoji: '❤️', label: 'Removed heart' },
    { regex: /^Removed a dislike from\s+(.+)$/s, emoji: '👎', label: 'Removed dislike' },
    { regex: /^Removed a laugh from\s+(.+)$/s, emoji: '😂', label: 'Removed laugh' },
    // Fable MF2: iOS sends "Removed an exclamation from" (also accept "emphasis")
    { regex: /^Removed an (?:exclamation|emphasis) from\s+(.+)$/s, emoji: '‼️', label: 'Removed exclamation' },
    { regex: /^Removed a question(?: mark)? from\s+(.+)$/s, emoji: '❓', label: 'Removed question' },
];

// Matches a single emoji cluster:
// - Regional indicator flag pairs (e.g. 🇺🇸)
// - Extended pictographs with optional variation selectors, skin-tone modifiers, or ZWJ sequences (excluding ©/®/™)
// - Keycap sequences (e.g. 1️⃣)
const EMOJI_TOKEN_PATTERN = '(?:\\p{Regional_Indicator}{2}|(?![©®™])\\p{Extended_Pictographic}(?:\\uFE0F|\\u200D\\p{Extended_Pictographic}|[\\u{1F3FB}-\\u{1F3FF}])*|[#*0-9]\\uFE0F?\\u20E3)';
const IOS_18_REACTED_REGEX = new RegExp(`^Reacted\\s+(${EMOJI_TOKEN_PATTERN})\\s+to\\s+(.+)$`, 'su');
const IOS_18_REMOVED_REGEX = new RegExp(`^Removed\\s+(${EMOJI_TOKEN_PATTERN})\\s+from\\s+(.+)$`, 'su');
const ANDROID_TO_REGEX = new RegExp(`^(${EMOJI_TOKEN_PATTERN})\\s+to\\s+(.+)$`, 'su');

const MEDIA_TARGET_PHRASES = new Set([
    'an image',
    'a photo',
    'a picture',
    'a video',
    'a movie',
    'an audio message',
    'a voice message',
    'a sticker',
    'an attachment',
    'a file',
]);

function stripInvisiblePadding(raw: string): string {
    return raw.replace(INVISIBLE_PADDING_REGEX, '');
}

function normalizeEmojiKey(emoji: string): string {
    // Normalize variation selector U+FE0F so bare ❤ and ❤️ compare & group identically
    return emoji.replace(/\uFE0F/g, '');
}

function normalizeTextForMatch(raw: string): string {
    return stripInvisiblePadding(raw).replace(/\r\n/g, '\n').replace(/\s+/g, ' ').trim();
}

function parseTargetPhrase(rawTarget: string): { kind: 'text' | 'media'; text: string; isTruncated: boolean } | null {
    const trimmed = stripInvisiblePadding(rawTarget).trim();
    if (!trimmed) {
        return null;
    }

    // Quoted text: curly quotes “...” or ASCII straight quotes "..."
    const curly = trimmed.match(/^“([\s\S]+)”$/);
    const straight = !curly ? trimmed.match(/^"([\s\S]+)"$/) : null;
    const quoted = curly ? curly[1] : straight ? straight[1] : null;
    if (quoted !== null) {
        let inner = normalizeTextForMatch(quoted);
        if (!inner) {
            return null;
        }
        let isTruncated = false;
        if (inner.endsWith('…')) {
            isTruncated = true;
            inner = inner.slice(0, -1).trim();
        } else if (inner.endsWith('...')) {
            isTruncated = true;
            inner = inner.slice(0, -3).trim();
        }
        if (!inner) {
            return null;
        }
        return { kind: 'text', text: inner, isTruncated };
    }

    // Unquoted media reference ("an image", "a photo", "a video", etc.)
    const lower = trimmed.toLowerCase();
    if (MEDIA_TARGET_PHRASES.has(lower)) {
        return { kind: 'media', text: lower, isTruncated: false };
    }

    return null;
}

/**
 * Parses an SMS/MMS reaction message emitted by iOS Tapbacks, iOS 18+ emoji reactions,
 * or Android Google Messages (including zero-width padded fallback strings).
 * Returns null for regular messages.
 */
export function parseSmsReaction(rawBody: string | null | undefined): ParsedReaction | null {
    if (!rawBody || typeof rawBody !== 'string') {
        return null;
    }
    const text = stripInvisiblePadding(rawBody).trim();
    if (!text) {
        return null;
    }

    for (const def of IOS_ADD_PREFIXES) {
        const m = text.match(def.regex);
        if (m) {
            const target = parseTargetPhrase(m[1]);
            if (target) {
                return {
                    action: 'add',
                    emoji: def.emoji,
                    label: def.label,
                    targetKind: target.kind,
                    targetText: target.text,
                    isTruncated: target.isTruncated,
                };
            }
        }
    }

    for (const def of IOS_REMOVE_PREFIXES) {
        const m = text.match(def.regex);
        if (m) {
            const target = parseTargetPhrase(m[1]);
            if (target) {
                return {
                    action: 'remove',
                    emoji: def.emoji,
                    label: def.label,
                    targetKind: target.kind,
                    targetText: target.text,
                    isTruncated: target.isTruncated,
                };
            }
        }
    }

    const ios18Add = text.match(IOS_18_REACTED_REGEX);
    if (ios18Add) {
        const target = parseTargetPhrase(ios18Add[2]);
        if (target) {
            return {
                action: 'add',
                emoji: ios18Add[1],
                label: 'Reacted',
                targetKind: target.kind,
                targetText: target.text,
                isTruncated: target.isTruncated,
            };
        }
    }

    const ios18Remove = text.match(IOS_18_REMOVED_REGEX);
    if (ios18Remove) {
        const target = parseTargetPhrase(ios18Remove[2]);
        if (target) {
            return {
                action: 'remove',
                emoji: ios18Remove[1],
                label: 'Removed reaction',
                targetKind: target.kind,
                targetText: target.text,
                isTruncated: target.isTruncated,
            };
        }
    }

    const androidAdd = text.match(ANDROID_TO_REGEX);
    if (androidAdd) {
        const target = parseTargetPhrase(androidAdd[2]);
        if (target) {
            return {
                action: 'add',
                emoji: androidAdd[1],
                label: 'Reacted',
                targetKind: target.kind,
                targetText: target.text,
                isTruncated: target.isTruncated,
            };
        }
    }

    return null;
}

export function extractMessageTextForReaction(msg: MessageData | null | undefined): string {
    if (!msg) {
        return '';
    }
    if (msg.cpim) {
        if (typeof msg.cpim.bodyText === 'string' && msg.cpim.bodyText) {
            return msg.cpim.bodyText;
        }
        return '';
    }
    if (typeof msg.body === 'string' && msg.body) {
        return msg.body;
    }
    const fallback = (msg as any).message;
    return typeof fallback === 'string' ? fallback : '';
}

function isMediaMessage(msg: MessageData | null | undefined): boolean {
    if (!msg || !msg.cpim) {
        return false;
    }
    const ct = (msg.cpim.fileContentType || '').toLowerCase();
    // Legacy MMS text files have fileURL + text/plain — they are text, not media!
    if (ct.startsWith('text/plain')) {
        return false;
    }
    if (msg.cpim.fileURL || msg.cpim.previewURL) {
        return true;
    }
    return ct !== '';
}

function findReactionTargetIndex(
    messages: MessageData[],
    collapsedIndices: Set<number>,
    beforeIndex: number,
    reaction: ParsedReaction,
): number {
    if (reaction.targetKind === 'media') {
        const minIdx = Math.max(0, beforeIndex - MAX_MEDIA_LOOKBACK);
        for (let j = beforeIndex - 1; j >= minIdx; j--) {
            if (collapsedIndices.has(j)) {
                continue;
            }
            if (isMediaMessage(messages[j])) {
                return j;
            }
        }
        return -1;
    }

    // First pass: exact normalized text match (newest prior message wins)
    for (let j = beforeIndex - 1; j >= 0; j--) {
        if (collapsedIndices.has(j)) {
            continue;
        }
        const candidate = normalizeTextForMatch(extractMessageTextForReaction(messages[j]));
        if (!candidate) {
            continue;
        }
        if (candidate === reaction.targetText) {
            return j;
        }
    }

    // Second pass: prefix match for truncated quotes ending in … or ...
    if (reaction.isTruncated && reaction.targetText.length >= 3) {
        for (let j = beforeIndex - 1; j >= 0; j--) {
            if (collapsedIndices.has(j)) {
                continue;
            }
            const candidate = normalizeTextForMatch(extractMessageTextForReaction(messages[j]));
            if (candidate && candidate.startsWith(reaction.targetText)) {
                return j;
            }
        }
    }

    return -1;
}

/**
 * Resolves SMS/MMS reactions onto their target messages and returns both the decorated
 * display list and a collapsed-id -> target-id lookup map so message search jumps land
 * on the target bubble instead of triggering unnecessary backfill (Fable MF1).
 */
export function resolveReactionsForMessages(
    messages: MessageData[] | null | undefined,
    ownNumber?: string,
): ReactionResolution {
    const collapsedTargetById = new Map<string, string>();
    if (!Array.isArray(messages) || messages.length === 0) {
        return { items: [], collapsedTargetById };
    }

    const collapsedIndices = new Set<number>();
    // Map target message index -> Map<senderKey, { emoji, key, senderLabel }>
    const perTarget = new Map<number, Map<string, { emoji: string; key: string; senderLabel: string }>>();

    for (let i = 0; i < messages.length; i++) {
        const msg = messages[i];
        if (!msg || isMediaMessage(msg)) {
            continue;
        }
        const body = extractMessageTextForReaction(msg);
        const parsed = parseSmsReaction(body);
        if (!parsed) {
            continue;
        }

        const targetIdx = findReactionTargetIndex(messages, collapsedIndices, i, parsed);
        if (targetIdx < 0) {
            // Target message is not loaded (e.g. older than current page) — keep visible!
            continue;
        }

        const senderKey =
            msg.direction === 'outgoing'
                ? `out:${ownNumber || msg.from || 'me'}`
                : `in:${msg.from || 'unknown'}`;
        const senderLabel =
            msg.direction === 'outgoing' || (ownNumber && msg.from === ownNumber)
                ? 'You'
                : (msg.from || 'Contact');

        let targetMap = perTarget.get(targetIdx);
        if (!targetMap) {
            targetMap = new Map();
            perTarget.set(targetIdx, targetMap);
        }

        const emojiKey = normalizeEmojiKey(parsed.emoji);
        const targetId = messages[targetIdx]?.id;

        if (parsed.action === 'add') {
            targetMap.set(senderKey, { emoji: parsed.emoji, key: emojiKey, senderLabel });
            collapsedIndices.add(i);
            if (msg.id && targetId) {
                collapsedTargetById.set(msg.id, targetId);
            }
        } else {
            const existing = targetMap.get(senderKey);
            if (existing && existing.key === emojiKey) {
                targetMap.delete(senderKey);
                collapsedIndices.add(i);
                if (msg.id && targetId) {
                    collapsedTargetById.set(msg.id, targetId);
                }
            } else if (!existing) {
                collapsedIndices.add(i);
                if (msg.id && targetId) {
                    collapsedTargetById.set(msg.id, targetId);
                }
            }
        }
    }

    const items: DecoratedMessage[] = [];
    for (let i = 0; i < messages.length; i++) {
        if (collapsedIndices.has(i)) {
            continue;
        }
        const targetMap = perTarget.get(i);
        if (!targetMap || targetMap.size === 0) {
            items.push({
                message: messages[i],
                reactions: EMPTY_REACTIONS,
            });
            continue;
        }
        const grouped = new Map<string, { emoji: string; senders: string[] }>();
        for (const entry of targetMap.values()) {
            const bucket = grouped.get(entry.key);
            if (bucket) {
                bucket.senders.push(entry.senderLabel);
            } else {
                grouped.set(entry.key, { emoji: entry.emoji, senders: [entry.senderLabel] });
            }
        }
        const summaries: ReactionSummary[] = [];
        for (const bucket of grouped.values()) {
            summaries.push({
                emoji: bucket.emoji,
                count: bucket.senders.length,
                senders: bucket.senders,
                tooltip: `${bucket.emoji} ${bucket.senders.join(', ')}`,
            });
        }
        items.push({
            message: messages[i],
            reactions: summaries,
        });
    }

    return { items, collapsedTargetById };
}

export function applyReactionsToMessages(
    messages: MessageData[] | null | undefined,
    ownNumber?: string,
): DecoratedMessage[] {
    return resolveReactionsForMessages(messages, ownNumber).items;
}
