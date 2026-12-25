import { describe, expect, test, beforeEach, vi } from 'vitest';
import moment from 'moment';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import vm from 'node:vm';

import {
    normalizeSearchQuery,
    previewMatchesFilter,
    normalizeOutboundNumber,
    normalizeGroupRecipient,
    collectUniqueGroupRecipients,
} from './lib/phoneSearch';
import {
    parseUtcTimestamp,
    toIsoUtcTimestamp,
    formatPreviewTimestamp,
    compareTimestampsDesc,
} from './lib/timestamps';
import {
    DRAFT_MIN_LENGTH,
    draftStorageKey,
    saveDraft,
    loadDraft,
    clearDraft,
    resetInMemoryDraftsForTests,
    StorageLike,
} from './lib/drafts';
import { buildPreviews, loadPreviews, searchPreviews } from './lib/backfillPreviews';
import { insertMessageInHistory } from './lib/backfill';
import { backfillFromTimestamp } from './lib/backfillFromTimestamp';
import { addMessage, emitter, state } from './lib/global';
import { CPIM } from './lib/CPIM';
import {
    buildHighlightSegments,
    mergeConversationSearchResults,
    searchConversationMessages,
} from './lib/messageSearch';
import { isTemplateEnabled, loadTemplates } from './lib/loadTemplates';
import { saveTemplate } from './lib/saveTemplates';
import { deleteTemplate } from './lib/deleteTemplate';

class MockStorage implements StorageLike {
    private data = new Map<string, string>();
    getItem(key: string): string | null {
        return this.data.has(key) ? this.data.get(key)! : null;
    }
    setItem(key: string, value: string): void {
        this.data.set(key, value);
    }
    removeItem(key: string): void {
        this.data.delete(key);
    }
}

describe('#103 Search query normalization & preview filtering', () => {
    test('strips non-numeric formatting from phone-like queries', () => {
        expect(normalizeSearchQuery('(206) 858-8757')).toBe('2068588757');
        expect(normalizeSearchQuery('+1 (206) 858-8757')).toBe('12068588757');
        expect(normalizeSearchQuery('206-858-8757')).toBe('2068588757');
        expect(normalizeSearchQuery('206.858.8757')).toBe('2068588757');
        expect(normalizeSearchQuery('  1-800-555-0199  ')).toBe('18005550199');
    });

    test('preserves contact and group name queries untouched (trimmed)', () => {
        expect(normalizeSearchQuery('  John Smith  ')).toBe('John Smith');
        expect(normalizeSearchQuery("Bob's Pizza")).toBe("Bob's Pizza");
        expect(normalizeSearchQuery('Acme (Seattle)')).toBe('Acme (Seattle)');
        expect(normalizeSearchQuery('   ')).toBe('');
    });

    test('matches formatted phone input against stored 11-digit wire keys & contact names', () => {
        const preview = {
            displayName: 'Alice Jones',
            remoteNumber: '12068588757',
        };
        expect(previewMatchesFilter('12068588757', preview, '(206) 858-8757')).toBe(true);
        expect(previewMatchesFilter('12068588757', preview, '+1 206-858-8757')).toBe(true);
        expect(previewMatchesFilter('12068588757', preview, 'alice')).toBe(true);
        expect(previewMatchesFilter('12068588757', preview, '(425) 999-0000')).toBe(false);
    });

    test('matches group member names, skips group UUID digit false positives, and rejects null previews', () => {
        const groupPreview = {
            displayName: 'Ops Team',
            groupMembers: ['Me', 'Dan Ryan', '14255550100'],
        };
        expect(previewMatchesFilter('group-2065-uuid-1', groupPreview, 'dan')).toBe(true);
        expect(previewMatchesFilter('group-2065-uuid-1', groupPreview, 'ops')).toBe(true);
        // Searching digits that happen to occur in a group UUID must NOT match an unrelated group
        expect(previewMatchesFilter('group-2065-uuid-1', groupPreview, '2065')).toBe(false);
        expect(previewMatchesFilter('bad-key', null, 'anything')).toBe(false);
        expect(previewMatchesFilter('bad-key', { displayName: null }, 'anything')).toBe(false);
    });

    test('strips iOS Contacts invisible bidi characters and Unicode hyphens in search & outbound numbers', () => {
        expect(normalizeSearchQuery('\u202A+1 (206)\u00A0858\u20118757\u202C')).toBe('12068588757');
        expect(normalizeOutboundNumber('\u202A+1 (206)\u00A0858\u20118757\u202C')).toBe('12068588757');
    });
});

describe('#102 Search not-found never infinitely loads', () => {
    beforeEach(() => {
        state.previews.clear();
    });

    test('buildPreviews safely handles null, undefined, and empty arrays and always emits previews-done-loading', () => {
        const doneSpy = vi.fn();
        emitter.on('previews-done-loading', doneSpy);
        try {
            buildPreviews(null);
            buildPreviews(undefined);
            buildPreviews([]);
            expect(doneSpy).toHaveBeenCalledTimes(3);
        } finally {
            emitter.off('previews-done-loading', doneSpy);
        }
    });

    test('searchPreviews emits previews-done-loading when server returns [] or null (not found)', async () => {
        const doneSpy = vi.fn();
        const loadingSpy = vi.fn();
        emitter.on('previews-loading', loadingSpy);
        emitter.on('previews-done-loading', doneSpy);

        const fetchSpy = vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce({
            ok: true,
            json: async () => [],
        } as unknown as Response);

        try {
            await searchPreviews('(206) 555-9999', 'ext-123');
            expect(fetchSpy).toHaveBeenCalledTimes(1);
            const calledUrl = String(fetchSpy.mock.calls[0][0]);
            expect(calledUrl).toContain('query_string=2065559999');
            expect(calledUrl).toContain('extension_uuid=ext-123');
            expect(loadingSpy).toHaveBeenCalledTimes(1);
            expect(doneSpy).toHaveBeenCalledTimes(1);
        } finally {
            emitter.off('previews-loading', loadingSpy);
            emitter.off('previews-done-loading', doneSpy);
            fetchSpy.mockRestore();
        }
    });

    test('searchPreviews emits previews-done-loading even when fetch rejects', async () => {
        const doneSpy = vi.fn();
        emitter.on('previews-done-loading', doneSpy);
        const fetchSpy = vi.spyOn(globalThis, 'fetch').mockRejectedValueOnce(new Error('network down'));

        try {
            await searchPreviews('9998887777', 'ext-123');
            expect(doneSpy).toHaveBeenCalledTimes(1);
        } finally {
            emitter.off('previews-done-loading', doneSpy);
            fetchSpy.mockRestore();
        }
    });
});

describe('#83 Timestamps never render "Invalid date" and show "now" under 60s', () => {
    const baseNow = Date.UTC(2026, 11, 17, 18, 0, 0);

    test('parses ISO, Postgres UTC, RFC2822, Date, and Moment inputs cleanly', () => {
        expect(parseUtcTimestamp('2026-12-17T17:59:30.000Z')?.valueOf()).toBe(baseNow - 30_000);
        expect(parseUtcTimestamp('2026-12-17 17:59:30')?.valueOf()).toBe(baseNow - 30_000);
        expect(parseUtcTimestamp('2026-12-17 17:59:30.123456+00')?.valueOf()).toBe(baseNow - 30_000 + 123);
        expect(parseUtcTimestamp(moment.utc(baseNow - 30_000))?.valueOf()).toBe(baseNow - 30_000);
        expect(parseUtcTimestamp(moment.utc(baseNow - 30_000).toString())?.valueOf()).toBe(baseNow - 30_000);
        expect(parseUtcTimestamp(null)).toBeNull();
        expect(parseUtcTimestamp('')).toBeNull();
        expect(parseUtcTimestamp('not-a-date')).toBeNull();
    });

    test('formats recent and future timestamps as "now" and never returns "Invalid date"', () => {
        expect(formatPreviewTimestamp('2026-12-17T17:59:30Z', baseNow)).toBe('now');
        expect(formatPreviewTimestamp('2026-12-17T18:00:05Z', baseNow)).toBe('now');
        expect(formatPreviewTimestamp('2026-12-17T18:05:00Z', baseNow)).toBe('now');
        expect(formatPreviewTimestamp('2026-12-17T17:55:00Z', baseNow)).toBe('5 minutes ago');
        expect(formatPreviewTimestamp('2026-12-17T17:00:00Z', baseNow)).toBe('an hour ago');
        expect(formatPreviewTimestamp('Invalid date', baseNow)).toBe('');
        expect(formatPreviewTimestamp(undefined, baseNow)).toBe('');
        expect(formatPreviewTimestamp(null, baseNow)).toBe('');
    });

    test('toIsoUtcTimestamp always yields canonical ISO UTC string', () => {
        expect(toIsoUtcTimestamp(moment.utc(baseNow))).toBe('2026-12-17T18:00:00.000Z');
        expect(toIsoUtcTimestamp('not-valid', baseNow)).toBe('2026-12-17T18:00:00.000Z');
    });

    test('compareTimestampsDesc sorts newest-first and puts invalid timestamps last', () => {
        const list = ['not-a-date', '2026-12-17 17:00:00', '2026-12-17T18:00:00Z', null];
        list.sort((a, b) => compareTimestampsDesc(a, b));
        expect(list[0]).toBe('2026-12-17T18:00:00Z');
        expect(list[1]).toBe('2026-12-17 17:00:00');
    });
});

describe('#81 Per-conversation draft auto-save (> 5 chars)', () => {
    let storage: MockStorage;

    beforeEach(() => {
        storage = new MockStorage();
        resetInMemoryDraftsForTests();
    });

    test('only saves drafts strictly longer than 5 characters', () => {
        expect(DRAFT_MIN_LENGTH).toBe(5);
        expect(saveDraft('ext-1', '12065551212', 'hello', storage)).toBe(false);
        expect(loadDraft('ext-1', '12065551212', storage)).toBe('');

        expect(saveDraft('ext-1', '12065551212', 'hello!', storage)).toBe(true);
        expect(loadDraft('ext-1', '12065551212', storage)).toBe('hello!');
    });

    test('isolates drafts per extension and per conversation and clears on send', () => {
        saveDraft('ext-1', '12065551212', 'Draft for Alice', storage);
        saveDraft('ext-1', '14255550100', 'Draft for Bob', storage);
        saveDraft('ext-2', '12065551212', 'Draft on ext 2', storage);

        expect(loadDraft('ext-1', '12065551212', storage)).toBe('Draft for Alice');
        expect(loadDraft('ext-1', '14255550100', storage)).toBe('Draft for Bob');
        expect(loadDraft('ext-2', '12065551212', storage)).toBe('Draft on ext 2');

        clearDraft('ext-1', '12065551212', storage);
        expect(loadDraft('ext-1', '12065551212', storage)).toBe('');
        expect(loadDraft('ext-1', '14255550100', storage)).toBe('Draft for Bob');
        expect(draftStorageKey('ext-1', '12065551212')).toBe('webtexting:draft:ext-1:12065551212');
    });

    test('clears draft when user edits text down to <= 5 chars or whitespace', () => {
        saveDraft('ext-1', '12065551212', 'Working on reply', storage);
        expect(loadDraft('ext-1', '12065551212', storage)).toBe('Working on reply');

        saveDraft('ext-1', '12065551212', 'short', storage);
        expect(loadDraft('ext-1', '12065551212', storage)).toBe('');

        saveDraft('ext-1', '12065551212', '        ', storage);
        expect(loadDraft('ext-1', '12065551212', storage)).toBe('');
    });
});

describe('#65 Outbound number & shortcode validation', () => {
    test('permits 5- and 6-digit short codes and rejects +shortcodes', () => {
        expect(normalizeOutboundNumber('22000')).toBe('22000');
        expect(normalizeOutboundNumber('741741')).toBe('741741');
        expect(normalizeOutboundNumber(' 741741 ')).toBe('741741');
        expect(normalizeOutboundNumber('+741741')).toBeNull();
        expect(normalizeOutboundNumber('1234')).toBeNull();
        expect(normalizeOutboundNumber('1234567')).toBeNull();
    });

    test('normalizes 10- and 11-digit NANP numbers cleanly and rejects malformed inputs', () => {
        expect(normalizeOutboundNumber('2065551212')).toBe('12065551212');
        expect(normalizeOutboundNumber('(206) 555-1212')).toBe('12065551212');
        expect(normalizeOutboundNumber('+1 (206) 555-1212')).toBe('12065551212');
        expect(normalizeOutboundNumber('12065551212')).toBe('12065551212');
        expect(normalizeOutboundNumber('+2065551212')).toBeNull();
        expect(normalizeOutboundNumber('120655512123')).toBeNull();
        expect(normalizeOutboundNumber('1e5')).toBeNull();
        expect(normalizeOutboundNumber('')).toBeNull();
    });
});

