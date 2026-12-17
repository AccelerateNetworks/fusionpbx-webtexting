/**
 * Per-conversation draft persistence for WebTexting (#81).
 *
 * Saves drafts when more than 5 characters have been written, scoped by
 * extension UUID + conversation key (remoteNumber or groupUUID), and clears
 * the stored draft when emptied, trimmed below threshold, or sent.
 */

export const DRAFT_MIN_LENGTH = 5;
const STORAGE_PREFIX = 'webtexting:draft:';

export interface StorageLike {
    getItem(key: string): string | null;
    setItem(key: string, value: string): void;
    removeItem(key: string): void;
}

const memoryFallback = new Map<string, string>();

function getDefaultStorage(): StorageLike | null {
    try {
        if (typeof window !== 'undefined' && window.localStorage) {
            return window.localStorage;
        }
    } catch {
        // Safari private browsing or blocked storage
    }
    return null;
}

export function draftStorageKey(
    extensionUUID: string | undefined | null,
    conversationKey: string,
): string {
    const ext = extensionUUID && extensionUUID.trim() !== '' ? extensionUUID.trim() : 'default';
    return `${STORAGE_PREFIX}${ext}:${conversationKey}`;
}

export function saveDraft(
    extensionUUID: string | undefined | null,
    conversationKey: string | undefined | null,
    text: string,
    storage?: StorageLike | null,
): boolean {
    if (!conversationKey) {
        return false;
    }
    const key = draftStorageKey(extensionUUID, conversationKey);
    const store = storage === undefined ? getDefaultStorage() : storage;

    if (typeof text === 'string' && text.length > DRAFT_MIN_LENGTH && text.trim().length > 0) {
        memoryFallback.set(key, text);
        if (store) {
            try {
                store.setItem(key, text);
            } catch {
                // Quota exceeded or disabled storage; memory fallback still holds the draft
            }
        }
        return true;
    }

    clearDraft(extensionUUID, conversationKey, store);
    return false;
}

export function loadDraft(
    extensionUUID: string | undefined | null,
    conversationKey: string | undefined | null,
    storage?: StorageLike | null,
): string {
    if (!conversationKey) {
        return '';
    }
    const key = draftStorageKey(extensionUUID, conversationKey);
    const store = storage === undefined ? getDefaultStorage() : storage;

    if (store) {
        try {
            const persisted = store.getItem(key);
            if (typeof persisted === 'string' && persisted.length > DRAFT_MIN_LENGTH) {
                memoryFallback.set(key, persisted);
                return persisted;
            }
        } catch {
            // Fall through to memory fallback
        }
    }

    return memoryFallback.get(key) ?? '';
}

export function clearDraft(
    extensionUUID: string | undefined | null,
    conversationKey: string | undefined | null,
    storage?: StorageLike | null,
): void {
    if (!conversationKey) {
        return;
    }
    const key = draftStorageKey(extensionUUID, conversationKey);
    const store = storage === undefined ? getDefaultStorage() : storage;

    memoryFallback.delete(key);
    if (store) {
        try {
            store.removeItem(key);
        } catch {
            // Ignore storage errors
        }
    }
}

export function resetInMemoryDraftsForTests(): void {
    memoryFallback.clear();
}
