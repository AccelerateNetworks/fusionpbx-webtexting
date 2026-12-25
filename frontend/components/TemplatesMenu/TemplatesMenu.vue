<script lang="ts">
import { emitter } from '../../lib/global';
import { loadTemplateResponse } from '../../lib/loadTemplates';
import { isKeywordAutoResponseType } from '../../lib/keywordTemplates';
import {
    MISSED_CALL_COOLDOWN_OPTIONS,
    DEFAULT_MISSED_CALL_MESSAGE,
    MissedCallLastActivity,
    formatMissedCallNumber,
    snapCooldownOption,
    fetchMissedCallAutoResponse,
    saveMissedCallAutoResponse,
} from '../../lib/missedCallAutoResponse';
import TemplatePreview, { TemplatePreviewInterface } from '../TemplatePreview/TemplatePreview.vue';

const safeTrim = (value: unknown): string =>
    value === null || value === undefined ? '' : String(value).trim();

export default {
    components: { TemplatePreview },
    name: 'TemplatesMenu',
    props: {
        extensionUUID: { type: String, default: '' },
        extension_uuid: { type: String, default: '' },
    },
    emits: {
        'leave-menu': String
    },
    data() {
        return {
            templatesLoaded: false,
            templateError: '',
            templateSuccess: '',
            templatePreviews: [] as TemplatePreviewInterface[],
            missedCallLoaded: false,
            missedCallSaving: false,
            missedCallLocalNumber: '',
            missedCallLocalNumbers: [] as string[],
            missedCallEnabled: false,
            missedCallTemplateUuid: '',
            missedCallSavedTemplateName: '',
            missedCallTemplateMissing: false,
            missedCallCustomMessage: '',
            missedCallCooldown: 60,
            missedCallError: '',
            missedCallSuccess: '',
            missedCallLastActivity: null as MissedCallLastActivity | null,
            missedCallCooldownOptions: MISSED_CALL_COOLDOWN_OPTIONS,
            _missedCallLoadSeq: 0,
            _handlers: {} as Record<string, any>,
        };
    },
    computed: {
        effectiveExtensionUUID(): string {
            return (
                this.extensionUUID ||
                this.extension_uuid ||
                (typeof this.$route?.query?.extension_uuid === 'string' ? this.$route.query.extension_uuid : '')
            );
        },
        quickResponseTemplates(): TemplatePreviewInterface[] {
            return this.templatePreviews.filter(
                (t) => !isKeywordAutoResponseType(t.templateType) && t.enabled !== 'false' && t.enabled !== '0'
            );
        },
        formattedMissedCallNumber(): string {
            return formatMissedCallNumber(this.missedCallLocalNumber);
        },
        hasUnavailableSelectedTemplate(): boolean {
            if (!this.missedCallTemplateUuid) {
                return false;
            }
            if (this.missedCallTemplateMissing) {
                return true;
            }
            if (!this.templatesLoaded) {
                return false;
            }
            return !this.quickResponseTemplates.some((t) => t.template_uuid === this.missedCallTemplateUuid);
        },
        lastActivitySummary(): string {
            const act = this.missedCallLastActivity;
            if (!act || !act.status) {
                return '';
            }
            const who = act.caller_number ? formatMissedCallNumber(act.caller_number) : 'caller';
            let when = act.created_at || '';
            if (when) {
                const parsed = new Date(when);
                if (!Number.isNaN(parsed.getTime())) {
                    when = parsed.toLocaleString();
                }
            }
            const reason = act.error_message ? ` (${act.error_message})` : '';
            return `Last activity: ${act.status} for ${who}${when ? ' at ' + when : ''}${reason}`;
        },
    },
    watch: {
        effectiveExtensionUUID(newExt: string, oldExt: string) {
            if (newExt !== oldExt) {
                this.resetMissedCallForm();
                this.loadMissedCallSettings();
            }
        },
    },
    methods: {
        formatPhoneOption(num: string): string {
            return formatMissedCallNumber(num);
        },
        backArrowClickHandler() {
            emitter.emit('menu-change');
        },
        resetMissedCallForm() {
            this.missedCallLoaded = false;
            this.missedCallLocalNumber = '';
            this.missedCallLocalNumbers = [];
            this.missedCallEnabled = false;
            this.missedCallTemplateUuid = '';
            this.missedCallSavedTemplateName = '';
            this.missedCallTemplateMissing = false;
            this.missedCallCustomMessage = '';
            this.missedCallCooldown = 60;
            this.missedCallError = '';
            this.missedCallSuccess = '';
            this.missedCallLastActivity = null;
        },
        buildTemplatePreview(values: loadTemplateResponse): TemplatePreviewInterface {
            const params = new URLSearchParams({
                email_template_uuid: safeTrim(values.email_template_uuid),
                template_body: safeTrim(values.template_body),
                template_category: safeTrim(values.template_category),
                template_subcategory: safeTrim(values.template_subcategory),
                template_language: safeTrim(values.template_language),
                template_subject: safeTrim(values.template_subject),
                template_type: safeTrim(values.template_type) || 'Quick Response',
                template_enabled: safeTrim(values.template_enabled) || 'true',
                template_description: safeTrim(values.template_description),
                template_name: safeTrim(values.template_name),
            });
            return {
                link: '/manage_templates.php?' + params.toString(),
                template_uuid: safeTrim(values.email_template_uuid),
                body: safeTrim(values.template_body),
                category: safeTrim(values.template_category),
                subcategory: safeTrim(values.template_subcategory),
                language: safeTrim(values.template_language),
                subject: safeTrim(values.template_subject),
                templateType: safeTrim(values.template_type) || 'Quick Response',
                enabled: safeTrim(values.template_enabled) || 'true',
                description: safeTrim(values.template_description),
                templateName: safeTrim(values.template_name),
            };
        },
        removeTemplate(targetUUID: string) {
            this.templatePreviews = this.templatePreviews.filter(
                (t) => t.template_uuid !== targetUUID
            );
            if (this.missedCallTemplateUuid === targetUUID) {
                this.missedCallTemplateUuid = '';
                this.missedCallSavedTemplateName = '';
                this.missedCallTemplateMissing = false;
            }
        },
        async loadMissedCallSettings(requestedNumber?: string) {
            const seq = ++this._missedCallLoadSeq;
            const ext = this.effectiveExtensionUUID;
            if (!ext) {
                this.missedCallLoaded = true;
                return;
            }
            const res = await fetchMissedCallAutoResponse(ext, requestedNumber);
            if (seq !== this._missedCallLoadSeq || ext !== this.effectiveExtensionUUID) {
                return;
            }
            this.missedCallLoaded = true;
            if (!res.ok) {
                this.missedCallError = res.error;
                return;
            }
            this.missedCallError = '';
            this.missedCallLocalNumber = res.localNumber;
            this.missedCallLocalNumbers = res.localNumbers;
            this.missedCallTemplateMissing = Boolean(res.templateMissing);
            this.missedCallLastActivity = res.lastActivity || null;
            if (res.rule) {
                this.missedCallEnabled = Boolean(res.rule.enabled);
                this.missedCallTemplateUuid = res.rule.template_uuid || '';
                this.missedCallSavedTemplateName = res.rule.template_name || '';
                this.missedCallCustomMessage = res.rule.custom_message || '';
                this.missedCallCooldown = snapCooldownOption(Number(res.rule.cooldown_minutes) || 60);
            } else {
                this.missedCallEnabled = false;
                this.missedCallTemplateUuid = '';
                this.missedCallSavedTemplateName = '';
                this.missedCallCustomMessage = DEFAULT_MISSED_CALL_MESSAGE;
                this.missedCallCooldown = 60;
            }
        },
        onMissedCallNumberChange() {
            this.missedCallSuccess = '';
            this.missedCallError = '';
            this.loadMissedCallSettings(this.missedCallLocalNumber);
        },
        async submitMissedCallSettings() {
            if (this.missedCallSaving) {
                return;
            }
            this.missedCallError = '';
            this.missedCallSuccess = '';
            const ext = this.effectiveExtensionUUID;
            if (!ext) {
                this.missedCallError = 'No active texting extension selected.';
                return;
            }
            const customMsg = (this.missedCallCustomMessage || '').trim();
            if (this.missedCallEnabled && !customMsg) {
                this.missedCallError = this.missedCallTemplateUuid
                    ? 'Enter a fallback message in case the linked template is later disabled or deleted.'
                    : 'Enter a reply message before enabling missed-call auto-responses.';
                return;
            }
            const targetNumber = this.missedCallLocalNumber;
            this.missedCallSaving = true;
            try {
                const res = await saveMissedCallAutoResponse({
                    extensionUUID: ext,
                    localNumber: targetNumber,
                    enabled: this.missedCallEnabled,
                    templateUuid: this.missedCallTemplateUuid || null,
                    customMessage: customMsg,
                    cooldownMinutes: snapCooldownOption(Number(this.missedCallCooldown) || 60),
                });
                if (ext !== this.effectiveExtensionUUID) {
                    return;
                }
                if (!res.ok) {
                    this.missedCallError = res.error;
                    return;
                }
                this.missedCallEnabled = Boolean(res.rule.enabled);
                this.missedCallTemplateUuid = res.rule.template_uuid || '';
                this.missedCallSavedTemplateName = res.rule.template_name || '';
                this.missedCallTemplateMissing = Boolean(res.rule.template_missing);
                this.missedCallCustomMessage = res.rule.custom_message || '';
                this.missedCallCooldown = snapCooldownOption(Number(res.rule.cooldown_minutes) || 60);
                this.missedCallSuccess = this.missedCallEnabled
                    ? 'Missed-call auto-response saved and enabled.'
                    : 'Missed-call auto-response saved (currently disabled).';
            } finally {
                this.missedCallSaving = false;
            }
        },
    },
    mounted() {
        const savedNotice = this.$route?.query?.saved;
        if (typeof savedNotice === 'string' && savedNotice.trim()) {
            this.templateSuccess = savedNotice.trim();
            const nextQuery = { ...this.$route.query };
            delete nextQuery.saved;
            this.$router.replace({ path: this.$route.path, query: nextQuery });
        }

        const onComplete = (results: Array<loadTemplateResponse>) => {
            const list = Array.isArray(results) ? results : [];
            this.templateError = '';
            this.templatePreviews = list.map((row) => this.buildTemplatePreview(row));
            this.templatesLoaded = true;
        };
        const onLoadFailed = (err: { message?: string }) => {
            this.templateError = err?.message || 'Failed to load templates.';
            this.templatesLoaded = true;
        };
        const onDeleted = (deletedUuid: string) => {
            this.templateError = '';
            this.templateSuccess = 'Template deleted.';
            this.removeTemplate(deletedUuid);
        };
        const onDeleteFailed = (err: { message?: string }) => {
            this.templateSuccess = '';
            this.templateError = err?.message || 'Failed to delete template.';
        };

        this._handlers = {
            'backfill-template-complete': onComplete,
            'templates-load-failed': onLoadFailed,
            'delete-template-complete': onDeleted,
            'delete-template-failed': onDeleteFailed,
        };
        for (const [evt, fn] of Object.entries(this._handlers)) {
            emitter.on(evt, fn);
        }
        emitter.emit('load-templates', {});
        this.loadMissedCallSettings();
    },
    beforeUnmount() {
        this._missedCallLoadSeq++;
        for (const [evt, fn] of Object.entries(this._handlers)) {
            emitter.off(evt, fn);
        }
        this._handlers = {};
    },
};
</script>
<template>
    <div id="TEMPLATES_MENU">
        <div class="templates-container">
            <div class="thread-header new-message-header">
                <div class="thread-header-container d-flex justify-content-between align-middle align-items-center">
                    <div class="row align-items-center align-middle">
                        <router-link class="fa fa-arrow-left btn btn-large align-middle" :to="`/menu.php`"
                            @click="backArrowClickHandler" aria="Go Back to Settings Menu"></router-link>

                        <div class="">
                            <h6 class="mb-0">Templates</h6>
                        </div>
                    </div>
                </div>
            </div>

            <div class="templates-list overflow-scroll">
                <router-link to="/manage_templates.php" class="btn btn-primary mb-2">
                    <span class="fas fa-plus fa-fw"></span>
                    <span>Add New Template</span>
                </router-link>
                <div v-if="templateSuccess" class="alert alert-success py-2 px-3" role="status">
                    {{ templateSuccess }}
                </div>
                <div v-if="templateError" class="alert alert-danger py-2 px-3" role="alert">
                    {{ templateError }}
                </div>
                <div v-if="!templatesLoaded" class="load-animation-container">
                    <img src="../../../loading-spinner.svg" alt="loading animation" width="75" height="75"/>
                </div>
                <div v-else-if="!templateError && templatePreviews.length === 0" class="text-muted py-3">
                    No templates yet. Click "Add New Template" to create your first quick response.
                </div>
                <div v-else-if="templatePreviews.length > 0" class="conditional_container table-responsive overflow-scroll" ref="conditional_container">
                    <table class="table table-striped">
                        <thead>
                            <tr>
                                <th scope="col">Name</th>
                                <th scope="col">Category</th>
                                <th scope="col">Description</th>
                                <th scope="col">Manage Templates</th>
                            </tr>
                        </thead>
                        <tbody class="overflow-scroll">
                            <TemplatePreview v-for="item in templatePreviews" :key="item.template_uuid" v-bind="item"></TemplatePreview>
                        </tbody>
                    </table>
                </div>

                <div class="card mt-3" role="region" aria-label="Automatic Missed Call Text Response">
                    <div class="card-header d-flex align-items-center justify-content-between py-2">
                        <strong>Automatic Missed Call Text Response</strong>
                        <select
                            v-if="missedCallLocalNumbers.length > 1"
                            aria-label="Select texting number"
                            class="form-select form-select-sm w-auto"
                            v-model="missedCallLocalNumber"
                            @change="onMissedCallNumberChange"
                        >
                            <option v-for="num in missedCallLocalNumbers" :key="num" :value="num">
                                {{ formatPhoneOption(num) }}
                            </option>
                        </select>
                        <span v-else-if="formattedMissedCallNumber" class="badge bg-light text-dark">{{ formattedMissedCallNumber }}</span>
                    </div>
                    <form class="card-body py-2 px-3" @submit.prevent="submitMissedCallSettings">
                        <div v-if="missedCallLoaded && !missedCallLocalNumber && !missedCallError" class="alert alert-info py-1 px-2 small" role="status">
                            This extension has no texting number assigned.
                        </div>
                        <div v-if="hasUnavailableSelectedTemplate" class="alert alert-warning py-1 px-2 small" role="alert">
                            The previously linked template is unavailable or disabled; your fallback message below will be sent until you choose another template or save.
                        </div>
                        <div v-if="missedCallError" class="alert alert-danger py-1 px-2 small" role="alert">
                            {{ missedCallError }}
                        </div>
                        <div v-if="missedCallSuccess" class="alert alert-success py-1 px-2 small" role="status">
                            {{ missedCallSuccess }}
                        </div>
                        <div class="form-check mb-2">
                            <input
                                id="missed-call-enabled"
                                type="checkbox"
                                class="form-check-input"
                                v-model="missedCallEnabled"
                                :disabled="!missedCallLoaded || !missedCallLocalNumber"
                            />
                            <label for="missed-call-enabled" class="form-check-label">
                                Automatically text external callers when a call to this number is missed
                            </label>
                        </div>
                        <div class="mb-2">
                            <label for="missed-call-template" class="form-label small mb-1">Response Template (optional, domain-wide)</label>
                            <select
                                id="missed-call-template"
                                class="form-select form-select-sm"
                                v-model="missedCallTemplateUuid"
                                :disabled="!missedCallLoaded || !missedCallLocalNumber"
                            >
                                <option value="">Use custom message below</option>
                                <option v-if="hasUnavailableSelectedTemplate" :value="missedCallTemplateUuid">
                                    {{ missedCallSavedTemplateName ? `${missedCallSavedTemplateName} (unavailable)` : '(Selected template unavailable)' }}
                                </option>
                                <option
                                    v-for="tpl in quickResponseTemplates"
                                    :key="tpl.template_uuid"
                                    :value="tpl.template_uuid"
                                >
                                    {{ tpl.templateName }}
                                </option>
                            </select>
                            <small class="text-muted">Templates are shared across your domain; edits by other users update replies using that template.</small>
                        </div>
                        <div class="mb-2">
                            <label for="missed-call-custom" class="form-label small mb-1">
                                {{ missedCallTemplateUuid ? 'Fallback Custom Message (required — used if template is disabled or deleted)' : 'Custom Reply Message' }}
                            </label>
                            <textarea
                                id="missed-call-custom"
                                rows="3"
                                maxlength="1600"
                                class="form-control form-control-sm"
                                v-model="missedCallCustomMessage"
                                :disabled="!missedCallLoaded || !missedCallLocalNumber"
                            ></textarea>
                        </div>
                        <div class="mb-2">
                            <label for="missed-call-cooldown" class="form-label small mb-1">Per-Caller Cooldown</label>
                            <select
                                id="missed-call-cooldown"
                                class="form-select form-select-sm"
                                style="max-width: 240px;"
                                v-model.number="missedCallCooldown"
                                :disabled="!missedCallLoaded || !missedCallLocalNumber"
                            >
                                <option v-for="opt in missedCallCooldownOptions" :key="opt.value" :value="opt.value">
                                    {{ opt.label }}
                                </option>
                            </select>
                            <small class="text-muted">Prevents sending repeated texts if the same caller dials multiple times in a row.</small>
                        </div>
                        <button
                            type="submit"
                            class="btn btn-sm btn-primary"
                            :disabled="missedCallSaving || !missedCallLoaded || !missedCallLocalNumber"
                        >
                            {{ missedCallSaving ? 'Saving...' : 'Save Missed-Call Settings' }}
                        </button>
                        <div v-if="lastActivitySummary" class="text-muted small mt-2" data-testid="missed-call-last-activity">
                            {{ lastActivitySummary }}
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>
#TEMPLATES_MENU {
    height: 85vh;
    overflow-y: scroll;
}
.templates-list {
    padding: 0.75rem;
}
.load-animation-container {
    text-align: center;
    padding: 1rem;
}
</style>