describe('#91 & #93 Tab suspend/resume message backfill & deduplication', () => {
    beforeEach(() => {
        for (const key of Object.keys(state.conversations)) {
            delete state.conversations[key];
        }
        state.previews.clear();
    });

    test('insertMessageInHistory deduplicates by message id and maintains chronological order', () => {
        const m1 = {
            direction: 'incoming',
            contentType: 'text/plain',
            timestamp: moment.utc('2026-12-17T18:00:00Z'),
            id: 'msg-1',
            from: '12065551212',
            to: '14255550199',
            body: 'First',
        };
        const m2 = {
            direction: 'incoming',
            contentType: 'text/plain',
            timestamp: moment.utc('2026-12-17T18:01:00Z'),
            id: 'msg-2',
            from: '12065551212',
            to: '14255550199',
            body: 'Second',
        };

        expect(insertMessageInHistory('12065551212', m2)).toBe(true);
        expect(insertMessageInHistory('12065551212', m1)).toBe(true);
        expect(insertMessageInHistory('12065551212', { ...m1, delivered: true })).toBe(false);

        expect(state.conversations['12065551212']).toHaveLength(2);
        expect(state.conversations['12065551212'][0].id).toBe('msg-1');
        expect(state.conversations['12065551212'][1].id).toBe('msg-2');
    });

    test('backfillFromTimestamp emits update-last-message oldest-to-newest so sidebar shows newest message (M2)', async () => {
        const emittedBodies: string[] = [];
        const onUpdate = (msg: any) => emittedBodies.push(msg.body);
        emitter.on('update-last-message', onUpdate);

        // messages.php returns ORDER BY start_stamp DESC (newest first)
        const fetchSpy = vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce({
            ok: true,
            json: async () => ({
                messages: [
                    {
                        content_type: 'text/plain',
                        direction: 'incoming',
                        from_number: '12065551212',
                        to_number: '14255550199',
                        message: 'Newest message',
                        start_stamp: '2026-12-17 18:06:00',
                        message_uuid: 'msg-newest',
                        delivered: true,
                    },
                    {
                        content_type: 'text/plain',
                        direction: 'incoming',
                        from_number: '12065551212',
                        to_number: '14255550199',
                        message: 'Older message',
                        start_stamp: '2026-12-17 18:05:00',
                        message_uuid: 'msg-older',
                        delivered: true,
                    },
                ],
            }),
        } as unknown as Response);

        try {
            await backfillFromTimestamp('ext-1', '2026-12-17T18:00:00Z', '12065551212');
            expect(emittedBodies).toEqual(['Older message', 'Newest message']);
            expect(state.conversations['12065551212'].map((m) => m.id)).toEqual(['msg-older', 'msg-newest']);
        } finally {
            emitter.off('update-last-message', onUpdate);
            fetchSpy.mockRestore();
        }
    });

    test('backfillFromTimestamp resets and reloads scoped conversation when 30-message cap is saturated (M3)', async () => {
        insertMessageInHistory('12065551212', {
            direction: 'incoming',
            contentType: 'text/plain',
            timestamp: moment.utc('2026-12-17T17:00:00Z'),
            id: 'stale-old-msg',
            from: '12065551212',
            to: '14255550199',
            body: 'Stale pre-suspend message',
        });

        const thirtyMsgs = Array.from({ length: 30 }, (_, idx) => ({
            content_type: 'text/plain',
            direction: 'incoming',
            from_number: '12065551212',
            to_number: '14255550199',
            message: `Burst ${idx}`,
            start_stamp: `2026-12-17 18:${String(59 - idx).padStart(2, '0')}:00`,
            message_uuid: `burst-${idx}`,
            delivered: true,
        }));

        const fetchSpy = vi
            .spyOn(globalThis, 'fetch')
            // 1st call: saturated younger_than response (30 items)
            .mockResolvedValueOnce({
                ok: true,
                json: async () => ({ messages: thirtyMsgs }),
            } as unknown as Response)
            // 2nd call: clean BackfillMessages reload
            .mockResolvedValueOnce({
                ok: true,
                json: async () => ({ messages: thirtyMsgs.slice(0, 2) }),
            } as unknown as Response);

        try {
            await backfillFromTimestamp('ext-1', '2026-12-17T17:00:00Z', '12065551212');
            expect(fetchSpy).toHaveBeenCalledTimes(2);
            expect(state.conversations['12065551212'].some((m) => m.id === 'stale-old-msg')).toBe(false);
            expect(state.conversations['12065551212']).toHaveLength(2);
        } finally {
            fetchSpy.mockRestore();
        }
    });

    test('#85 Conversation.vue only syncs UUID in beforeUpdate and prefills name only in openRenameGroupModal (M1)', () => {
        const repoRoot = resolve(__dirname, '..');
        const convoSrc = readFileSync(resolve(repoRoot, 'frontend/components/conversation/Conversation.vue'), 'utf8');
        expect(convoSrc).toContain('syncRenameGroupUuid()');
        const beforeUpdateMatch = convoSrc.match(/beforeUpdate\(\)\s*\{([\s\S]*?)\n\s*\},/);
        expect(beforeUpdateMatch).not.toBeNull();
        expect(beforeUpdateMatch![1]).toContain('syncRenameGroupUuid()');
        expect(beforeUpdateMatch![1]).not.toContain('openRenameGroupModal');
        expect(beforeUpdateMatch![1]).not.toContain('getCurrentGroupName');
    });
});

