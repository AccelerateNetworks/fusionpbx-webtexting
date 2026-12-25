export interface MissedCallAutoResponseRule {
    auto_response_uuid?: string;
    local_number: string;
    destination_uuid?: string | null;
    template_uuid?: string | null;
    template_name?: string | null;
    template_missing?: boolean;
    custom_message: string;
    enabled: boolean;
    cooldown_minutes: number;
}

export interface MissedCallLastActivity {
    status: string;
    caller_number: string;
    error_message: string | null;
    created_at: string;
}

export const MISSED_CALL_COOLDOWN_OPTIONS = [
    { value: 15, label: '15 minutes' },
    { value: 30, label: '30 minutes' },
    { value: 60, label: '1 hour (recommended)' },
    { value: 240, label: '4 hours' },
    { value: 1440, label: '24 hours' },
];

export const DEFAULT_MISSED_CALL_MESSAGE =
    'Sorry we missed your call! Reply to this text with how we can help, or we will call you back shortly.';

export function formatMissedCallNumber(raw: string): string {
    const digits = String(raw || '').replace(/\D/g, '');
    if (digits.length === 11 && digits.startsWith('1')) {
        return `(${digits.slice(1, 4)}) ${digits.slice(4, 7)}-${digits.slice(7)}`;
    }
    if (digits.length === 10) {
        return `(${digits.slice(0, 3)}) ${digits.slice(3, 6)}-${digits.slice(6)}`;
    }
    return raw || '';
}

export function snapCooldownOption(rawMinutes: number): number {
    const num = Number(rawMinutes);
    if (!Number.isFinite(num) || num <= 0) {
        return 60;
    }
    let best = MISSED_CALL_COOLDOWN_OPTIONS[0].value;
    let bestDiff = Math.abs(num - best);
    for (const opt of MISSED_CALL_COOLDOWN_OPTIONS) {
        const diff = Math.abs(num - opt.value);
        if (diff < bestDiff) {
            best = opt.value;
            bestDiff = diff;
        }
    }
    return best;
}

export async function fetchMissedCallAutoResponse(
    extensionUUID: string,
    localNumber?: string
): Promise<
    | {
          ok: true;
          localNumber: string;
          localNumbers: string[];
          rule: MissedCallAutoResponseRule | null;
          templateMissing: boolean;
          lastActivity: MissedCallLastActivity | null;
      }
    | { ok: false; error: string }
> {
    if (!extensionUUID) {
        return { ok: true, localNumber: '', localNumbers: [], rule: null, templateMissing: false, lastActivity: null };
    }
    try {
        const params = new URLSearchParams({ extension_uuid: extensionUUID });
        if (localNumber) {
            params.set('local_number', localNumber);
        }
        const resp = await fetch(`/app/webtexting/missed-call-auto-response.php?${params.toString()}`, {
            method: 'GET',
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        });
        const data = await resp.json().catch(() => null);
        if (!resp.ok || !data || data.ok !== true) {
            return { ok: false, error: data?.error || 'Could not load missed-call auto-response settings.' };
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
            rule: data.rule || null,
            templateMissing: Boolean(data.template_missing || data.rule?.template_missing),
            lastActivity: data.last_activity || null,
        };
    } catch {
        return { ok: false, error: 'Network error while loading missed-call auto-response settings.' };
    }
}

export async function saveMissedCallAutoResponse(input: {
    extensionUUID: string;
    localNumber?: string;
    enabled: boolean;
    templateUuid: string | null;
    customMessage: string;
    cooldownMinutes: number;
}): Promise<{ ok: true; rule: MissedCallAutoResponseRule } | { ok: false; error: string }> {
    try {
        const resp = await fetch('/app/webtexting/missed-call-auto-response.php', {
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
                template_uuid: input.templateUuid || '',
                custom_message: input.customMessage,
                cooldown_minutes: input.cooldownMinutes,
            }),
        });
        const data = await resp.json().catch(() => null);
        if (!resp.ok || !data || data.ok !== true || !data.rule) {
            return { ok: false, error: data?.error || 'Could not save missed-call auto-response settings.' };
        }
        return { ok: true, rule: data.rule };
    } catch {
        return { ok: false, error: 'Network error while saving missed-call auto-response settings.' };
    }
}
