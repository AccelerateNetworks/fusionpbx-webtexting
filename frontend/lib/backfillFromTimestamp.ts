import { CPIM } from './CPIM';
import { emitter, state, MessageData, normalizeDeliveredStatus } from './global';
import moment from 'moment';
import { BackfillMessages, insertMessageInHistory } from './backfill';
import { parseUtcTimestamp } from './timestamps';

type BackfillResponse = {
    messages: BackfillMessage[],
};
type BackfillMessage = {
    content_type: string,
    direction: string,
    from_number: string,
    group_uuid?: string,
    message: string,
    start_stamp: string,
    to_number: string,
    message_uuid: string,
    delivered?: boolean,
};
type backfillFromTimestampQuery = {
    extension_uuid: string,
    number?: string,
    group?: string,
    younger_than?: string,
}
const CLOCK_SKEW_OVERLAP_MS = 5000;
const MESSAGES_PAGE_LIMIT = 30;
const activeScopes = new Set<string>();

export async function backfillFromTimestamp(
    extensionUUID: string,
    timestamp?: string,
    remoteNumber?: string,
    group?: string,
) {
    if (!extensionUUID) {
        return;
    }
    const scopeKey = group ? `group:${group}` : remoteNumber ? `num:${remoteNumber}` : 'all';
    if (activeScopes.has(scopeKey)) {
        console.log("[backfill.fromTimestamp] skipping duplicate backfill request for", scopeKey);
        return;
    }
    activeScopes.add(scopeKey);
    try {
        const params: backfillFromTimestampQuery = { extension_uuid: extensionUUID };
        if (remoteNumber) {
            params.number = remoteNumber;
        }
        if (group) {
            params.group = group;
        }

        const anchorRaw = timestamp || state.currentSessionStartTime;
        const anchorMoment = parseUtcTimestamp(anchorRaw);
        if (anchorMoment) {
            // Rewind slightly so clock skew between browser and Postgres NOW() never drops a message;
            // insertMessageInHistory deduplicates by message_uuid so overlap is idempotent.
            params.younger_than = anchorMoment
                .clone()
                .subtract(CLOCK_SKEW_OVERLAP_MS, 'milliseconds')
                .toISOString();
        } else {
            params.younger_than = state.currentSessionStartTime;
        }

        const response: BackfillResponse = await fetch(
            '/app/webtexting/messages.php?' + new URLSearchParams(params).toString(),
        ).then((r) => r.json());

        if (response && Array.isArray(response.messages)) {
            console.log("[backfill.BackfillMessages] received", response.messages.length, "message from backlog");

            // M3: messages.php caps results at LIMIT 30 (newest-first). If the page is saturated,
            // there may be a gap between older cached history and these newest 30 messages.
            // Drop stale cached history so scrolling up or opening threads backfills cleanly with no hole.
            const saturated = response.messages.length >= MESSAGES_PAGE_LIMIT;
            const scopedConversationKey = group || remoteNumber;
            if (saturated) {
                if (scopedConversationKey) {
                    delete state.conversations[scopedConversationKey];
                    await BackfillMessages(extensionUUID, remoteNumber, group);
                    emitter.emit('scroll-to-bottom');
                    emitter.emit('backfill-poll-complete');
                    return;
                } else {
                    for (const existingKey of Object.keys(state.conversations)) {
                        delete state.conversations[existingKey];
                    }
                }
            }

            let insertedAny = false;
            let newestServerMs = -Infinity;
            let newestServerStamp: string | null = null;

            // M2: messages.php returns ORDER BY start_stamp DESC; iterate oldest -> newest
            // so the final update-last-message event per thread is always the newest message.
            for (let i = response.messages.length - 1; i >= 0; i--) {
                const m = response.messages[i];
                const parsedTs = parseUtcTimestamp(m.start_stamp) || moment.utc();
                if (parsedTs.valueOf() > newestServerMs) {
                    newestServerMs = parsedTs.valueOf();
                    newestServerStamp = parsedTs.toISOString();
                }

                let key: string | undefined;
                let normalized: MessageData | null = null;

                switch (m.content_type) {
                    case "text/plain":
                        key = m.direction === 'incoming' ? m.from_number : m.to_number;
                        normalized = {
                            direction: m.direction,
                            contentType: m.content_type,
                            timestamp: parsedTs,
                            id: m.message_uuid,
                            from: m.from_number,
                            to: m.to_number,
                            body: m.message,
                            delivered: normalizeDeliveredStatus(m.delivered),
                        };
                        break;
                    case "message/cpim":
                        if (m.group_uuid) {
                            key = m.group_uuid;
                        } else if (m.direction === 'incoming') {
                            key = m.from_number || m.to_number;
                        } else if (m.direction === 'outgoing') {
                            key = m.to_number || m.from_number;
                        }
                        if (key) {
                            normalized = {
                                direction: m.direction,
                                contentType: m.content_type,
                                timestamp: parsedTs,
                                id: m.message_uuid,
                                from: m.from_number,
                                to: m.to_number,
                                cpim: CPIM.fromString(m.message),
                                delivered: normalizeDeliveredStatus(m.delivered),
                            };
                        }
                        break;
                }

                if (key && normalized) {
                    const inserted = insertMessageInHistory(key, normalized);
                    if (inserted) {
                        insertedAny = true;
                        emitter.emit("update-last-message", normalized);
                    }
                }
            }

            if (insertedAny) {
                emitter.emit('scroll-to-bottom');
            }
            if (newestServerStamp && !remoteNumber && !group) {
                emitter.emit('last-checked-timestamp', newestServerStamp);
            }
        }

        emitter.emit('backfill-poll-complete');
    } catch (e) {
        console.log('[backfill.BackfillMessages] backfill error:', e);
    } finally {
        activeScopes.delete(scopeKey);
    }
}