describe('#80, #71, #85 Template & asset regression guards', () => {
    const repoRoot = resolve(__dirname, '..');

    test('#80 Message.vue preserves line breaks via white-space: pre-wrap', () => {
        const src = readFileSync(resolve(repoRoot, 'frontend/components/message/Message.vue'), 'utf8');
        expect(src).toMatch(/\.message-body\s*\{[^}]*white-space:\s*pre-wrap;/s);
    });

    test('#71 ThreadList.vue syncs notification bell state on mount and webtexting.js exposes syncNotificationButtonState', () => {
        const threadListSrc = readFileSync(resolve(repoRoot, 'frontend/components/ThreadList/ThreadList.vue'), 'utf8');
        const webtextingJs = readFileSync(resolve(repoRoot, 'webtexting.js'), 'utf8');
        expect(threadListSrc).toContain('syncNotificationButtonState');
        expect(webtextingJs).toContain('window.syncNotificationButtonState');
        expect(webtextingJs).toContain('window.__webtextingNotificationState');
    });

    test('#85 Conversation.vue populates the active group name in the rename modal and threadlist.php no longer injects stale $group', () => {
        const convoSrc = readFileSync(resolve(repoRoot, 'frontend/components/conversation/Conversation.vue'), 'utf8');
        const threadlistPhp = readFileSync(resolve(repoRoot, 'threadlist.php'), 'utf8');
        expect(convoSrc).toContain('openRenameGroupModal');
        expect(convoSrc).toContain('rename-group-name');
        expect(threadlistPhp).toContain('id="rename-group-name"');
        expect(threadlistPhp).not.toContain("echo $group['name']");
    });

    test('#102 ThreadList.vue gates spinner with v-if="!loaded" and renders not-found empty state', () => {
        const threadListSrc = readFileSync(resolve(repoRoot, 'frontend/components/ThreadList/ThreadList.vue'), 'utf8');
        expect(threadListSrc).toContain('v-if="!loaded" class="load-animation-container"');
        expect(threadListSrc).toContain('v-if="showNotFound"');
    });

    test('#82 webtexting-worker.js groups notifications by extension-scoped tag, deep-links to threadlist.php, and never suppresses push notifications silently', async () => {
        const workerSrc = readFileSync(resolve(repoRoot, 'webtexting-worker.js'), 'utf8');
        const messagesPhp = readFileSync(resolve(repoRoot, 'src/Messages.php'), 'utf8');
        const threadPhp = readFileSync(resolve(repoRoot, 'thread.php'), 'utf8');

        const listeners: Record<string, (ev: any) => void> = {};
        const showNotification = vi.fn(async () => {});
        const openWindow = vi.fn(async () => ({ focus: vi.fn(async () => {}) }));
        const focusedTab = {
            url: 'https://pbx.example.com/app/webtexting/thread.php?extension_uuid=ext-1&number=12065551212',
            focused: true,
            focus: vi.fn(async () => {}),
        };

        const sandbox: any = {
            URL,
            encodeURIComponent,
            BroadcastChannel: class {
                postMessage() {}
            },
            self: {
                origin: 'https://pbx.example.com',
                skipWaiting: vi.fn(),
                clients: {
                    claim: vi.fn(),
                    matchAll: vi.fn(async () => [focusedTab]),
                    openWindow,
                },
                registration: { showNotification },
                addEventListener: (name: string, fn: (ev: any) => void) => {
                    listeners[name] = fn;
                },
            },
        };
        vm.runInNewContext(workerSrc, sandbox);

        // Extension-scoped tags prevent two extensions in the same browser from overwriting each other
        expect(sandbox.notificationTagForPayload({ extension_uuid: 'ext-1', from: '12065551212' })).toBe(
            'webtexting-thread-ext-1-12065551212',
        );
        expect(sandbox.notificationTagForPayload({ extension_uuid: 'ext-1', group_uuid: 'grp-9' })).toBe(
            'webtexting-group-ext-1-grp-9',
        );
        // Deep-link URL targets threadlist.php with extension_uuid + number/group
        expect(sandbox.conversationUrlForPayload('https://pbx.example.com', { extension_uuid: 'ext-1', from: '12065551212' })).toBe(
            'https://pbx.example.com/app/webtexting/threadlist.php?extension_uuid=ext-1&number=12065551212',
        );
        expect(sandbox.conversationUrlForPayload('https://pbx.example.com', { extension_uuid: 'ext-1', group_uuid: 'grp-9' })).toBe(
            'https://pbx.example.com/app/webtexting/threadlist.php?extension_uuid=ext-1&group=grp-9',
        );

        // Focused conversation tab still calls showNotification (silent: true) so iOS Safari never revokes push subscription
        let pushPromise: Promise<any> = Promise.resolve();
        listeners.push({
            data: { json: () => ({ extension_uuid: 'ext-1', from: '12065551212', display_name: 'Alice', body: 'Hi' }) },
            waitUntil: (p: Promise<any>) => {
                pushPromise = p;
            },
        });
        await pushPromise;
        expect(showNotification).toHaveBeenCalledWith(
            'Alice',
            expect.objectContaining({
                body: 'Hi',
                tag: 'webtexting-thread-ext-1-12065551212',
                silent: true,
                renotify: false,
            }),
        );

        // Clicking a notification for an unopened thread opens the deep-link URL
        let clickPromise: Promise<any> = Promise.resolve();
        listeners.notificationclick({
            notification: {
                close: vi.fn(),
                data: { extension_uuid: 'ext-1', group_uuid: 'grp-9' },
            },
            waitUntil: (p: Promise<any>) => {
                clickPromise = p;
            },
        });
        await clickPromise;
        expect(openWindow).toHaveBeenCalledWith(
            'https://pbx.example.com/app/webtexting/threadlist.php?extension_uuid=ext-1&group=grp-9',
        );

        expect(messagesPhp).toContain('"extension_uuid" => $extensionUUID');
        expect(messagesPhp).toContain('"group_uuid" => $groupUUID');
        expect(messagesPhp).toContain('JSON_INVALID_UTF8_SUBSTITUTE');
        expect(threadPhp).toContain('http_build_query');
    });

    test('#79 & #78 ThreadList preserves previews while loading more, observes sentinel, and loadPreviews errors do not disable pagination', async () => {
        const threadListSrc = readFileSync(resolve(repoRoot, 'frontend/components/ThreadList/ThreadList.vue'), 'utf8');
        const paginatorSrc = readFileSync(resolve(repoRoot, 'frontend/components/PaginatorButton/PaginatorButton.vue'), 'utf8');
        expect(threadListSrc).toContain('load_more_sentinel');
        expect(threadListSrc).toContain('IntersectionObserver');
        expect(threadListSrc).toContain('load-more-clicked');
        expect(threadListSrc).not.toContain('if (this.loaded && this.threadPreviews)');
        expect(paginatorSrc).toContain('load-more-clicked');

        // A transient network error must NOT permanently emit no-more-previews
        const noMoreSpy = vi.fn();
        emitter.on('no-more-previews', noMoreSpy);
        const fetchSpy = vi.spyOn(globalThis, 'fetch').mockRejectedValueOnce(new Error('offline'));
        try {
            await loadPreviews('ext-1', '2026-12-17T18:00:00Z');
            expect(noMoreSpy).not.toHaveBeenCalled();
        } finally {
            emitter.off('no-more-previews', noMoreSpy);
            fetchSpy.mockRestore();
        }
    });

    test('#74 webtexting.js detects iOS non-standalone browsers and opens #modal-ios-notifications with guide link', () => {
        const webtextingJs = readFileSync(resolve(repoRoot, 'webtexting.js'), 'utf8');
        const threadlistPhp = readFileSync(resolve(repoRoot, 'threadlist.php'), 'utf8');
        expect(webtextingJs).toContain('needsIosHomeScreenForPush');
        expect(webtextingJs).toContain('modal-ios-notifications');
        expect(threadlistPhp.match(/id='modal-ios-notifications'/g)?.length).toBe(1);
        expect(threadlistPhp).toContain('https://acceleratenetworks.com/Phones/WebTexting#addhomescreen');
    });

    test('#52 & #76 Conversation.vue renders expandable group members and appends #phone_number= to Add Contact link', () => {
        const convoSrc = readFileSync(resolve(repoRoot, 'frontend/components/conversation/Conversation.vue'), 'utf8');
        expect(convoSrc).toContain('activeGroupMembers');
        expect(convoSrc).toContain('group-members-toggle');
        expect(convoSrc).toContain('contactAddHref');
        expect(convoSrc).toContain('#phone_number=');
    });

    test('#73 All contact lookup queries respect phone_country_code with empty-digit and NANP guards', () => {
        for (const rel of ['loadpreviews.php', 'searchpreviews.php', 'threadlist.php', 'src/Messages.php']) {
            const phpSrc = readFileSync(resolve(repoRoot, rel), 'utf8');
            expect(phpSrc, `${rel} should concatenate phone_country_code`).toContain("COALESCE(v_contact_phones.phone_country_code::text, '')");
            expect(phpSrc, `${rel} should guard non-empty digits`).toContain("<> ''");
            expect(phpSrc, `${rel} should restrict last-10 fallback to NANP/empty country code`).toContain("IN ('', '1')");
        }
    });

    test('#64 SendBox supports attachments on New-Message, verifies upload HTTP status, and previews MMS cleanly', () => {
        const sendBoxSrc = readFileSync(resolve(repoRoot, 'frontend/components/SendBox/SendBox.vue'), 'utf8');
        const globalSrc = readFileSync(resolve(repoRoot, 'frontend/lib/global.ts'), 'utf8');
        expect(sendBoxSrc).toContain("location === 'Conversation' || location === 'New-Message'");
        expect(sendBoxSrc).toContain('Wait for all pending MMS uploads BEFORE creating a group');
        expect(sendBoxSrc).toContain('if (!putResp.ok)');
        expect(sendBoxSrc).toContain('if (!initResp.ok)');
        expect(globalSrc).toContain("message.contentType === 'message/cpim' ? 'New MMS Message'");
    });

    test('#97 Group creation hardening: no ghost 1:1 preview, pending-input block, in-flight guard, and atomic PHP persistence', () => {
        expect(normalizeGroupRecipient('(206) 555-1212')).toBe('12065551212');
        expect(normalizeGroupRecipient('+1 425-555-0199')).toBe('14255550199');
        expect(normalizeGroupRecipient('741741')).toBeNull();
        expect(
            collectUniqueGroupRecipients(
                ['(206) 555-1212', '12065551212', '14255550199', '12065550100', 'bad'],
                '12065550100',
            ),
        ).toEqual(['12065551212', '14255550199']);

        // Behavioral check (Fable MF2): sending first message of a brand-new group must NOT create
        // a ghost 1:1 sidebar preview keyed on ownNumber with a &number= link.
        const groupId = '11111111-2222-3333-4444-555555555555';
        const cpim = new CPIM('https://files.example.com/msg.txt', 'text/plain');
        cpim.headers['Group-UUID'] = groupId;
        state.previews.clear();
        delete state.conversations[groupId];
        addMessage(groupId, {
            direction: 'outgoing',
            contentType: 'message/cpim',
            timestamp: moment.utc(),
            from: '12065550100',
            to: '12065550100',
            extensionUUID: 'ext-1',
            cpim,
            body: '<file-transfer-info/>',
        });
        expect(state.conversations[groupId]).toHaveLength(1);
        expect(state.previews.has('12065550100')).toBe(false);
        expect(state.previews.size).toBe(0);

        // Behavioral check: 1:1 outgoing new conversation still creates a temp preview
        state.previews.clear();
        delete state.conversations['14255550199'];
        addMessage('14255550199', {
            direction: 'outgoing',
            contentType: 'text/plain',
            timestamp: moment.utc(),
            from: '12065550100',
            to: '14255550199',
            extensionUUID: 'ext-1',
            body: 'Hello 1:1',
        });
        expect(state.previews.get('14255550199')?.link).toContain('&number=14255550199');

        const newMsgSrc = readFileSync(resolve(repoRoot, 'frontend/components/NewMessage.vue'), 'utf8');
        const sendBoxSrc = readFileSync(resolve(repoRoot, 'frontend/components/SendBox/SendBox.vue'), 'utf8');
        const mainSrc = readFileSync(resolve(repoRoot, 'frontend/main.ts'), 'utf8');
        const createGroupPhp = readFileSync(resolve(repoRoot, 'create-group.php'), 'utf8');
        const getGroupsPhp = readFileSync(resolve(repoRoot, 'get_groups.php'), 'utf8');

        expect(newMsgSrc).toContain('hasPendingRecipientInput');
        expect(sendBoxSrc).toContain('isSendingNewMessage');
        expect(sendBoxSrc).toContain('if (this.hasPendingRecipientInput)');
        expect(mainSrc).toContain('await loadPreviews(opts.extensionUUID, undefined, true)');
        expect(createGroupPhp).toContain('Canonical::wire');
        expect(createGroupPhp).toContain('sort($allMembers)');
        expect(createGroupPhp).toContain('pg_advisory_xact_lock');
        expect(createGroupPhp).toContain('mb_substr');
        expect(createGroupPhp).toContain('http_response_code(500)');
        expect(createGroupPhp).toContain('ROLLBACK');
        expect(getGroupsPhp).not.toContain('e56b3909-6107-40c0-ac16-0ce0722aebce');
    });

    test('#67 Message search highlight segments, CPIM/server merge, endpoint fetch, and UI guards', async () => {
        // Non-HTML highlight segments preserve literal characters (no XSS surface) and match case-insensitively
        expect(buildHighlightSegments('Invoice <b>#42</b> paid invoice!', 'INVOICE')).toEqual([
            { text: 'Invoice', match: true },
            { text: ' <b>#42</b> paid ', match: false },
            { text: 'invoice', match: true },
            { text: '!', match: false },
        ]);
        expect(buildHighlightSegments('hello', '   ')).toEqual([{ text: 'hello', match: false }]);

        // Merge server DB hits with loaded outbound group cpim.bodyText, deduped and newest-first
        const groupCpim = new CPIM('https://files.example.com/g.txt', 'text/plain');
        groupCpim.headers['Group-UUID'] = 'grp-1';
        groupCpim.bodyText = 'Meet at invoice desk 3pm';

        const merged = mergeConversationSearchResults(
            [
                {
                    message_uuid: 'm-old',
                    direction: 'incoming',
                    from_number: '12065551212',
                    to_number: '12065550100',
                    start_stamp: '2026-12-10T10:00:00Z',
                    body: 'Old invoice',
                },
            ],
            [
                {
                    id: 'm-old',
                    direction: 'incoming',
                    contentType: 'text/plain',
                    timestamp: moment.utc('2026-12-10T10:00:00Z'),
                    from: '12065551212',
                    to: '12065550100',
                    body: 'Old invoice',
                },
                {
                    id: 'm-new-group',
                    direction: 'outgoing',
                    contentType: 'message/cpim',
                    timestamp: moment.utc('2026-12-12T15:00:00Z'),
                    from: '12065550100',
                    to: '12065550100',
                    cpim: groupCpim,
                },
            ],
            'invoice',
        );
        expect(merged.map((m) => m.message_uuid)).toEqual(['m-new-group', 'm-old']);

        const fetchSpy = vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce({
            ok: true,
            status: 200,
            headers: new Headers({ 'content-type': 'application/json' }),
            json: async () => ({
                query: '100%',
                count: 1,
                hasMore: false,
                messages: [
                    {
                        message_uuid: 'm-1',
                        direction: 'incoming',
                        from_number: '12065551212',
                        to_number: '12065550100',
                        start_stamp: '2026-12-12T10:00:00Z',
                        body: '100% confirmed',
                    },
                ],
            }),
        } as unknown as Response);
        try {
            const res = await searchConversationMessages({
                extensionUUID: 'ext-1',
                query: '100%',
                remoteNumber: '12065551212',
            });
            expect(fetchSpy).toHaveBeenCalledWith(
                '/app/webtexting/searchmessages.php?extension_uuid=ext-1&query=100%25&number=12065551212',
                { signal: undefined },
            );
            expect(res.count).toBe(1);
            expect(res.messages[0].body).toBe('100% confirmed');

            // 1-character queries short-circuit without calling fetch
            const shortRes = await searchConversationMessages({
                extensionUUID: 'ext-1',
                query: 'a',
                remoteNumber: '12065551212',
            });
            expect(shortRes.count).toBe(0);
            expect(fetchSpy).toHaveBeenCalledTimes(1);

            // HTML login-page response surfaces a friendly session-expired error
            fetchSpy.mockResolvedValueOnce({
                ok: true,
                status: 200,
                headers: new Headers({ 'content-type': 'text/html; charset=utf-8' }),
                json: async () => { throw new SyntaxError('Unexpected token <'); },
            } as unknown as Response);
            await expect(
                searchConversationMessages({
                    extensionUUID: 'ext-1',
                    query: 'invoice',
                    remoteNumber: '12065551212',
                }),
            ).rejects.toThrow('Session expired');
        } finally {
            fetchSpy.mockRestore();
        }

        const searchPhp = readFileSync(resolve(repoRoot, 'searchmessages.php'), 'utf8');
        const convoSrc = readFileSync(resolve(repoRoot, 'frontend/components/conversation/Conversation.vue'), 'utf8');
        const msgSrc = readFileSync(resolve(repoRoot, 'frontend/components/message/Message.vue'), 'utf8');
        expect(searchPhp).toContain("ESCAPE '!'");
        expect(searchPhp).toContain('session_write_close()');
        expect(searchPhp).toContain('JSON_INVALID_UTF8_SUBSTITUTE');
        expect(searchPhp).toContain("message NOT LIKE '%<file-info%'");
        expect(searchPhp).toContain('MessageSearchHelper::filterRows');
        expect(convoSrc).toContain('conversation-search-panel');
        expect(convoSrc).toContain('buildHighlightSegments');
        expect(convoSrc).toContain('BackfillMessages');
        expect(convoSrc).toContain('Group search covers all received messages and currently loaded sent messages.');
        expect(convoSrc).not.toContain('v-html');
        expect(msgSrc).toContain(':data-message-id="message.id"');
    });

    test('#14 Admin page merges SMS enable + inbound webhook registration with conflict guard and honest status evaluation', () => {
        const adminPhp = readFileSync(resolve(repoRoot, 'admin.php'), 'utf8');
        const anPhp = readFileSync(resolve(repoRoot, 'src/AccelerateNetworks.php'), 'utf8');
        expect(adminPhp).toContain('webtexting_register_and_report_routing');
        expect(adminPhp).toContain('webtexting_admin_banner');
        expect(adminPhp).toContain('is already assigned to extension');
        expect(adminPhp).toContain('Enable & Register SMS');
        expect(adminPhp).toContain('Update & Register SMS');
        expect(adminPhp).toContain('Re-register / Check Status');
        expect(adminPhp).toContain('htmlspecialchars');
        expect(anPhp).toContain('RegisterInboundRoutingWithStatus');
        expect(anPhp).toContain('EvaluateInboundRoutingStatus');
        expect(anPhp).toContain('pending provisioning');
        expect(anPhp).toContain('acceleratenetworks_inbound_token) is not configured');
    });

    test('#36 Templates CRUD: load empty/non-empty, POST save, POST delete with real UUIDs & no false complete on failure', async () => {
        expect(isTemplateEnabled({ template_enabled: 'true' })).toBe(true);
        expect(isTemplateEnabled({ template_enabled: true })).toBe(true);
        expect(isTemplateEnabled({ template_enabled: null })).toBe(true);
        expect(isTemplateEnabled({ template_enabled: 'false' })).toBe(false);
        expect(isTemplateEnabled({ template_enabled: '0' })).toBe(false);
        expect(isTemplateEnabled({ template_enabled: false })).toBe(false);

        const loadedSpy = vi.fn();
        const emptySpy = vi.fn();
        const saveOkSpy = vi.fn();
        const saveFailSpy = vi.fn();
        const delOkSpy = vi.fn();
        const delFailSpy = vi.fn();

        emitter.on('backfill-template-complete', loadedSpy);
        emitter.on('no-templates-found', emptySpy);
        emitter.on('template-save-complete', saveOkSpy);
        emitter.on('template-save-failed', saveFailSpy);
        emitter.on('delete-template-complete', delOkSpy);
        emitter.on('delete-template-failed', delFailSpy);

        const fetchSpy = vi.spyOn(globalThis, 'fetch');
        try {
            // Load empty list cleanly returns [] and does not throw
            fetchSpy.mockResolvedValueOnce({
                ok: true,
                status: 200,
                json: async () => [],
            } as unknown as Response);
            const emptyRes = await loadTemplates({ extension_uuid: 'ext-1' });
            expect(emptyRes).toEqual([]);
            expect(emptySpy).toHaveBeenCalledTimes(1);
            expect(loadedSpy).toHaveBeenCalledWith([]);

            // Save uses POST JSON and emits template-save-complete on ok
            fetchSpy.mockResolvedValueOnce({
                ok: true,
                status: 200,
                json: async () => ({ ok: true, action: 'created', email_template_uuid: 'tpl-1' }),
            } as unknown as Response);
            const saved = await saveTemplate({
                extension_uuid: 'ext-1',
                templateName: 'Appt Reminder',
                body: 'Reminder: your appointment is tomorrow at [TIME].',
                enabled: 'true',
            });
            expect(saved).toBe(true);
            expect(saveOkSpy).toHaveBeenCalledTimes(1);
            expect(fetchSpy).toHaveBeenLastCalledWith(
                '/app/webtexting/message-templates.php',
                expect.objectContaining({ method: 'POST' }),
            );

            // Save network failure emits template-save-failed without throwing TypeError
            fetchSpy.mockRejectedValueOnce(new Error('network down'));
            const failedSave = await saveTemplate({
                extension_uuid: 'ext-1',
                templateName: 'Appt Reminder',
                body: 'Body',
            });
            expect(failedSave).toBe(false);
            expect(saveFailSpy).toHaveBeenCalledTimes(1);

            // Delete sends actual template_uuid and extension_uuid via POST JSON
            fetchSpy.mockResolvedValueOnce({
                ok: true,
                status: 200,
                json: async () => ({ ok: true, deleted: true, template_uuid: 'tpl-1' }),
            } as unknown as Response);
            const deleted = await deleteTemplate({ template_uuid: 'tpl-1', extension_uuid: 'ext-1' });
            expect(deleted).toBe(true);
            expect(delOkSpy).toHaveBeenCalledWith('tpl-1');
            const deleteInit = fetchSpy.mock.calls[fetchSpy.mock.calls.length - 1][1] as RequestInit;
            expect(deleteInit.method).toBe('POST');
            expect(JSON.parse(String(deleteInit.body))).toEqual({
                template_uuid: 'tpl-1',
                extension_uuid: 'ext-1',
            });

            // Failed delete (500) must emit ONLY delete-template-failed (never delete-template-complete)
            delOkSpy.mockClear();
            fetchSpy.mockResolvedValueOnce({
                ok: false,
                status: 500,
                headers: new Headers({ 'content-type': 'application/json' }),
                json: async () => ({ error: 'Database error.' }),
            } as unknown as Response);
            const failedDel = await deleteTemplate({ template_uuid: 'tpl-err', extension_uuid: 'ext-1' });
            expect(failedDel).toBe(false);
            expect(delFailSpy).toHaveBeenCalledTimes(1);
            expect(delOkSpy).not.toHaveBeenCalled();

            // 404 on delete drops the already-deleted stale row cleanly
            fetchSpy.mockResolvedValueOnce({
                ok: false,
                status: 404,
                headers: new Headers({ 'content-type': 'application/json' }),
                json: async () => ({ error: 'Template not found.' }),
            } as unknown as Response);
            const staleDel = await deleteTemplate({ template_uuid: 'tpl-stale', extension_uuid: 'ext-1' });
            expect(staleDel).toBe(true);
            expect(delOkSpy).toHaveBeenCalledWith('tpl-stale');

            // Fable MF2: Session-expired redirected HTML response emits friendly message and does NOT emit empty backfill
            loadedSpy.mockClear();
            const loadFailSpy = vi.fn();
            emitter.on('templates-load-failed', loadFailSpy);
            try {
                fetchSpy.mockResolvedValueOnce({
                    ok: true,
                    status: 200,
                    redirected: true,
                    headers: new Headers({ 'content-type': 'text/html' }),
                    json: async () => { throw new SyntaxError('Unexpected token <'); },
                } as unknown as Response);
                const expiredLoad = await loadTemplates({ extension_uuid: 'ext-1' });
                expect(expiredLoad).toBeNull();
                expect(loadedSpy).not.toHaveBeenCalled();
                expect(loadFailSpy).toHaveBeenCalledWith({ message: 'Your session expired. Please sign in again.' });
            } finally {
                emitter.off('templates-load-failed', loadFailSpy);
            }
        } finally {
            fetchSpy.mockRestore();
            emitter.off('backfill-template-complete', loadedSpy);
            emitter.off('no-templates-found', emptySpy);
            emitter.off('template-save-complete', saveOkSpy);
            emitter.off('template-save-failed', saveFailSpy);
            emitter.off('delete-template-complete', delOkSpy);
            emitter.off('delete-template-failed', delFailSpy);
        }

        const menuSrc = readFileSync(resolve(repoRoot, 'frontend/components/TemplatesMenu/TemplatesMenu.vue'), 'utf8');
        const dropupSrc = readFileSync(resolve(repoRoot, 'frontend/components/TemplateDropUp/TemplateDropUpItem.vue'), 'utf8');
        const alertFactorySrc = readFileSync(resolve(repoRoot, 'frontend/components/Alerts/AlertFactory.vue'), 'utf8');
        const delPhp = readFileSync(resolve(repoRoot, 'deletetemplate.php'), 'utf8');
        expect(menuSrc).toContain('v-if="!templatesLoaded"');
        expect(menuSrc).toContain('!templateError && templatePreviews.length === 0');
        expect(menuSrc).toContain('beforeUnmount()');
        expect(dropupSrc).toContain('@click.prevent="selectTemplate"');
        // Fable MF1: AlertFactory must NOT listen to template save/delete events (avoids red "undefined undefined" alert on save)
        expect(alertFactorySrc).not.toContain('template-save-complete');
        expect(alertFactorySrc).not.toContain('template-save-failed');
        expect(alertFactorySrc).not.toContain('delete-template-failed');
        expect(delPhp).toContain('RETURNING email_template_uuid');
    });

    test('supports conversation archiving, unarchiving, and soft-deletion (#92, #59)', async () => {
        const { performThreadAction, applyThreadMutationToPreviews } = await import('./lib/threadActions');

        const mockFetch = vi.fn();
        mockFetch.mockResolvedValueOnce({
            ok: true,
            status: 200,
            redirected: false,
            headers: new Headers({ 'content-type': 'application/json' }),
            json: async () => ({
                ok: true,
                action: 'archive',
                threadUUID: '11111111-2222-3333-4444-555555555555',
                archived: true,
                archivedAt: '2026-12-23 00:00:00+00',
                deletedAt: null,
            }),
        } as unknown as Response);

        const archiveRes = await performThreadAction(
            {
                extension_uuid: 'ext-1',
                action: 'archive',
                remote_number: '12065550199',
            },
            mockFetch as unknown as typeof fetch,
        );
        expect(archiveRes.ok).toBe(true);
        expect(archiveRes.archived).toBe(true);
        expect(mockFetch).toHaveBeenCalledWith(
            '/app/webtexting/thread-action.php',
            expect.objectContaining({ method: 'POST' }),
        );

        // Session-expired HTML redirect is surfaced cleanly instead of crashing JSON.parse
        mockFetch.mockResolvedValueOnce({
            ok: true,
            status: 200,
            redirected: true,
            headers: new Headers({ 'content-type': 'text/html' }),
            json: async () => { throw new SyntaxError('Unexpected token <'); },
        } as unknown as Response);
        const expiredRes = await performThreadAction(
            { extension_uuid: 'ext-1', action: 'delete', remote_number: '12065550199' },
            mockFetch as unknown as typeof fetch,
        );
        expect(expiredRes.ok).toBe(false);
        expect(expiredRes.sessionExpired).toBe(true);

        // Missing extension / identifier fails fast without firing network request
        const missingRes = await performThreadAction(
            { extension_uuid: '', action: 'delete', remote_number: '12065550199' },
            mockFetch as unknown as typeof fetch,
        );
        expect(missingRes.ok).toBe(false);
        expect(mockFetch).toHaveBeenCalledTimes(2);

        // Preview map mutations: archiving removes from Inbox; unarchiving removes from Archived; delete removes everywhere
        const mkPreview = (key: string, archived: boolean) => ({
            displayName: key,
            bodyPreview: 'hi',
            link: `thread.php?extension_uuid=ext-1&number=${key}`,
            timestamp: '2026-12-23 00:00:00',
            remoteNumber: key,
            ownNumber: '12065550100',
            archived,
        });

        const inboxMap = new Map([['12065550199', mkPreview('12065550199', false)]]);
        applyThreadMutationToPreviews(inboxMap, '12065550199', 'archive', 'active');
        expect(inboxMap.size).toBe(0);

        const archivedMap = new Map([['12065550199', mkPreview('12065550199', true)]]);
        applyThreadMutationToPreviews(archivedMap, '12065550199', 'unarchive', 'archived');
        expect(archivedMap.size).toBe(0);

        const deleteMap = new Map([['12065550199', mkPreview('12065550199', false)]]);
        applyThreadMutationToPreviews(deleteMap, '12065550199', 'delete', 'active');
        expect(deleteMap.size).toBe(0);

        // Verify backend and UI wiring invariants (incl. Fable batch 6 MF1–MF5)
        const actionPhp = readFileSync(resolve(repoRoot, 'thread-action.php'), 'utf8');
        const messagesPhp = readFileSync(resolve(repoRoot, 'messages.php'), 'utf8');
        const threadListSrc = readFileSync(resolve(repoRoot, 'frontend/components/ThreadList/ThreadList.vue'), 'utf8');
        const convoSrc = readFileSync(resolve(repoRoot, 'frontend/components/conversation/Conversation.vue'), 'utf8');
        const sendBoxSrc = readFileSync(resolve(repoRoot, 'frontend/components/SendBox/SendBox.vue'), 'utf8');
        const wtcSrc = readFileSync(resolve(repoRoot, 'frontend/components/WebTextingContainer/WebTextingContainer.vue'), 'utf8');
        expect(actionPhp).toContain('GREATEST(NOW(), COALESCE(last_message, NOW()))');
        expect(actionPhp).toContain('session_write_close()');
        expect(actionPhp).toContain('application/json');
        expect(actionPhp).toContain('resolveTargetScopes');
        expect(messagesPhp).toContain('(:deleted_at::timestamptz)::timestamp');
        expect(messagesPhp).toContain("WHEN webtexting_messages.direction = 'incoming'");
        expect(threadListSrc).toContain('thread-view-change');
        expect(convoSrc).toContain('thread-delete-confirm');
        expect(convoSrc).not.toContain('this.threadUUID || previewThreadUUID');
        expect(sendBoxSrc).toContain('thread-mutated');
        expect(wtcSrc).toContain('temp.archived = false');

        // Fable MF2: A dropped non-forced loadPreviews() call while one is in flight must NOT invalidate it
        const { loadPreviews } = await import('./lib/backfillPreviews');
        let resolveFirstFetch!: (val: Response) => void;
        const firstFetchPromise = new Promise<Response>((res) => { resolveFirstFetch = res; });
        const loadFetchSpy = vi.spyOn(globalThis, 'fetch').mockReturnValueOnce(firstFetchPromise);
        const pdlSpy = vi.fn();
        emitter.on('previews-done-loading', pdlSpy);
        try {
            const p1 = loadPreviews('ext-1', undefined, false, 'active');
            // Concurrent non-forced call should drop without invalidating p1
            await loadPreviews('ext-1', undefined, false, 'active');
            resolveFirstFetch({
                ok: true,
                status: 200,
                json: async () => ([
                    {
                        remoteNumber: '12065550177',
                        displayName: 'Test Contact',
                        contactEditLink: '',
                        link: 'thread.php?extension_uuid=ext-1&number=12065550177',
                        ownNumber: '12065550100',
                        timestamp: '2026-12-23 00:00:00',
                        bodyPreview: 'hello',
                        newMessages: 0,
                        archived: false,
                    },
                ]),
            } as unknown as Response);
            await p1;
            expect(pdlSpy).toHaveBeenCalledTimes(1);
            expect(state.previews.has('12065550177')).toBe(true);
        } finally {
            loadFetchSpy.mockRestore();
            emitter.off('previews-done-loading', pdlSpy);
            state.previews.delete('12065550177');
        }
    });
});

