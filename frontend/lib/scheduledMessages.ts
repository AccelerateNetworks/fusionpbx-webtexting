export interface ScheduledMessage {
    scheduled_message_uuid: string;
    local_number: string;
    remote_number: string;
    message: string;
    scheduled_at: string;
    status: string;
    error_message?: string | null;
    created_at?: string;
}

export const SCHEDULE_MIN_LEAD_SECONDS = 60;
export const SCHEDULE_MAX_LEAD_DAYS = 365;
export const SCHEDULE_MAX_BODY_LEN = 1600;

function pad2(n: number): string {
    return n < 10 ? '0' + String(n) : String(n);
}

/**
 * Formats a Date into local `YYYY-MM-DDTHH:mm` for `<input type="datetime-local">`.
 */
export function formatDateForLocalInput(date: Date): string {
    return (
        date.getFullYear() +
        '-' +
        pad2(date.getMonth() + 1) +
        '-' +
        pad2(date.getDate()) +
        'T' +
        pad2(date.getHours()) +
        ':' +
        pad2(date.getMinutes())
    );
}

/**
 * Default schedule time: next 15-minute boundary at least 5 minutes from `now`.
 */
export function defaultScheduleInputValue(now: Date = new Date()): string {
    const baseMs = now.getTime() + 5 * 60 * 1000;
    const stepMs = 15 * 60 * 1000;
    const rounded = new Date(Math.ceil(baseMs / stepMs) * stepMs);
    rounded.setSeconds(0, 0);
    return formatDateForLocalInput(rounded);
}

/**
 * Quick preset: 1 hour from now (rounded to the minute).
 */
export function presetInOneHour(now: Date = new Date()): string {
    const d = new Date(now.getTime() + 60 * 60 * 1000);
    d.setSeconds(0, 0);
    return formatDateForLocalInput(d);
}

/**
 * Quick preset: tomorrow at 9:00 AM local time.
 */
export function presetTomorrowMorning(now: Date = new Date()): string {
    const d = new Date(now.getTime());
    d.setDate(d.getDate() + 1);
    d.setHours(9, 0, 0, 0);
    return formatDateForLocalInput(d);
}

/**
 * Converts a `<input type="datetime-local">` value (`YYYY-MM-DDTHH:mm`) to UTC ISO-8601
 * while validating that it lies within [now + 30s, now + 365d].
 */
export function localDateTimeToUtcIso(
    localValue: string,
    now: Date = new Date()
): { ok: true; utcIso: string } | { ok: false; error: string } {
    const trimmed = (localValue || '').trim();
    const match = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?$/.exec(trimmed);
    if (!match) {
        return { ok: false, error: 'Please choose a valid date and time.' };
    }
    const year = Number(match[1]);
    const month = Number(match[2]);
    const day = Number(match[3]);
    const hour = Number(match[4]);
    const minute = Number(match[5]);
    const second = match[6] ? Number(match[6]) : 0;

    const parsed = new Date(year, month - 1, day, hour, minute, second, 0);
    if (
        Number.isNaN(parsed.getTime()) ||
        parsed.getFullYear() !== year ||
        parsed.getMonth() !== month - 1 ||
        parsed.getDate() !== day ||
        parsed.getHours() !== hour ||
        parsed.getMinutes() !== minute
    ) {
        return { ok: false, error: 'Please choose a valid date and time.' };
    }

    const diffMs = parsed.getTime() - now.getTime();
    if (diffMs < SCHEDULE_MIN_LEAD_SECONDS * 1000) {
        return { ok: false, error: 'Scheduled time must be at least 1 minute in the future.' };
    }
    if (diffMs > SCHEDULE_MAX_LEAD_DAYS * 86400 * 1000) {
        return { ok: false, error: `Scheduled time cannot be more than ${SCHEDULE_MAX_LEAD_DAYS} days in the future.` };
    }

    return { ok: true, utcIso: parsed.toISOString() };
}

export function formatScheduledDisplayTime(isoUtc: string): string {
    const d = new Date(isoUtc);
    if (Number.isNaN(d.getTime())) {
        return isoUtc;
    }
    try {
        return d.toLocaleString(undefined, {
            month: 'short',
            day: 'numeric',
            hour: 'numeric',
            minute: '2-digit',
        });
    } catch {
        return d.toISOString();
    }
}

export async function fetchScheduledMessages(
    extensionUUID: string,
    remoteNumber: string
): Promise<{ ok: true; items: ScheduledMessage[] } | { ok: false; error: string }> {
    if (!extensionUUID || !remoteNumber) {
        return { ok: true, items: [] };
    }
    try {
        const params = new URLSearchParams({
            extension_uuid: extensionUUID,
            remote_number: remoteNumber,
        });
        const resp = await fetch(`/app/webtexting/scheduled-messages.php?${params.toString()}`, {
            method: 'GET',
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        });
        const data = await resp.json().catch(() => null);
        if (!resp.ok || !data || data.ok !== true) {
            return { ok: false, error: data?.error || 'Could not load scheduled messages.' };
        }
        return {
            ok: true,
            items: Array.isArray(data.scheduled_messages) ? data.scheduled_messages : [],
        };
    } catch {
        return { ok: false, error: 'Network error while loading scheduled messages.' };
    }
}

export async function createScheduledMessage(input: {
    extensionUUID: string;
    remoteNumber: string;
    message: string;
    scheduledAtUtc: string;
}): Promise<{ ok: true; item: ScheduledMessage } | { ok: false; error: string }> {
    try {
        const resp = await fetch('/app/webtexting/scheduled-messages.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
            },
            body: JSON.stringify({
                action: 'create',
                extension_uuid: input.extensionUUID,
                remote_number: input.remoteNumber,
                message: input.message,
                scheduled_at: input.scheduledAtUtc,
            }),
        });
        const data = await resp.json().catch(() => null);
        if (!resp.ok || !data || data.ok !== true || !data.scheduled_message) {
            return { ok: false, error: data?.error || 'Could not schedule message.' };
        }
        return { ok: true, item: data.scheduled_message };
    } catch {
        return { ok: false, error: 'Network error while scheduling message.' };
    }
}

export async function cancelScheduledMessage(
    extensionUUID: string,
    scheduledMessageUUID: string,
    action: 'cancel' | 'dismiss' = 'cancel'
): Promise<{ ok: true } | { ok: false; status?: number; error: string }> {
    try {
        const resp = await fetch('/app/webtexting/scheduled-messages.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
            },
            body: JSON.stringify({
                action,
                extension_uuid: extensionUUID,
                scheduled_message_uuid: scheduledMessageUUID,
            }),
        });
        const data = await resp.json().catch(() => null);
        if (!resp.ok || !data || data.ok !== true) {
            return {
                ok: false,
                status: resp.status,
                error: data?.error || (action === 'dismiss' ? 'Could not dismiss failed notice.' : 'Could not cancel scheduled message.'),
            };
        }
        return { ok: true };
    } catch {
        return { ok: false, error: 'Network error while updating scheduled message.' };
    }
}
