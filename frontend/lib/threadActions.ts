import { ThreadPreviewData } from './global';

export type ThreadView = 'active' | 'archived';
export type ThreadActionType = 'archive' | 'unarchive' | 'delete';

export interface ThreadActionRequest {
    extension_uuid: string;
    action: ThreadActionType;
    thread_uuid?: string;
    group_uuid?: string;
    remote_number?: string;
}

export interface ThreadActionResult {
    ok: boolean;
    action: ThreadActionType;
    threadUUID?: string | null;
    archived?: boolean;
    archivedAt?: string | null;
    deletedAt?: string | null;
    error?: string;
    sessionExpired?: boolean;
}

/**
 * Calls `/app/webtexting/thread-action.php` to archive, unarchive, or soft-delete a conversation (#59, #92).
 */
export async function performThreadAction(
    request: ThreadActionRequest,
    fetchImpl: typeof fetch = fetch,
): Promise<ThreadActionResult> {
    if (!request.extension_uuid) {
        return { ok: false, action: request.action, error: 'Missing extension context.' };
    }
    if (!request.thread_uuid && !request.group_uuid && !request.remote_number) {
        return { ok: false, action: request.action, error: 'Missing conversation identifier.' };
    }

    try {
        const response = await fetchImpl('/app/webtexting/thread-action.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
            },
            body: JSON.stringify(request),
        });

        const contentType = response.headers?.get?.('content-type') || '';
        const isJson = contentType.toLowerCase().includes('application/json');

        if (!isJson && (response.redirected || response.status === 401 || response.status === 403 || response.status === 200)) {
            return {
                ok: false,
                action: request.action,
                sessionExpired: true,
                error: 'Your session has expired. Please reload and sign in again.',
            };
        }

        let data: any = null;
        try {
            data = await response.json();
        } catch {
            data = null;
        }

        if (!response.ok || !data || data.ok !== true) {
            return {
                ok: false,
                action: request.action,
                error: (data && typeof data.error === 'string' && data.error) || `Request failed (HTTP ${response.status}).`,
            };
        }

        return {
            ok: true,
            action: request.action,
            threadUUID: data.threadUUID ?? null,
            archived: Boolean(data.archived),
            archivedAt: data.archivedAt ?? null,
            deletedAt: data.deletedAt ?? null,
        };
    } catch (e: any) {
        return {
            ok: false,
            action: request.action,
            error: e?.message || 'Network error while updating conversation.',
        };
    }
}

/**
 * Applies a successful archive/unarchive/delete mutation to an in-memory previews Map.
 * Removes the entry when it no longer belongs to `currentView` (or on delete).
 */
export function applyThreadMutationToPreviews(
    previews: Map<string, ThreadPreviewData>,
    conversationKey: string,
    action: ThreadActionType,
    currentView: ThreadView,
): void {
    if (!conversationKey || !previews.has(conversationKey)) {
        return;
    }
    if (action === 'delete') {
        previews.delete(conversationKey);
        return;
    }
    const nowArchived = action === 'archive';
    const belongsInCurrentView = (currentView === 'archived') === nowArchived;
    if (!belongsInCurrentView) {
        previews.delete(conversationKey);
        return;
    }
    const existing = previews.get(conversationKey);
    if (existing) {
        existing.archived = nowArchived;
        previews.set(conversationKey, existing);
    }
}