describe('#38 Handle SMS/MMS reactions', () => {
    const repoRoot = resolve(__dirname, '..');

    test('parses iOS Tapbacks, iOS 18 emoji, Android padded reactions, flags, and removals', async () => {
        const { parseSmsReaction } = await import('./lib/reactions');

        // iOS Tapbacks (curly and straight quotes)
        expect(parseSmsReaction('Liked “See you at 3pm”')).toMatchObject({
            action: 'add',
            emoji: '👍',
            targetKind: 'text',
            targetText: 'See you at 3pm',
            isTruncated: false,
        });
        expect(parseSmsReaction('Loved "Thanks so much!"')).toMatchObject({
            action: 'add',
            emoji: '❤️',
            targetKind: 'text',
            targetText: 'Thanks so much!',
        });
        expect(parseSmsReaction('Laughed at “Haha”')).toMatchObject({ action: 'add', emoji: '😂' });
        expect(parseSmsReaction('Emphasized “Urgent”')).toMatchObject({ action: 'add', emoji: '‼️' });
        expect(parseSmsReaction('Questioned “Really?”')).toMatchObject({ action: 'add', emoji: '❓' });
        expect(parseSmsReaction('Disliked “Rain again”')).toMatchObject({ action: 'add', emoji: '👎' });

        // Fable MF2: iOS emphasis removal ("Removed an exclamation from" AND "Removed an emphasis from")
        expect(parseSmsReaction('Removed an exclamation from “Urgent”')).toMatchObject({
            action: 'remove',
            emoji: '‼️',
            targetText: 'Urgent',
        });
        expect(parseSmsReaction('Removed an emphasis from “Urgent”')).toMatchObject({
            action: 'remove',
            emoji: '‼️',
            targetText: 'Urgent',
        });

        // iOS 18 custom emoji tapback, flag pair, and removal
        expect(parseSmsReaction('Reacted 🔥 to “Ship it!”')).toMatchObject({
            action: 'add',
            emoji: '🔥',
            targetKind: 'text',
            targetText: 'Ship it!',
        });
        expect(parseSmsReaction('Reacted 🇺🇸 to “Happy July 4th”')).toMatchObject({
            action: 'add',
            emoji: '🇺🇸',
            targetText: 'Happy July 4th',
        });
        expect(parseSmsReaction('Removed 🔥 from “Ship it!”')).toMatchObject({
            action: 'remove',
            emoji: '🔥',
            targetText: 'Ship it!',
        });
        expect(parseSmsReaction('Removed ❤ from “Thanks so much!”')).toMatchObject({
            action: 'remove',
            emoji: '❤',
            targetText: 'Thanks so much!',
        });

        // Fable MF3: Android Google Messages SMS fallback with U+200B / U+200E zero-width padding
        expect(parseSmsReaction('\u200B👍\u200B to “\u200BSee you at 3pm\u200B”')).toMatchObject({
            action: 'add',
            emoji: '👍',
            targetKind: 'text',
            targetText: 'See you at 3pm',
        });
        expect(parseSmsReaction('\u200E❤️\u200E to “\u200Ehi\u200E”')).toMatchObject({
            action: 'add',
            emoji: '❤️',
            targetText: 'hi',
        });

        // Truncated quotes and media targets
        expect(parseSmsReaction('Liked “This is a very long message that gets…”')).toMatchObject({
            action: 'add',
            emoji: '👍',
            targetText: 'This is a very long message that gets',
            isTruncated: true,
        });
        expect(parseSmsReaction('Loved an image')).toMatchObject({
            action: 'add',
            emoji: '❤️',
            targetKind: 'media',
        });

        // Prose and non-emoji false-positive resistance
        expect(parseSmsReaction('I really liked that restaurant')).toBeNull();
        expect(parseSmsReaction('Loved it!')).toBeNull();
        expect(parseSmsReaction('Questioned a message')).toBeNull();
        expect(parseSmsReaction('© to "something"')).toBeNull();
    });

    test('attaches reactions, normalizes FE0F, maps collapsed IDs for search jump, and keeps unmatched bubbles visible', async () => {
        const { resolveReactionsForMessages } = await import('./lib/reactions');

        const mkMsg = (id: string, direction: 'incoming' | 'outgoing', from: string, body: string, cpim?: any) => ({
            id,
            direction,
            contentType: cpim ? 'message/cpim' : 'text/plain',
            timestamp: moment.utc('2026-12-23T00:00:00Z'),
            from,
            to: direction === 'incoming' ? '12065550100' : '12065550199',
            body,
            cpim,
        });

        const res = resolveReactionsForMessages(
            [
                mkMsg('m1', 'outgoing', '12065550100', 'See you at 3pm'),
                mkMsg('m2', 'incoming', '12065550199', 'Liked “See you at 3pm”'),
                mkMsg('m3', 'incoming', '12065550188', '\u200B👍\u200B to “\u200BSee you at 3pm\u200B”'),
                // Sender 12065550199 changes from Liked to Loved
                mkMsg('m4', 'incoming', '12065550199', 'Loved “See you at 3pm”'),
                // Bare heart (without U+FE0F) removes Loved (❤️) cleanly
                mkMsg('m4b', 'incoming', '12065550199', 'Removed ❤ from “See you at 3pm”'),
                // Re-emphasize and remove with "Removed an exclamation from" (Fable MF2)
                mkMsg('m5a', 'incoming', '12065550199', 'Emphasized “See you at 3pm”'),
                mkMsg('m5b', 'incoming', '12065550199', 'Removed an exclamation from “See you at 3pm”'),
                // Long message matched by truncated quote
                mkMsg('m6', 'incoming', '12065550199', 'This is a very long message that gets truncated by iOS tapbacks'),
                mkMsg('m7', 'outgoing', '12065550100', 'Reacted 🔥 to “This is a very long message that gets…”'),
                // Legacy text/plain CPIM fileURL is text, NOT media
                mkMsg('m7t', 'incoming', '12065550199', '', { fileURL: 'https://s3.example.com/msg.txt', fileContentType: 'text/plain', bodyText: 'Plain CPIM text' }),
                // Actual media attachment reaction
                mkMsg('m8', 'incoming', '12065550199', '', { fileURL: 'https://s3.example.com/pic.jpg', fileContentType: 'image/jpeg' }),
                mkMsg('m9', 'outgoing', '12065550100', 'Loved an image'),
                // Unmatched reaction (target older than loaded page) MUST stay visible!
                mkMsg('m10', 'incoming', '12065550199', 'Liked “Message from last week”'),
            ],
            '12065550100',
        );

        expect(res.items.map((d) => d.message.id)).toEqual(['m1', 'm6', 'm7t', 'm8', 'm10']);
        expect(res.items[0].reactions).toEqual([
            { emoji: '👍', count: 1, senders: ['12065550188'], tooltip: '👍 12065550188' },
        ]);
        expect(res.items[1].reactions).toEqual([
            { emoji: '🔥', count: 1, senders: ['You'], tooltip: '🔥 You' },
        ]);
        expect(res.items[2].reactions).toEqual([]);
        expect(res.items[3].reactions).toEqual([
            { emoji: '❤️', count: 1, senders: ['You'], tooltip: '❤️ You' },
        ]);
        expect(res.items[4].reactions).toEqual([]);

        // Fable MF1: Collapsed reaction IDs map cleanly back to their visible target bubble ID
        expect(res.collapsedTargetById.get('m2')).toBe('m1');
        expect(res.collapsedTargetById.get('m3')).toBe('m1');
        expect(res.collapsedTargetById.get('m7')).toBe('m6');
        expect(res.collapsedTargetById.get('m9')).toBe('m8');
        expect(res.collapsedTargetById.has('m10')).toBe(false);

        const msgVueSrc = readFileSync(resolve(repoRoot, 'frontend/components/message/Message.vue'), 'utf8');
        const convoVueSrc = readFileSync(resolve(repoRoot, 'frontend/components/conversation/Conversation.vue'), 'utf8');
        expect(msgVueSrc).toContain('role="group"');
        expect(msgVueSrc).toContain('role="img"');
        expect(convoVueSrc).toContain('collapsedTargetById');
    });
});

