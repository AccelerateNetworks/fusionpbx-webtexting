export interface UnansweredAlertSetting {
    alert_setting_uuid?: string;
    local_number: string;
    email_address: string;
    delay_minutes: number;
    cooldown_minutes: number;
    enabled: boolean;
}

export interface UnansweredAlertLastActivity {
    status: string;
    remote_number: string;
    recipient_email: string;
    error_message: string | null;
    created_at: string;
}

export const UNANSWERED_DELAY_OPTIONS = [
    { value: 5, label: '5 minutes' },
    { value: 15, label: '15 minutes (recommended)' },
    { value: 30, label: '30 minutes' },
    { value: 60, label: '1 hour' },
    { value: 240, label: '4 hours' },
];

export const UNANSWERED_COOLDOWN_OPTIONS = [
    { value: 15, label: '15 minutes' },
    { value: 60, label: '1 hour (recommended)' },
    { value: 240, label: '4 hours' },
    { value: 1440, label: '24 hours' },
];

export function snapOption(value: number, options: Array<{ value: number }>, fallback: number): number {
    const num = Number(value);
    if (!Number.isFinite(num) || num <= 0 || options.length === 0) {
        return fallback;
    }
    let best = options[0].value;
    let bestDiff = Math.abs(num - best);
    for (const opt of options) {
        const diff = Math.abs(num - opt.value);
        if (diff < bestDiff) {
            best = opt.value;
            bestDiff = diff;
        }
    }
    return best;
}

export async function fetchUnansweredAlerts(
    extensionUUID: string,
    localNumber?: string
): Promise<
    | {
          ok: true;
          localNumber: string;
          localNumbers: string[];
          suggestedEmail: string;
          setting: UnansweredAlertSetting | null;
          lastActivity: UnansweredAlertLastActivity | null;
          workerLastRunAt: string | null;
      }
    | { ok: false; error: string }
> {
    if (!extensionUUID) {
        return { ok: true, localNumber: '', localNumbers: [], suggestedEmail: '', setting: null, lastActivity: null, workerLastRunAt: null };
    }
    try {
        const params = new URLSearchParams({ extension_uuid: extensionUUID });
        if (localNumber) {
            params.set('local_number', localNumber);
        }
        const resp = await fetch(`/app/webtexting/unanswered-alerts.php?${params.toString()}`, {
            method: 'GET',
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        });
        const data = await resp.json().catch(() => null);
        if (!resp.ok || !data || data.ok !== true) {
            return { ok: false, error: data?.error || 'Could not load unanswered message alert settings.' };
        }
        const resolvedNumber = typeof data.local_number === 'string' ? data.local_number : '';
        const localNumbers = Array.isArray(data.local_numbers)
            ? data.local_numbers.filter((n: unknown): n is string => typeof n === 'string' && n.length > 0)
            : resolvedNumber
                ? [resolvedNumber]
                : [];
        return {
            ok: true,
            localNumber: resolvedNumber,
            localNumbers,
            suggestedEmail: typeof data.suggested_email === 'string' ? data.suggested_email : '',
            setting: data.setting || null,
            lastActivity: data.last_activity || null,
            workerLastRunAt: typeof data.worker_last_run_at === 'string' && data.worker_last_run_at ? data.worker_last_run_at : null,
        };
    } catch {
        return { ok: false, error: 'Network error while loading unanswered message alert settings.' };
    }
}

export async function saveUnansweredAlerts(input: {
    extensionUUID: string;
    localNumber?: string;
    enabled: boolean;
    emailAddress: string;
    delayMinutes: number;
    cooldownMinutes: number;
}): Promise<{ ok: true; setting: UnansweredAlertSetting } | { ok: false; error: string }> {
    try {
        const resp = await fetch('/app/webtexting/unanswered-alerts.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
            },
            body: JSON.stringify({
                extension_uuid: input.extensionUUID,
                local_number: input.localNumber || '',
                enabled: input.enabled,
                email_address: input.emailAddress,
                delay_minutes: input.delayMinutes,
                cooldown_minutes: input.cooldownMinutes,
            }),
        });
        const data = await resp.json().catch(() => null);
        if (!resp.ok || !data || data.ok !== true || !data.setting) {
            return { ok: false, error: data?.error || 'Could not save unanswered message alert settings.' };
        }
        return { ok: true, setting: data.setting };
    } catch {
        return { ok: false, error: 'Network error while saving unanswered message alert settings.' };
    }
}
