import { MessageData } from "./global";

export interface SendMessageResult {
    id?: string;
    key?: string;
    delivered: boolean;
    statusCode: number;
    ReasonPhrase: string;
    error?: string;
    timestamp?: string;
}

export async function sendMessage(message: MessageData): Promise<SendMessageResult> {
    try {
        const resp = await fetch('/app/webtexting/outbound-hook.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
            },
            body: JSON.stringify(message),
        });

        let parsed: Record<string, any> | null = null;
        try {
            const raw = await resp.text();
            if (raw && raw.trim().length > 0) {
                const json = JSON.parse(raw);
                if (json && typeof json === 'object') {
                    parsed = json;
                }
            }
        } catch {
            parsed = null;
        }

        const statusCode = typeof parsed?.statusCode === 'number'
            ? parsed.statusCode
            : resp.status;
        const reasonPhrase = typeof parsed?.ReasonPhrase === 'string' && parsed.ReasonPhrase.trim()
            ? parsed.ReasonPhrase.trim()
            : (resp.statusText || (resp.ok ? 'OK' : 'Delivery Error'));
        // Fail closed: outbound-hook.php always returns explicit `delivered: true` on success
        const delivered = resp.ok && parsed?.delivered === true;

        const result: SendMessageResult = {
            id: typeof parsed?.id === 'string' ? parsed.id : message.id,
            key: typeof parsed?.key === 'string' ? parsed.key : undefined,
            delivered,
            statusCode,
            ReasonPhrase: reasonPhrase,
            timestamp: typeof parsed?.timestamp === 'string' ? parsed.timestamp : undefined,
        };
        if (!delivered) {
            result.error = typeof parsed?.error === 'string' && parsed.error.trim()
                ? parsed.error.trim()
                : `Message failed to send (HTTP ${statusCode} ${reasonPhrase}).`;
        }
        return result;
    } catch {
        return {
            id: message.id,
            delivered: false,
            statusCode: 0,
            ReasonPhrase: 'Network Error',
            error: 'Could not confirm whether your message was sent. Check your connection before retrying.',
        };
    }
}