describe('#61 Send Contact Card (vCard 3.0)', () => {
    test('builds RFC 2426 vCard 3.0 with +E.164 phone, 3-word name split, escaping, raw URL, and CRLF-only lines', async () => {
        const { buildVCard30, escapeVCardValue, normalizeVCardWebsite } = await import('./lib/vcard');

        expect(escapeVCardValue('Acme, Inc.; Suite 2\\B\nFloor 3\0')).toBe('Acme\\, Inc.\\; Suite 2\\\\B\\nFloor 3');
        expect(normalizeVCardWebsite('acceleratenetworks.com')).toBe('https://acceleratenetworks.com/');
        expect(normalizeVCardWebsite('example.com:8080/card')).toBe('https://example.com:8080/card');
        expect(normalizeVCardWebsite('javascript:alert(1)')).toBeNull();
        expect(normalizeVCardWebsite('data:text/html,hi')).toBeNull();
        expect(normalizeVCardWebsite('ftp://files.example.com')).toBeNull();

        const built = buildVCard30({
            fullName: 'Mary Ann Smith',
            organization: 'Acme, Inc.; West\\Division',
            title: 'VP, Ops; Lead\\1',
            phone: '(206) 555-0100',
            email: 'mary@acceleratenetworks.com',
            website: 'https://example.com/path,with,commas;semi',
            address: '123 Main St, Suite 2; Floor\\3',
            note: 'Call, text; or email\\24x7\nAnytime',
        });
        expect(built.ok).toBe(true);
        if (built.ok) {
            expect(built.filename).toBe('mary-ann-smith.vcf');
            expect(built.vcard).toContain('BEGIN:VCARD\r\nVERSION:3.0\r\n');
            expect(built.vcard).toContain('N:Smith;Mary Ann;;;\r\n');
            expect(built.vcard).toContain('FN:Mary Ann Smith\r\n');
            expect(built.vcard).toContain('ORG:Acme\\, Inc.\\; West\\\\Division\r\n');
            expect(built.vcard).toContain('TITLE:VP\\, Ops\\; Lead\\\\1\r\n');
            expect(built.vcard).toContain('TEL;TYPE=WORK,VOICE:+12065550100\r\n');
            expect(built.vcard).toContain('EMAIL;TYPE=INTERNET:mary@acceleratenetworks.com\r\n');
            // URL is emitted raw (commas/semicolons not escaped)
            expect(built.vcard).toContain('URL:https://example.com/path,with,commas;semi\r\n');
            expect(built.vcard).toContain('ADR;TYPE=WORK:;;123 Main St\\, Suite 2\\; Floor\\\\3;;;;\r\n');
            expect(built.vcard).toContain('NOTE:Call\\, text\\; or email\\\\24x7\\nAnytime\r\n');
            expect(built.vcard).toContain('END:VCARD\r\n');
            // No bare LF anywhere in output
            expect(built.vcard.replace(/\r\n/g, '')).not.toContain('\n');
        }
    });

    test('handles UTF-8 names, non-Latin filename fallback, company-only X-ABShowAs, and validation errors', async () => {
        const { buildVCard30, emptyContactCard } = await import('./lib/vcard');

        expect(buildVCard30(emptyContactCard('12065550100')).ok).toBe(false);
        expect(buildVCard30({
            ...emptyContactCard('12065550100'),
            fullName: 'Jane Doe',
            website: 'javascript:alert(1)',
        }).ok).toBe(false);

        const accented = buildVCard30({
            ...emptyContactCard('12065550100'),
            fullName: 'José Núñez',
        });
        expect(accented.ok).toBe(true);
        if (accented.ok) {
            expect(accented.vcard).toContain('FN:José Núñez\r\n');
            expect(accented.vcard).toContain('N:Núñez;José;;;\r\n');
        }

        const nonLatin = buildVCard30({
            ...emptyContactCard('12065550100'),
            fullName: '山田 太郎',
        });
        expect(nonLatin.ok).toBe(true);
        if (nonLatin.ok) {
            expect(nonLatin.filename).toBe('contact.vcf');
            expect(nonLatin.vcard).toContain('FN:山田 太郎\r\n');
        }

        const companyOnly = buildVCard30({
            ...emptyContactCard('12065550100'),
            organization: 'Accelerate Networks',
        });
        expect(companyOnly.ok).toBe(true);
        if (companyOnly.ok) {
            expect(companyOnly.filename).toBe('accelerate-networks.vcf');
            expect(companyOnly.vcard).toContain('FN:Accelerate Networks\r\n');
            expect(companyOnly.vcard).toContain('ORG:Accelerate Networks\r\n');
            expect(companyOnly.vcard).toContain('X-ABShowAs:COMPANY\r\n');
        }
    });

    test('persists contact card safely across corrupt JSON, non-object JSON, quota errors, empty ext, and blank phone', async () => {
        const { loadContactCard, saveContactCard, emptyContactCard } = await import('./lib/vcard');

        const store = new Map<string, string>();
        let throwOnSet = false;
        vi.stubGlobal('localStorage', {
            getItem: (k: string) => store.get(k) ?? null,
            setItem: (k: string, v: string) => {
                if (throwOnSet) {
                    throw new Error('QuotaExceededError');
                }
                store.set(k, v);
            },
            removeItem: (k: string) => { store.delete(k); },
        });
        try {
            // Normal save & extension isolation
            saveContactCard('ext-1', { ...emptyContactCard('12065550100'), fullName: 'Jane Doe', organization: 'AN', phone: '   ' });
            const loaded = loadContactCard('ext-1', '12065550100');
            expect(loaded.fullName).toBe('Jane Doe');
            // Stored blank phone falls back to defaultPhone
            expect(loaded.phone).toBe('12065550100');
            expect(loadContactCard('ext-2', '14255550199').fullName).toBe('');

            // Empty extension UUID
            expect(loadContactCard('', '12065550100').phone).toBe('12065550100');
            saveContactCard('', { ...emptyContactCard('12065550100'), fullName: 'Ignored' });
            expect(store.has('webtexting:vcard:')).toBe(false);

            // Corrupt JSON & non-object JSON values
            store.set('webtexting:vcard:corrupt', '{not-json');
            expect(loadContactCard('corrupt', '12065550100')).toEqual(emptyContactCard('12065550100'));
            store.set('webtexting:vcard:array', '["a","b"]');
            expect(loadContactCard('array', '12065550100')).toEqual(emptyContactCard('12065550100'));
            store.set('webtexting:vcard:primitive', '"hello"');
            expect(loadContactCard('primitive', '12065550100')).toEqual(emptyContactCard('12065550100'));

            // QuotaExceededError swallowed cleanly
            throwOnSet = true;
            expect(() => saveContactCard('ext-1', { ...emptyContactCard('12065550100'), fullName: 'Boom' })).not.toThrow();
        } finally {
            vi.unstubAllGlobals();
        }
    });

    test('detects vCard attachments, validates attachment URL schemes, and extracts filenames', async () => {
        const { isVCardAttachment, sanitizeAttachmentUrl, extractAttachmentFilename } = await import('./lib/vcard');

        expect(isVCardAttachment('TEXT/VCARD', null)).toBe(true);
        expect(isVCardAttachment('text/x-vcard; charset=utf-8', null)).toBe(true);
        expect(isVCardAttachment('text/directory; profile=vCard', null)).toBe(true);
        expect(isVCardAttachment('application/vcard', null)).toBe(true);
        expect(isVCardAttachment('application/octet-stream', 'https://s3.example.com/outbound/id/jane-doe.vcf?X-Amz-Signature=abc')).toBe(true);
        expect(isVCardAttachment('image/png', 'https://s3.example.com/outbound/id/card.vcf.png')).toBe(false);

        expect(sanitizeAttachmentUrl('https://s3.example.com/a.vcf')).toBe('https://s3.example.com/a.vcf');
        expect(sanitizeAttachmentUrl('http://s3.example.com/a.vcf')).toBe('http://s3.example.com/a.vcf');
        expect(sanitizeAttachmentUrl('javascript:alert(1)')).toBeNull();
        expect(sanitizeAttachmentUrl('data:text/html,<script>alert(1)</script>')).toBeNull();
        expect(sanitizeAttachmentUrl('blob:https://example.com/123', false)).toBeNull();
        expect(sanitizeAttachmentUrl('blob:https://example.com/123', true)).toBe('blob:https://example.com/123');

        expect(extractAttachmentFilename('https://s3.example.com/outbound/uuid/jane-doe.vcf?sig=1')).toBe('jane-doe.vcf');
    });

    test('SendBox attaches vCard with Content-Type, deduplicates vCards, revokes image blobs, and clears on switch/unmount', async () => {
        const SendBox = (await import('./components/SendBox/SendBox.vue')).default as any;

        const fetchCalls: Array<{ url: string; init: RequestInit | undefined }> = [];
        const fetchSpy = vi.spyOn(globalThis, 'fetch').mockImplementation(async (input: any, init?: RequestInit) => {
            const url = String(input);
            fetchCalls.push({ url, init });
            if (url === 'upload.php') {
                return {
                    ok: true,
                    status: 200,
                    json: async () => ({
                        upload_url: 'https://s3.example.com/presigned-put',
                        download_url: 'https://s3.example.com/bucket/outbound/u1/jane-doe.vcf',
                        signed_download_url: 'https://s3.example.com/bucket/outbound/u1/jane-doe.vcf?X-Amz-Signature=sig',
                        content_type: 'text/vcard; charset=utf-8',
                    }),
                } as unknown as Response;
            }
            return { ok: true, status: 200 } as unknown as Response;
        });

        let blobSeq = 0;
        const createUrlSpy = vi.spyOn(URL, 'createObjectURL').mockImplementation(() => `blob:mock-${++blobSeq}`);
        const revokeUrlSpy = vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {});

        try {
            const ctx: any = {
                ...SendBox.data(),
                location: 'Conversation',
                ownNumber: '12065550100',
                remoteNumber: '14255550199',
                extensionUUID: 'ext-1',
                effectiveExtensionUUID: 'ext-1',
                draftConversationKey: '14255550199',
                $refs: {},
                $nextTick: (cb: () => void) => cb(),
            };
            for (const [k, fn] of Object.entries(SendBox.methods)) {
                ctx[k] = (fn as Function).bind(ctx);
            }

            // 1. Attach vCard: creates text/vcard File, does NOT allocate blob URL, sends Content-Type on POST & PUT
            ctx.vcardForm = {
                fullName: 'Jane Doe',
                organization: 'Accelerate Networks',
                title: '',
                phone: '12065550100',
                email: '',
                website: '',
                address: '',
                note: '',
            };
            ctx.vcardPanelOpen = true;
            ctx.attachContactCard();
            expect(ctx.pendingAttachments).toHaveLength(1);
            expect(ctx.pendingAttachments[0].file.type).toBe('text/vcard');
            expect(ctx.pendingAttachments[0].previewURL).toBe('');
            expect(createUrlSpy).not.toHaveBeenCalled();

            await ctx.pendingAttachments[0].upload;
            expect(ctx.pendingAttachments[0].signedDownloadURL).toContain('X-Amz-Signature=sig');
            expect(fetchCalls[0].url).toBe('upload.php');
            expect(JSON.parse(String(fetchCalls[0].init?.body))).toEqual({
                filename: 'jane-doe.vcf',
                content_type: 'text/vcard; charset=utf-8',
            });
            expect(fetchCalls[1].url).toBe('https://s3.example.com/presigned-put');
            expect((fetchCalls[1].init?.headers as Record<string, string>)?.['Content-Type']).toBe('text/vcard; charset=utf-8');

            // 2. Second attach replaces first pending vCard instead of duplicating
            ctx.vcardForm.fullName = 'Jane Updated';
            ctx.attachContactCard();
            expect(ctx.pendingAttachments).toHaveLength(1);
            expect(ctx.pendingAttachments[0].file.name).toBe('jane-updated.vcf');

            // 3. Image attachment creates blob URL and removeAttachment revokes it
            const imgFile = new File([new Uint8Array([1, 2, 3])], 'photo.png', { type: 'image/png' });
            ctx.attachPendingAttachment(imgFile);
            expect(createUrlSpy).toHaveBeenCalledTimes(1);
            const imgPending = ctx.pendingAttachments[ctx.pendingAttachments.length - 1];
            expect(imgPending.previewURL).toBe('blob:mock-1');
            ctx.removeAttachment(imgPending);
            expect(revokeUrlSpy).toHaveBeenCalledWith('blob:mock-1');

            // 4. Switching conversations clears pending attachments, revokes image blobs, and closes vCard panel
            ctx.attachPendingAttachment(new File([new Uint8Array([4, 5])], 'photo2.png', { type: 'image/png' }));
            ctx.vcardPanelOpen = true;
            SendBox.watch.draftConversationKey.call(ctx, '14255550200', '14255550199');
            expect(ctx.pendingAttachments).toHaveLength(0);
            expect(ctx.vcardPanelOpen).toBe(false);
            expect(revokeUrlSpy).toHaveBeenCalledWith('blob:mock-2');

            // 5. beforeUnmount revokes any remaining pending attachment object URLs
            ctx.attachPendingAttachment(new File([new Uint8Array([6, 7])], 'photo3.png', { type: 'image/png' }));
            SendBox.beforeUnmount.call(ctx);
            expect(ctx.pendingAttachments).toHaveLength(0);
            expect(revokeUrlSpy).toHaveBeenCalledWith('blob:mock-3');
        } finally {
            fetchSpy.mockRestore();
            createUrlSpy.mockRestore();
            revokeUrlSpy.mockRestore();
        }
    });

    test('Message mounted() handles vCard params, uppercase IMAGE/JPEG, signed previewURL, and blocks javascript: URLs', async () => {
        const MessageComp = (await import('./components/message/Message.vue')).default as any;

        const runMounted = async (cpim: Record<string, any>) => {
            const ctx: any = {
                ...MessageComp.data(),
                message: {
                    id: 'm1',
                    direction: 'outgoing',
                    timestamp: moment.utc('2026-12-23T00:00:00Z'),
                    cpim,
                },
            };
            await MessageComp.mounted.call(ctx);
            return ctx;
        };

        // 1. text/x-vcard; charset=utf-8 renders card link using signed previewURL and filename
        const vcardCtx = await runMounted({
            fileContentType: 'text/x-vcard; charset=utf-8',
            fileURL: 'https://s3.example.com/bucket/outbound/u1/jane-doe.vcf',
            previewURL: 'https://s3.example.com/bucket/outbound/u1/jane-doe.vcf?X-Amz-Signature=sig',
        });
        expect(vcardCtx.download).toBe('https://s3.example.com/bucket/outbound/u1/jane-doe.vcf?X-Amz-Signature=sig');
        expect(vcardCtx.downloadIsVCard).toBe(true);
        expect(vcardCtx.downloadFilename).toBe('jane-doe.vcf');

        // 2. Uppercase IMAGE/JPEG embeds image
        const imgCtx = await runMounted({
            fileContentType: 'IMAGE/JPEG',
            fileURL: 'https://s3.example.com/bucket/photo.jpg',
        });
        expect(imgCtx.embedImage).toBe('https://s3.example.com/bucket/photo.jpg');
        expect(imgCtx.download).toBeNull();

        // 3. javascript: URL renders neither download nor embedImage
        const xssDownloadCtx = await runMounted({
            fileContentType: 'text/vcard',
            fileURL: 'javascript:alert(1)',
        });
        expect(xssDownloadCtx.download).toBeNull();
        expect(xssDownloadCtx.embedImage).toBeNull();

        const xssImgCtx = await runMounted({
            fileContentType: 'image/png',
            fileURL: 'javascript:alert(1)',
        });
        expect(xssImgCtx.embedImage).toBeNull();
    });
});

