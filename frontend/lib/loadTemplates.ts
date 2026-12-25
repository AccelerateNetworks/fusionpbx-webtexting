import { emitter } from './global';

export const SESSION_EXPIRED_MESSAGE = 'Your session expired. Please sign in again.';

export function isSessionExpiredResponse(resp: Response): boolean {
    if (resp.redirected) {
        return true;
    }
    const contentType = resp.headers?.get?.('content-type') || '';
    if (contentType && !contentType.toLowerCase().includes('application/json')) {
        return true;
    }
    return false;
}

export type loadTemplateQuery = {
    extension_uuid: string;
    older_than?: string;
};

export type loadTemplateResponse = {
    domain_uuid?: string | null;
    email_template_uuid: string;
    template_body?: string | null;
    template_category?: string | null;
    template_subcategory?: string | null;
    template_language?: string | null;
    template_subject?: string | null;
    template_type?: string | null;
    template_enabled?: string | boolean | null;
    template_description?: string | null;
    template_name?: string | null;
    insert_date?: string | null;
    insert_user?: string | null;
    update_date?: string | null;
    update_user?: string | null;
};

export function isTemplateEnabled(tpl: { template_enabled?: string | boolean | null } | null | undefined): boolean {
    if (!tpl) {
        return false;
    }
    const raw = tpl.template_enabled;
    if (raw === null || raw === undefined || raw === '') {
        return true;
    }
    if (typeof raw === 'boolean') {
        return raw;
    }
    const lower = String(raw).trim().toLowerCase();
    return lower !== 'false' && lower !== '0' && lower !== 'no';
}

let fetching = false;

export async function loadTemplates(args: loadTemplateQuery): Promise<loadTemplateResponse[] | null> {
    if (fetching) {
        return null;
    }
    if (!args || !args.extension_uuid) {
        emitter.emit('backfill-template-complete', []);
        return [];
    }

    fetching = true;
    emitter.emit('template-previews-loading');

    try {
        const params = new URLSearchParams({ extension_uuid: args.extension_uuid });
        if (args.older_than) {
            params.set('older_than', args.older_than);
        }
        const resp = await fetch('/app/webtexting/loadtemplates.php?' + params.toString());
        if (isSessionExpiredResponse(resp)) {
            emitter.emit('templates-load-failed', { message: SESSION_EXPIRED_MESSAGE });
            return null;
        }
        let parsed: any;
        try {
            parsed = await resp.json();
        } catch {
            emitter.emit('templates-load-failed', {
                message: resp.ok ? SESSION_EXPIRED_MESSAGE : `Failed to load templates (HTTP ${resp.status}).`,
            });
            return null;
        }
        if (!resp.ok) {
            emitter.emit('templates-load-failed', {
                message: parsed?.error || `Failed to load templates (HTTP ${resp.status}).`,
            });
            return null;
        }
        const templates: loadTemplateResponse[] = Array.isArray(parsed) ? parsed : [];
        if (templates.length === 0) {
            emitter.emit('no-templates-found');
        }
        emitter.emit('backfill-template-complete', templates);
        return templates;
    } catch (e: any) {
        emitter.emit('templates-load-failed', {
            message: e?.message || 'Failed to load templates.',
        });
        return null;
    } finally {
        fetching = false;
    }
}
