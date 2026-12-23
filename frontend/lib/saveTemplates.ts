import { emitter } from './global';
import { isSessionExpiredResponse, SESSION_EXPIRED_MESSAGE } from './loadTemplates';

export type saveTemplateQuery = {
    template_uuid?: string | null;
    extension_uuid: string;
    templateName: string;
    body: string;
    category?: string;
    subcategory?: string;
    language?: string;
    subject?: string;
    templateType?: string;
    enabled?: string | boolean;
    description?: string;
};

export async function saveTemplate(query: saveTemplateQuery): Promise<boolean> {
    try {
        const resp = await fetch('/app/webtexting/message-templates.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(query),
        });
        if (isSessionExpiredResponse(resp)) {
            emitter.emit('template-save-failed', { message: SESSION_EXPIRED_MESSAGE });
            return false;
        }
        let data: any = null;
        try {
            data = await resp.json();
        } catch {
            emitter.emit('template-save-failed', {
                message: resp.ok ? SESSION_EXPIRED_MESSAGE : `Failed to save template (HTTP ${resp.status}).`,
            });
            return false;
        }
        if (resp.ok && data && data.ok) {
            emitter.emit('template-save-complete', {
                action: data.action === 'updated' ? 'Template updated!' : 'Template saved!',
                email_template_uuid: data.email_template_uuid,
            });
            return true;
        }
        emitter.emit('template-save-failed', {
            message: data?.error || `Failed to save template (HTTP ${resp.status}).`,
        });
        return false;
    } catch (e: any) {
        emitter.emit('template-save-failed', {
            message: e?.message || 'Failed to save template. Please try again.',
        });
        return false;
    }
}