describe('#1 Outbound SMS/MMS delivery & failure reporting', () => {
    test('sendMessage POSTs JSON without leaking message body in query string and normalizes success/failure/network errors', async () => {
        const { sendMessage } = await import('./lib/sendMessage');
        const msg: any = {
            direction: 'outgoing',
            contentType: 'text/plain',
            timestamp: moment.utc('2026-12-23T01:00:00Z'),
            id: 'msg-1',
            from: '12065550100',
            to: '14255550199',
            body: 'Secret OTP 991234',
        };

        // 1. Success (200 JSON) — no query string on URL
        const fetchSpy = vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce({
            ok: true,
            status: 200,
            statusText: 'OK',
            text: async () => JSON.stringify({ id: 'msg-1', key: '14255550199', delivered: true, statusCode: 200, ReasonPhrase: 'OK' }),
        } as unknown as Response);
        try {
            const okRes = await sendMessage(msg);
            expect(fetchSpy).toHaveBeenCalledWith('/app/webtexting/outbound-hook.php', expect.objectContaining({
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
            }));
            expect(String(fetchSpy.mock.calls[0][0])).not.toContain('?');
            expect(okRes.delivered).toBe(true);
            expect(okRes.statusCode).toBe(200);
            expect(okRes.error).toBeUndefined();

            // 2. Carrier rejection (502 JSON)
            fetchSpy.mockResolvedValueOnce({
                ok: false,
                status: 502,
                statusText: 'Bad Gateway',
                text: async () => JSON.stringify({ id: 'msg-1', delivered: false, statusCode: 503, ReasonPhrase: 'Service Unavailable', error: 'Carrier temporarily unavailable' }),
            } as unknown as Response);
            const failRes = await sendMessage(msg);
            expect(failRes.delivered).toBe(false);
            expect(failRes.statusCode).toBe(503);
            expect(failRes.error).toBe('Carrier temporarily unavailable');

            // 3. Non-JSON 500 HTML response does not crash JSON.parse
            fetchSpy.mockResolvedValueOnce({
                ok: false,
                status: 500,
                statusText: 'Internal Server Error',
                text: async () => '<html>500 Error</html>',
            } as unknown as Response);
            const htmlRes = await sendMessage(msg);
            expect(htmlRes.delivered).toBe(false);
            expect(htmlRes.statusCode).toBe(500);
            expect(htmlRes.error).toContain('HTTP 500');

            // 4. Fail-closed on 200 empty body, 200 HTML, and 200 with delivered: false
            fetchSpy.mockResolvedValueOnce({
                ok: true,
                status: 200,
                statusText: 'OK',
                text: async () => '',
            } as unknown as Response);
            expect((await sendMessage(msg)).delivered).toBe(false);

            fetchSpy.mockResolvedValueOnce({
                ok: true,
                status: 200,
                statusText: 'OK',
                text: async () => '<b>PHP Warning</b>',
            } as unknown as Response);
            expect((await sendMessage(msg)).delivered).toBe(false);

            fetchSpy.mockResolvedValueOnce({
                ok: true,
                status: 200,
                statusText: 'OK',
                text: async () => JSON.stringify({ delivered: false, statusCode: 502, error: 'Carrier error' }),
            } as unknown as Response);
            const explicitFalse = await sendMessage(msg);
            expect(explicitFalse.delivered).toBe(false);
            expect(explicitFalse.error).toBe('Carrier error');

            // 5. Network rejection returns clean structured failure warning about uncertain delivery
            fetchSpy.mockRejectedValueOnce(new TypeError('Failed to fetch'));
            const netRes = await sendMessage(msg);
            expect(netRes.delivered).toBe(false);
            expect(netRes.statusCode).toBe(0);
            expect(netRes.ReasonPhrase).toBe('Network Error');
            expect(netRes.error).toContain('Could not confirm whether your message was sent');
        } finally {
            fetchSpy.mockRestore();
        }
    });

    test('normalizeDeliveredStatus handles booleans, postgres t/f strings, and null/undefined; updateMessageStatus flips pending bubble to false', async () => {
        const { normalizeDeliveredStatus, updateMessageStatus } = await import('./lib/global');
        expect(normalizeDeliveredStatus(true)).toBe(true);
        expect(normalizeDeliveredStatus('t')).toBe(true);
        expect(normalizeDeliveredStatus(false)).toBe(false);
        expect(normalizeDeliveredStatus('f')).toBe(false);
        expect(normalizeDeliveredStatus(null)).toBeUndefined();
        expect(normalizeDeliveredStatus(undefined)).toBeUndefined();

        state.conversations['14255550199'] = [{
            id: 'inflight-1',
            direction: 'outgoing',
            contentType: 'text/plain',
            timestamp: moment.utc('2026-12-23T01:00:00Z'),
            from: '12065550100',
            to: '14255550199',
            body: 'test',
            delivered: undefined,
        }];
        try {
            updateMessageStatus('14255550199', 'inflight-1', false);
            expect(state.conversations['14255550199'][0].delivered).toBe(false);
        } finally {
            delete state.conversations['14255550199'];
        }
    });

    test('AlertFactory stacks, caps, dismisses individual alerts, and cleans up message-failed listeners on unmount', async () => {
        const AlertFactory = (await import('./components/Alerts/AlertFactory.vue')).default as any;
        const ctx: any = { ...AlertFactory.data() };
        for (const [k, fn] of Object.entries(AlertFactory.methods)) {
            ctx[k] = (fn as Function).bind(ctx);
        }
        AlertFactory.mounted.call(ctx);
        try {
            for (let i = 1; i <= 7; i++) {
                emitter.emit('message-failed', { error: `Fail ${i}`, statusCode: 502, ReasonPhrase: 'Bad Gateway' });
            }
            expect(ctx.AlertList).toHaveLength(5);
            expect(ctx.AlertList[0].error).toBe('Fail 3');
            const keyToRemove = ctx.AlertList[0]._key;
            ctx.RemoveAlert(keyToRemove);
            expect(ctx.AlertList).toHaveLength(4);
            expect(ctx.AlertList.some((a: any) => a._key === keyToRemove)).toBe(false);
        } finally {
            AlertFactory.beforeUnmount.call(ctx);
        }
        const countBefore = ctx.AlertList.length;
        emitter.emit('message-failed', { error: 'After unmount', statusCode: 500 });
        expect(ctx.AlertList).toHaveLength(countBefore);
    });
});

