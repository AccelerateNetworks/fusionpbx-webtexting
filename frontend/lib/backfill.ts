import { CPIM } from './CPIM';
import { emitter, state, MessageData, normalizeDeliveredStatus } from './global';
import moment from 'moment';
import { parseUtcTimestamp } from './timestamps';

type BackfillResponse = {
    messages: BackfilMessage[],
};

type BackfilMessage = {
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

type backfillQuery = {
    extension_uuid: string,
    number?: string,
    group?: string,
    older_than?: string,
}

let fetching = false;

export async function BackfillMessages(extensionUUID: string, remoteNumber?: string, group?: string): Promise<number> {
    if (fetching) {
        //console.log("[backfill.BackfillMessages] skipping duplicate backfill request");
        return -1;
    }
    fetching = true;
    let fetchedCount = 0;
    try {
        let params: backfillQuery = { extension_uuid: extensionUUID };
        let key = remoteNumber ? remoteNumber : group;
        if (remoteNumber) {
            params.number = remoteNumber;
        }

        if (group) {
            params.group = group;
        }
        //if state.conversations[key] exists we have already backfilled at least once
        const stateMessages = state.conversations[key];
        if (stateMessages) {
            if (stateMessages.length > 0 && stateMessages[0].id) {
                params.older_than = stateMessages[0].id;
            }
        }
        else {

        }

        // console.log(params)
        const response: BackfillResponse = await fetch('/app/webtexting/messages.php?' + new URLSearchParams(params).toString()).then(r => r.json());
        //console.log("[backfill.BackfillMessages] received", response.messages, "as backlog");
        if (response.messages) {
            fetchedCount = response.messages.length;
            console.log("[backfill.BackfillMessages] received", response.messages.length, "message from backlog");
            for (let i = 0; i < response.messages.length; i++) {
                let m = response.messages[i];
                const parsedTs = parseUtcTimestamp(m.start_stamp) || moment.utc();
                switch (m.content_type) {
                    case "text/plain":
                        //types
                        insertMessageInHistory(remoteNumber, {
                            direction: m.direction,
                            contentType: m.content_type,
                            timestamp: parsedTs,
                            id: m.message_uuid,
                            from: m.from_number,
                            to: m.to_number,
                            body: m.message,
                            delivered: normalizeDeliveredStatus(m.delivered),
                        });
                        break;
                    case "message/cpim":
                        if (group) {
                            key = group;
                        }
                        else {
                            key = remoteNumber;
                        }
                        insertMessageInHistory(key, {
                            direction: m.direction,
                            contentType: m.content_type,
                            timestamp: parsedTs,
                            id: m.message_uuid,
                            from: m.from_number,
                            to: m.to_number,
                            cpim: CPIM.fromString(m.message),
                            delivered: normalizeDeliveredStatus(m.delivered),

                        });
                        break;
                }
            }

            if (response.messages.length == 0) {
                emitter.emit('conversation-fully-backfilled');
            }

        }
        else {
            emitter.emit('conversation-fully-backfilled');
        }
        emitter.emit('backfill-complete');

    } catch (e) {
        console.log('[backfill.BackfillMessages] backfill error:', e);
    } finally {
        fetching = false;
    }
    return fetchedCount;
}

// Inserts a message into a conversation history sorted by timestamp,
// deduplicating by message ID. Returns true if inserted, false if duplicate.
export function insertMessageInHistory(key: string, message: MessageData): boolean {
    if (!key) {
        return false;
    }
    if (state.conversations[key]) {
        if (message.id) {
            const existing = state.conversations[key].find((m) => m.id === message.id);
            if (existing) {
                if (message.delivered !== undefined) {
                    existing.delivered = message.delivered;
                }
                return false;
            }
        }
        for (let i = 0; i < state.conversations[key].length; i++) {
            if (state.conversations[key][i].timestamp.isAfter(message.timestamp)) {
                state.conversations[key].splice(i, 0, message);
                return true;
            }
        }
    }
    else {
        state.conversations[key] = new Array<MessageData>();
    }
    state.conversations[key].push(message);
    return true;
}