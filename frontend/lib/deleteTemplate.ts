import { emitter } from './global';
import { isSessionExpiredResponse, SESSION_EXPIRED_MESSAGE } from './loadTemplates';

export type deleteTemplateQuery = {
    template_uuid: string;
    extension_uuid?: string;
};

let fetching = false;

export async function deleteTemplate(args: deleteTemplateQuery): Promise<boolean> {
    if (fetching) {
        return false;
    }
    if (!args || !args.template_uuid || !args.extension_uuid) {
        emitter.emit('delete-template-failed', {
            template_uuid: args?.template_uuid || '',
            message: 'Missing template or extension identifier.',
        });
        return false;
    }

    fetching = true;
    emitter.emit('delete-template-pending');
    try {
        const resp = await fetch('/app/webtexting/deletetemplate.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                template_uuid: String(args.template_uuid),
                extension_uuid: String(args.extension_uuid),
            }),
        });
        if (isSessionExpiredResponse(resp)) {
            emitter.emit('delete-template-failed', {
                template_uuid: args.template_uuid,
                message: SESSION_EXPIRED_MESSAGE,
            });
            return false;
        }
        let data: any = null;
        try {
            data = await resp.json();
        } catch {
            emitter.emit('delete-template-failed', {
                template_uuid: args.template_uuid,
                message: resp.ok ? SESSION_EXPIRED_MESSAGE : `Failed to delete template (HTTP ${resp.status}).`,
            });
            return false;
        }
        if (resp.status === 404) {
            // Already removed by another tab/user: drop stale row from UI
            emitter.emit('delete-template-complete', args.template_uuid);
            return true;
        }
        if (!resp.ok || !data?.deleted) {
            emitter.emit('delete-template-failed', {
                template_uuid: args.template_uuid,
                message: data?.error || `Failed to delete template (HTTP ${resp.status}).`,
            });
            return false;
        }
        emitter.emit('delete-template-complete', args.template_uuid);
        return true;
    } catch (e: any) {
        emitter.emit('delete-template-failed', {
            template_uuid: args.template_uuid,
            message: e?.message || 'Failed to delete template.',
        });
        return false;
    } finally {
        fetching = false;
    }
}