describe('#56 Automated Keyword Responses (STOP/HELP/INFO/START)', () => {
    test('parses, normalizes, deduplicates trigger keywords, rejects NUL/overlong, and excludes YES from START preset', async () => {
        const {
            TEMPLATE_TYPE_QUICK_RESPONSE,
            TEMPLATE_TYPE_KEYWORD_AUTO_RESPONSE,
            KEYWORD_AUTO_RESPONSE_PRESETS,
            isKeywordAutoResponseType,
            normalizeTriggerKeyword,
            parseTriggerKeywords,
            formatTriggerKeywords,
            bodyMatchesAnyKeyword,
        } = await import('./lib/keywordTemplates');

        expect(isKeywordAutoResponseType(TEMPLATE_TYPE_KEYWORD_AUTO_RESPONSE)).toBe(true);
        expect(isKeywordAutoResponseType('  keyword auto-response ')).toBe(true);
        expect(isKeywordAutoResponseType(TEMPLATE_TYPE_QUICK_RESPONSE)).toBe(false);
        expect(isKeywordAutoResponseType(null)).toBe(false);

        expect(normalizeTriggerKeyword('STOP\0')).toBe('');
        expect(normalizeTriggerKeyword('a'.repeat(64))).toBe('A'.repeat(64));
        expect(normalizeTriggerKeyword('a'.repeat(65))).toBe('');
        expect(parseTriggerKeywords(' stop, unsubscribe; CANCEL, stop! , ')).toEqual([
            'STOP',
            'UNSUBSCRIBE',
            'CANCEL',
        ]);
        expect(formatTriggerKeywords('help!, info?')).toBe('HELP, INFO');
        expect(bodyMatchesAnyKeyword('STOP!', ['STOP', 'HELP'])).toBe(true);
        expect(bodyMatchesAnyKeyword('Your opt-out request has been received.', ['STOP'])).toBe(false);

        expect(KEYWORD_AUTO_RESPONSE_PRESETS.map((p) => p.id)).toEqual(['stop', 'help', 'info', 'start']);
        const startPreset = KEYWORD_AUTO_RESPONSE_PRESETS.find((p) => p.id === 'start')!;
        expect(parseTriggerKeywords(startPreset.keywords)).not.toContain('YES');
        const stopPreset = KEYWORD_AUTO_RESPONSE_PRESETS.find((p) => p.id === 'stop')!;
        expect(stopPreset.body).not.toContain('will no longer receive');
    });

    test('TemplatesForm validates keywords/loops, hydrates existing rule from route query, TemplatePreview shows badge, and SendBox filters auto-replies at runtime', async () => {
        const TemplatesForm = (await import('./components/TemplatesForm/TemplatesForm.vue')).default as any;
        const TemplatePreview = (await import('./components/TemplatePreview/TemplatePreview.vue')).default as any;
        const SendBox = (await import('./components/SendBox/SendBox.vue')).default as any;
        const { KEYWORD_AUTO_RESPONSE_PRESETS } = await import('./lib/keywordTemplates');

        const emitted: any[] = [];
        const onEdit = (p: any) => emitted.push(p);
        emitter.on('edit-template', onEdit);
        try {
            const routeQuery = {
                email_template_uuid: 'tpl-123',
                template_type: 'Keyword Auto-Response',
                template_name: 'Existing HELP',
                template_subject: 'HELP',
                template_body: 'Call support.',
                template_enabled: 'true',
            };
            const ctx: any = {
                $route: { query: routeQuery },
                $router: { push: vi.fn() },
                ...TemplatesForm.data.call({ $route: { query: routeQuery } }),
            };
            Object.defineProperty(ctx, 'isKeywordAutoResponse', {
                get: () => TemplatesForm.computed.isKeywordAutoResponse.call(ctx),
            });
            for (const [k, fn] of Object.entries(TemplatesForm.methods)) {
                ctx[k] = (fn as Function).bind(ctx);
            }

            // Hydrates existing keyword rule cleanly from route query
            expect(ctx.formInputs.template_uuid).toBe('tpl-123');
            expect(ctx.isKeywordAutoResponse).toBe(true);
            expect(ctx.formInputs.subject).toBe('HELP');

            // Rejects empty trigger keywords
            ctx.formInputs.subject = '   ';
            ctx.requestTemplateSave({ preventDefault: vi.fn() } as any);
            expect(ctx.formError).toContain('trigger keyword');
            expect(emitted).toHaveLength(0);

            // Rejects self-loop body matching its own keyword
            ctx.formInputs.subject = 'PING';
            ctx.formInputs.body = 'ping!';
            ctx.requestTemplateSave({ preventDefault: vi.fn() } as any);
            expect(ctx.formError).toContain('auto-reply loops');
            expect(emitted).toHaveLength(0);

            // Preset applies cleanly when fields are cleared
            ctx.formInputs.templateName = '';
            ctx.formInputs.subject = '';
            ctx.formInputs.body = '';
            ctx.applyKeywordPreset(KEYWORD_AUTO_RESPONSE_PRESETS[0]);
            ctx.requestTemplateSave({ preventDefault: vi.fn() } as any);
            expect(ctx.formError).toBe('');
            expect(emitted).toHaveLength(1);
            expect(emitted[0].templateType).toBe('Keyword Auto-Response');
            expect(emitted[0].subject).toBe('STOP, UNSUBSCRIBE');
        } finally {
            emitter.off('edit-template', onEdit);
        }

        // TemplatePreview computed badge flag
        expect(TemplatePreview.computed.isAutoReply.call({ templateType: 'Keyword Auto-Response' })).toBe(true);
        expect(TemplatePreview.computed.isAutoReply.call({ templateType: 'Quick Response' })).toBe(false);

        // SendBox runtime onTemplates filters out Keyword Auto-Response rows
        const prevWin = (globalThis as any).window;
        (globalThis as any).window = { addEventListener: vi.fn(), removeEventListener: vi.fn() };
        const sbCtx: any = {
            ...SendBox.data.call({ $route: { params: {}, query: {} } }),
            $route: { params: {}, query: {} },
            $refs: {},
            $nextTick: (cb: Function) => cb(),
            clearPendingAttachments: vi.fn(),
            clearScheduledDueTimer: vi.fn(),
            effectiveExtensionUUID: 'ext-1',
            draftConversationKey: '',
        };
        SendBox.mounted.call(sbCtx);
        try {
            emitter.emit('backfill-template-complete', [
                { email_template_uuid: 'q1', template_name: 'Greeting', template_type: 'Quick Response', template_enabled: 'true', template_body: 'Hi!' },
                { email_template_uuid: 'k1', template_name: 'STOP', template_type: 'Keyword Auto-Response', template_enabled: 'true', template_body: 'Opted out.' },
                { email_template_uuid: 'q2', template_name: 'Off', template_type: 'Quick Response', template_enabled: 'false', template_body: 'Disabled' },
            ]);
            expect(sbCtx.templates.map((t: any) => t.email_template_uuid)).toEqual(['q1']);
        } finally {
            SendBox.beforeUnmount.call(sbCtx);
            if (prevWin === undefined) {
                delete (globalThis as any).window;
            } else {
                (globalThis as any).window = prevWin;
            }
        }
    });
});

describe('#57 Scheduled Messages', () => {
    test('validates local datetime inputs, converts to UTC ISO-8601, and computes presets cleanly', async () => {
        const {
            defaultScheduleInputValue,
            presetInOneHour,
            presetTomorrowMorning,
            localDateTimeToUtcIso,
            formatDateForLocalInput,
        } = await import('./lib/scheduledMessages');

        const base = new Date(2026, 11, 25, 14, 7, 0, 0);
        expect(defaultScheduleInputValue(base)).toBe('2026-12-25T14:15');
        expect(presetInOneHour(base)).toBe('2026-12-25T15:07');
        expect(presetTomorrowMorning(base)).toBe('2026-12-26T09:00');

        const ok = localDateTimeToUtcIso(formatDateForLocalInput(new Date(base.getTime() + 3600_000)), base);
        expect(ok.ok).toBe(true);
        if (ok.ok) {
            expect(ok.utcIso).toMatch(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/);
        }

        // Rejects past, invalid calendar dates (Feb 30), and > 365 days out
        expect(localDateTimeToUtcIso('2026-12-25T14:07', base).ok).toBe(false);
        expect(localDateTimeToUtcIso('2026-02-30T10:00', base).ok).toBe(false);
        expect(localDateTimeToUtcIso('2028-01-15T10:00', base).ok).toBe(false);
        expect(localDateTimeToUtcIso('not-a-date', base).ok).toBe(false);
    });

    test('create/fetch/cancel scheduled messages API helpers handle success and error responses', async () => {
        const {
            fetchScheduledMessages,
            createScheduledMessage,
            cancelScheduledMessage,
        } = await import('./lib/scheduledMessages');

        const origFetch = globalThis.fetch;
        try {
            globalThis.fetch = vi.fn(async (url: any, init: any) => {
                if (String(url).includes('remote_number=')) {
                    return {
                        ok: true,
                        json: async () => ({
                            ok: true,
                            scheduled_messages: [
                                {
                                    scheduled_message_uuid: 's-1',
                                    local_number: '12065550100',
                                    remote_number: '14255550199',
                                    message: 'Hello later',
                                    scheduled_at: '2026-12-26T17:00:00Z',
                                    status: 'pending',
                                },
                            ],
                        }),
                    } as any;
                }
                const body = JSON.parse(init.body);
                if (body.action === 'create') {
                    return {
                        ok: true,
                        json: async () => ({
                            ok: true,
                            scheduled_message: {
                                scheduled_message_uuid: 's-2',
                                local_number: '12065550100',
                                remote_number: body.remote_number,
                                message: body.message,
                                scheduled_at: body.scheduled_at,
                                status: 'pending',
                            },
                        }),
                    } as any;
                }
                return {
                    ok: true,
                    json: async () => ({ ok: true, cancelled: true }),
                } as any;
            }) as any;

            const list = await fetchScheduledMessages('ext-1', '14255550199');
            expect(list.ok).toBe(true);
            if (list.ok) {
                expect(list.items).toHaveLength(1);
                expect(list.items[0].scheduled_message_uuid).toBe('s-1');
            }

            const created = await createScheduledMessage({
                extensionUUID: 'ext-1',
                remoteNumber: '14255550199',
                message: 'Follow up',
                scheduledAtUtc: '2026-12-26T18:00:00.000Z',
            });
            expect(created.ok).toBe(true);
            if (created.ok) {
                expect(created.item.scheduled_message_uuid).toBe('s-2');
            }

            const cancelled = await cancelScheduledMessage('ext-1', 's-2');
            expect(cancelled.ok).toBe(true);

            // Error handling on HTTP 409
            globalThis.fetch = vi.fn(async () => ({
                ok: false,
                status: 409,
                json: async () => ({ error: 'Already sent' }),
            })) as any;
            const cancelFail = await cancelScheduledMessage('ext-1', 's-2');
            expect(cancelFail.ok).toBe(false);
            if (!cancelFail.ok) {
                expect(cancelFail.status).toBe(409);
                expect(cancelFail.error).toBe('Already sent');
            }
        } finally {
            globalThis.fetch = origFetch;
        }
    });

    test('SendBox schedule guards: blocks attachments, protects against mid-request conversation switch, and surfaces 409 cancel errors', async () => {
        const SendBox = (await import('./components/SendBox/SendBox.vue')).default as any;
        const { presetInOneHour } = await import('./lib/scheduledMessages');
        const origFetch = globalThis.fetch;

        const makeCtx = () => {
            const ctx: any = {
                ...SendBox.data.call({ $route: { params: {}, query: {} } }),
                location: 'Conversation',
                remoteNumber: '14255550199',
                groupUUID: '',
                extensionUUID: 'ext-1',
                $route: { params: {}, query: {} },
                $refs: {},
                $nextTick: (cb: Function) => cb(),
            };
            Object.defineProperty(ctx, 'draftConversationKey', {
                get: () => SendBox.computed.draftConversationKey.call(ctx),
            });
            Object.defineProperty(ctx, 'effectiveExtensionUUID', {
                get: () => SendBox.computed.effectiveExtensionUUID.call(ctx),
            });
            Object.defineProperty(ctx, 'canScheduleCurrentConversation', {
                get: () => SendBox.computed.canScheduleCurrentConversation.call(ctx),
            });
            for (const [k, fn] of Object.entries(SendBox.methods)) {
                ctx[k] = (fn as Function).bind(ctx);
            }
            return ctx;
        };

        try {
            // 1. Attachments block
            const ctx1 = makeCtx();
            ctx1.pendingAttachments = [{ file: { name: 'pic.jpg', type: 'image/jpeg' } }];
            ctx1.enteredText = 'Hello';
            ctx1.scheduleDateTime = presetInOneHour();
            await ctx1.submitScheduledMessage();
            expect(ctx1.scheduleError).toContain('text-only SMS');

            // 2. Switching conversations mid-request does NOT wipe new conversation text or pollute its queue
            let resolveCreate!: (v: any) => void;
            globalThis.fetch = vi.fn(
                () =>
                    new Promise((resolve) => {
                        resolveCreate = resolve;
                    })
            ) as any;

            const ctx2 = makeCtx();
            ctx2.enteredText = 'Message for Alice';
            ctx2.scheduleDateTime = presetInOneHour();
            const pendingSubmit = ctx2.submitScheduledMessage();

            // Simulate user switching to Bob while request is still in-flight
            ctx2.remoteNumber = '12065550188';
            ctx2._scheduledRequestSeq++;
            ctx2.enteredText = 'Draft for Bob';
            ctx2.scheduledMessages = [];

            resolveCreate({
                ok: true,
                json: async () => ({
                    ok: true,
                    scheduled_message: {
                        scheduled_message_uuid: 's-alice',
                        local_number: '12065550100',
                        remote_number: '14255550199',
                        message: 'Message for Alice',
                        scheduled_at: '2026-12-26T18:00:00Z',
                        status: 'pending',
                    },
                }),
            });
            await pendingSubmit;
            expect(ctx2.enteredText).toBe('Draft for Bob');
            expect(ctx2.scheduledMessages).toHaveLength(0);

            // 3. Cancel 409 shows scheduleQueueError (visible outside panel) and refreshes queue
            let calls = 0;
            globalThis.fetch = vi.fn(async () => {
                calls++;
                if (calls === 1) {
                    return { ok: false, status: 409, json: async () => ({ error: 'Already sent' }) } as any;
                }
                return { ok: true, json: async () => ({ ok: true, scheduled_messages: [] }) } as any;
            }) as any;

            const ctx3 = makeCtx();
            ctx3.scheduledMessages = [
                {
                    scheduled_message_uuid: 's-stale',
                    local_number: '12065550100',
                    remote_number: '14255550199',
                    message: 'Stale',
                    scheduled_at: '2026-12-26T18:00:00Z',
                    status: 'pending',
                },
            ];
            await ctx3.cancelScheduledItem(ctx3.scheduledMessages[0]);
            expect(ctx3.scheduleQueueError).toBe('Already sent');
            expect(calls).toBe(2);
            expect(ctx3.scheduledMessages).toHaveLength(0);
            ctx3.clearScheduledDueTimer();
        } finally {
            globalThis.fetch = origFetch;
        }
    });
});

describe('#35 Automatic Missed Call Text Response', () => {
    test('fetchMissedCallAutoResponse and saveMissedCallAutoResponse handle success and failure cleanly', async () => {
        const {
            fetchMissedCallAutoResponse,
            saveMissedCallAutoResponse,
            MISSED_CALL_COOLDOWN_OPTIONS,
        } = await import('./lib/missedCallAutoResponse');

        expect(MISSED_CALL_COOLDOWN_OPTIONS.map((o) => o.value)).toEqual([15, 30, 60, 240, 1440]);
        const origFetch = globalThis.fetch;
        try {
            globalThis.fetch = vi.fn(async (_url: any, init: any) => {
                if (init?.method === 'GET') {
                    return {
                        ok: true,
                        json: async () => ({
                            ok: true,
                            local_number: '12065550100',
                            rule: {
                                auto_response_uuid: 'ar-1',
                                local_number: '12065550100',
                                template_uuid: 'tpl-1',
                                custom_message: 'Sorry we missed you!',
                                enabled: true,
                                cooldown_minutes: 60,
                            },
                        }),
                    } as any;
                }
                const body = JSON.parse(init.body);
                return {
                    ok: true,
                    json: async () => ({
                        ok: true,
                        rule: {
                            auto_response_uuid: 'ar-1',
                            local_number: '12065550100',
                            template_uuid: body.template_uuid || null,
                            custom_message: body.custom_message,
                            enabled: body.enabled,
                            cooldown_minutes: body.cooldown_minutes,
                        },
                    }),
                } as any;
            }) as any;

            const fetched = await fetchMissedCallAutoResponse('ext-1');
            expect(fetched.ok).toBe(true);
            if (fetched.ok) {
                expect(fetched.localNumber).toBe('12065550100');
                expect(fetched.rule?.enabled).toBe(true);
            }

            const saved = await saveMissedCallAutoResponse({
                extensionUUID: 'ext-1',
                enabled: true,
                templateUuid: 'tpl-1',
                customMessage: 'Fallback text',
                cooldownMinutes: 30,
            });
            expect(saved.ok).toBe(true);
            if (saved.ok) {
                expect(saved.rule.cooldown_minutes).toBe(30);
            }

            globalThis.fetch = vi.fn(async () => ({
                ok: false,
                status: 400,
                json: async () => ({ error: 'Invalid cooldown' }),
            })) as any;
            const err = await saveMissedCallAutoResponse({
                extensionUUID: 'ext-1',
                enabled: true,
                templateUuid: null,
                customMessage: '',
                cooldownMinutes: 1,
            });
            expect(err.ok).toBe(false);
            if (!err.ok) {
                expect(err.error).toBe('Invalid cooldown');
            }
        } finally {
            globalThis.fetch = origFetch;
        }
    });

    test('formatMissedCallNumber, snapCooldownOption, and TemplatesMenu UI guards (no-number, blank fallback, extension switch, missing template)', async () => {
        const { formatMissedCallNumber, snapCooldownOption } = await import('./lib/missedCallAutoResponse');
        const TemplatesMenu = (await import('./components/TemplatesMenu/TemplatesMenu.vue')).default as any;

        expect(formatMissedCallNumber('12065550100')).toBe('(206) 555-0100');
        expect(formatMissedCallNumber('2065550100')).toBe('(206) 555-0100');
        expect(snapCooldownOption(45)).toBe(30);
        expect(snapCooldownOption(90)).toBe(60);
        expect(snapCooldownOption(1000)).toBe(1440);

        const origFetch = globalThis.fetch;
        try {
            // 1. No texting number assigned -> loads cleanly with empty localNumber
            globalThis.fetch = vi.fn(async () => ({
                ok: true,
                json: async () => ({
                    ok: true,
                    local_number: '',
                    local_numbers: [],
                    rule: null,
                    template_missing: false,
                    last_activity: null,
                }),
            })) as any;

            const ctx: any = {
                ...TemplatesMenu.data(),
                extensionUUID: 'ext-no-num',
                extension_uuid: '',
                $route: { query: {} },
                effectiveExtensionUUID: 'ext-no-num',
                ...TemplatesMenu.methods,
            };
            await ctx.loadMissedCallSettings();
            expect(ctx.missedCallLoaded).toBe(true);
            expect(ctx.missedCallLocalNumber).toBe('');
            expect(ctx.missedCallError).toBe('');

            // 2. Enabling with blank message is blocked client-side before fetch
            const fetchSpy = vi.fn();
            globalThis.fetch = fetchSpy as any;
            ctx.missedCallLocalNumber = '12065550100';
            ctx.missedCallEnabled = true;
            ctx.missedCallTemplateUuid = 'tpl-1';
            ctx.missedCallCustomMessage = '   ';
            await ctx.submitMissedCallSettings();
            expect(ctx.missedCallError).toContain('fallback message');
            expect(fetchSpy).not.toHaveBeenCalled();

            // 3. Stale response from old extension is ignored after switching extension
            let resolveOld!: (v: any) => void;
            const oldPromise = new Promise((r) => { resolveOld = r; });
            let callNum = 0;
            globalThis.fetch = vi.fn(async () => {
                callNum++;
                if (callNum === 1) {
                    return oldPromise;
                }
                return {
                    ok: true,
                    json: async () => ({
                        ok: true,
                        local_number: '14255550199',
                        local_numbers: ['14255550199'],
                        rule: {
                            local_number: '14255550199',
                            template_uuid: 'tpl-deleted',
                            template_name: 'Old Template',
                            custom_message: 'Fallback reply',
                            enabled: true,
                            cooldown_minutes: 90,
                            template_missing: true,
                        },
                        template_missing: true,
                        last_activity: {
                            status: 'sent',
                            caller_number: '12065550123',
                            error_message: null,
                            created_at: '2026-12-25T20:00:00Z',
                        },
                    }),
                };
            }) as any;

            ctx.effectiveExtensionUUID = 'ext-old';
            const firstLoad = ctx.loadMissedCallSettings();
            ctx.effectiveExtensionUUID = 'ext-new';
            ctx.resetMissedCallForm();
            const secondLoad = ctx.loadMissedCallSettings();
            await secondLoad;
            resolveOld({
                ok: true,
                json: async () => ({
                    ok: true,
                    local_number: '12065550100',
                    local_numbers: ['12065550100'],
                    rule: { local_number: '12065550100', custom_message: 'STALE', enabled: false, cooldown_minutes: 15 },
                }),
            });
            await firstLoad;
            expect(ctx.missedCallLocalNumber).toBe('14255550199');
            expect(ctx.missedCallCustomMessage).toBe('Fallback reply');
            expect(ctx.missedCallCooldown).toBe(60);
            expect(ctx.missedCallTemplateMissing).toBe(true);
            expect(TemplatesMenu.computed.hasUnavailableSelectedTemplate.call(ctx)).toBe(true);
            expect(TemplatesMenu.computed.lastActivitySummary.call(ctx)).toContain('Last activity: sent for (206) 555-0123');

            // 4. Deleting linked template clears template UUID and missing flag
            ctx.templatePreviews = [{ template_uuid: 'tpl-deleted', templateName: 'Old Template' }];
            ctx.removeTemplate('tpl-deleted');
            expect(ctx.missedCallTemplateUuid).toBe('');
            expect(ctx.missedCallTemplateMissing).toBe(false);
        } finally {
            globalThis.fetch = origFetch;
        }
    });
});

describe('#54 Unanswered Incoming SMS Email Alerts', () => {
    test('fetchUnansweredAlerts, saveUnansweredAlerts, and EmailForwardMenu UI guards work cleanly', async () => {
        const {
            fetchUnansweredAlerts,
            saveUnansweredAlerts,
            UNANSWERED_DELAY_OPTIONS,
            snapOption,
        } = await import('./lib/unansweredAlerts');
        const EmailForwardMenu = (await import('./components/EmailForwardMenu/EmailForwardMenu.vue')).default as any;

        expect(snapOption(20, UNANSWERED_DELAY_OPTIONS, 15)).toBe(15);
        expect(snapOption(90, UNANSWERED_DELAY_OPTIONS, 15)).toBe(60);

        const origFetch = globalThis.fetch;
        try {
            globalThis.fetch = vi.fn(async (_url: any, init: any) => {
                if (init?.method === 'GET') {
                    return {
                        ok: true,
                        json: async () => ({
                            ok: true,
                            local_number: '12065550100',
                            local_numbers: ['12065550100'],
                            suggested_email: 'vm@example.com',
                            setting: null,
                            last_activity: {
                                status: 'sent',
                                remote_number: '14255550199',
                                recipient_email: 'vm@example.com',
                                error_message: null,
                                created_at: '2026-12-25T21:00:00Z',
                            },
                        }),
                    } as any;
                }
                const body = JSON.parse(init.body);
                return {
                    ok: true,
                    json: async () => ({
                        ok: true,
                        setting: {
                            alert_setting_uuid: 'ua-1',
                            local_number: body.local_number || '12065550100',
                            email_address: body.email_address,
                            delay_minutes: body.delay_minutes,
                            cooldown_minutes: body.cooldown_minutes,
                            enabled: body.enabled,
                        },
                    }),
                } as any;
            }) as any;

            const fetched = await fetchUnansweredAlerts('ext-1');
            expect(fetched.ok).toBe(true);
            if (fetched.ok) {
                expect(fetched.suggestedEmail).toBe('vm@example.com');
            }

            const ctx: any = {
                ...EmailForwardMenu.data.call({ $props: { ownNumber: '12065550100' } }),
                $props: { ownNumber: '12065550100' },
                extensionUUID: 'ext-1',
                extension_uuid: '',
                $route: { query: {} },
                effectiveExtensionUUID: 'ext-1',
                ...EmailForwardMenu.methods,
            };
            await ctx.loadUnansweredAlertSettings();
            expect(ctx.alertLoaded).toBe(true);
            expect(ctx.alertEmail).toBe('vm@example.com');
            expect(EmailForwardMenu.computed.alertLastActivitySummary.call(ctx)).toContain('Last alert: Sent for (425) 555-0199');
            expect(EmailForwardMenu.computed.alertWorkerNotScheduled.call(ctx)).toBe(false);

            // Humanizes cooldown_active & surfaces worker-not-scheduled warning when enabled with no heartbeat
            ctx.alertEnabled = true;
            ctx.alertWorkerLastRunAt = null;
            expect(EmailForwardMenu.computed.alertWorkerNotScheduled.call(ctx)).toBe(true);
            ctx.alertLastActivity = {
                status: 'skipped',
                remote_number: '14255550199',
                recipient_email: 'vm@example.com',
                error_message: 'cooldown_active',
                created_at: '2026-12-25T21:00:00Z',
            };
            expect(EmailForwardMenu.computed.alertLastActivitySummary.call(ctx)).toContain('Skipped (cooldown active)');

            // Blank email rejected client-side before fetch when enabled
            ctx.alertEnabled = true;
            ctx.alertEmail = 'invalid';
            await ctx.submitUnansweredAlertSettings();
            expect(ctx.alertError).toContain('valid email');

            // Valid save succeeds
            ctx.alertEmail = 'team@example.com';
            ctx.alertDelay = 30;
            await ctx.submitUnansweredAlertSettings();
            expect(ctx.alertError).toBe('');
            expect(ctx.alertSuccess).toContain('saved and enabled');

            const savedDirect = await saveUnansweredAlerts({
                extensionUUID: 'ext-1',
                localNumber: '12065550100',
                enabled: false,
                emailAddress: 'team@example.com',
                delayMinutes: 15,
                cooldownMinutes: 60,
            });
            expect(savedDirect.ok).toBe(true);
        } finally {
            globalThis.fetch = origFetch;
        }
    });
});
