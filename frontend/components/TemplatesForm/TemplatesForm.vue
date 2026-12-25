<script lang="ts">
import { emitter } from '../../lib/global';
import {
    TEMPLATE_TYPE_QUICK_RESPONSE,
    TEMPLATE_TYPE_KEYWORD_AUTO_RESPONSE,
    KEYWORD_AUTO_RESPONSE_PRESETS,
    KeywordPreset,
    isKeywordAutoResponseType,
    parseTriggerKeywords,
    formatTriggerKeywords,
    bodyMatchesAnyKeyword,
} from '../../lib/keywordTemplates';

const queryStr = (val: unknown): string =>
    typeof val === 'string' ? val : Array.isArray(val) && typeof val[0] === 'string' ? val[0] : '';

const parseEnabledFlag = (val: unknown): boolean => {
    const raw = queryStr(val).trim().toLowerCase();
    if (raw === '') {
        return true;
    }
    return raw !== 'false' && raw !== '0' && raw !== 'no';
};

export default {
    name: 'TemplatesForm',
    emits: {
        'leave-menu': String
    },
    data() {
        const rawType = queryStr(this.$route.query.template_type);
        const normalizedType = isKeywordAutoResponseType(rawType)
            ? TEMPLATE_TYPE_KEYWORD_AUTO_RESPONSE
            : TEMPLATE_TYPE_QUICK_RESPONSE;
        return {
            isSaving: false,
            formError: '',
            formSuccess: '',
            _handlers: {} as Record<string, any>,
            templateTypeOptions: [
                TEMPLATE_TYPE_QUICK_RESPONSE,
                TEMPLATE_TYPE_KEYWORD_AUTO_RESPONSE,
            ],
            keywordPresets: KEYWORD_AUTO_RESPONSE_PRESETS,
            formInputs: {
                template_uuid: queryStr(this.$route.query.email_template_uuid),
                language: queryStr(this.$route.query.template_language),
                category: queryStr(this.$route.query.template_category),
                subcategory: queryStr(this.$route.query.template_subcategory),
                subject: queryStr(this.$route.query.template_subject),
                body: queryStr(this.$route.query.template_body),
                templateType: normalizedType,
                templateName: queryStr(this.$route.query.template_name),
                enabled: parseEnabledFlag(this.$route.query.template_enabled),
                description: queryStr(this.$route.query.template_description),
            },
        };
    },
    computed: {
        isKeywordAutoResponse(): boolean {
            return isKeywordAutoResponseType(this.formInputs.templateType);
        },
        parsedKeywordsPreview(): string[] {
            return parseTriggerKeywords(this.formInputs.subject || '');
        },
    },
    methods: {
        backArrowClickHandler() {
            emitter.emit('menu-change', 'templates');
        },
        applyKeywordPreset(preset: KeywordPreset) {
            const hasExisting = Boolean(
                (this.formInputs.templateName || '').trim() ||
                (this.formInputs.subject || '').trim() ||
                (this.formInputs.body || '').trim()
            );
            if (hasExisting && typeof window !== 'undefined' && typeof window.confirm === 'function') {
                if (!window.confirm(`Replace the current fields with the "${preset.label}" preset?`)) {
                    return;
                }
            }
            this.formInputs.templateType = TEMPLATE_TYPE_KEYWORD_AUTO_RESPONSE;
            this.formInputs.templateName = preset.templateName;
            this.formInputs.subject = preset.keywords;
            this.formInputs.category = preset.category;
            this.formInputs.description = preset.description;
            this.formInputs.body = preset.body;
            this.formInputs.enabled = true;
            this.formError = '';
        },
        requestTemplateSave(event: Event) {
            event.preventDefault();
            if (this.isSaving) {
                return;
            }
            this.formError = '';
            this.formSuccess = '';

            const name = (this.formInputs.templateName || '').trim();
            const body = (this.formInputs.body || '').trim();
            if (!name || !body) {
                this.formError = 'Templates must include both a Template Name and Body.';
                return;
            }
            if (body.length > 1600) {
                this.formError = 'Template body must be 1600 characters or fewer.';
                return;
            }

            let subject = (this.formInputs.subject || '').trim();
            if (this.isKeywordAutoResponse) {
                const keywords = parseTriggerKeywords(subject);
                if (keywords.length === 0) {
                    this.formError = 'Keyword Auto-Response templates must include at least one trigger keyword (e.g. STOP, HELP, INFO).';
                    return;
                }
                if (bodyMatchesAnyKeyword(body, keywords)) {
                    this.formError = 'Reply body cannot itself match one of its own trigger keywords (prevents auto-reply loops).';
                    return;
                }
                subject = formatTriggerKeywords(subject);
                if (subject.length > 255) {
                    this.formError = 'Trigger keywords list must be 255 characters or fewer.';
                    return;
                }
            }

            this.isSaving = true;
            emitter.emit('edit-template', {
                ...this.formInputs,
                templateName: name,
                subject,
                body,
                enabled: this.formInputs.enabled ? 'true' : 'false',
            });
        },
    },
    mounted() {
        const onSaved = (payload: { action?: string }) => {
            this.isSaving = false;
            this.formError = '';
            const notice = payload?.action || 'Template saved!';
            this.$router.push({ path: '/templates.php', query: { saved: notice } });
        };
        const onFailed = (payload: { message?: string }) => {
            this.isSaving = false;
            this.formSuccess = '';
            this.formError = payload?.message || 'Failed to save template. Please try again.';
        };
        this._handlers = {
            'template-save-complete': onSaved,
            'template-save-failed': onFailed,
        };
        for (const [evt, fn] of Object.entries(this._handlers)) {
            emitter.on(evt, fn);
        }
    },
    beforeUnmount() {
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
                        <router-link class="fa fa-arrow-left btn btn-large" :to="`/templates.php`"
                            @click="backArrowClickHandler" aria="Go Back to Templates Menu"></router-link>
                        <div>
                            <h6 class="mb-0 align-middle">
                                {{ formInputs.template_uuid ? 'Edit Template' : 'Add New Template' }}
                            </h6>
                        </div>
                    </div>
                </div>
            </div>

            <form class="form-group p-3" @submit="requestTemplateSave">
                <div v-if="formError" class="alert alert-danger py-2 px-3" role="alert">
                    {{ formError }}
                </div>
                <div v-if="formSuccess" class="alert alert-success py-2 px-3" role="status">
                    {{ formSuccess }}
                </div>

                <div class="mt-form-row mb-2">
                    <label for="tpl-type" class="category-desc mandatory">Template Type</label>
                    <select id="tpl-type" class="form-control" v-model="formInputs.templateType">
                        <option v-for="typeOpt in templateTypeOptions" :key="typeOpt" :value="typeOpt">
                            {{ typeOpt }}
                        </option>
                    </select>
                </div>
                <div v-if="isKeywordAutoResponse" class="mt-form-row mb-2">
                    <div class="mb-2">
                        <small class="text-muted d-block mb-1">Compliance Presets (fills editable defaults):</small>
                        <div class="d-flex flex-wrap gap-1">
                            <button
                                v-for="preset in keywordPresets"
                                :key="preset.id"
                                type="button"
                                class="btn btn-sm btn-outline-secondary"
                                @click="applyKeywordPreset(preset)"
                            >
                                {{ preset.label }}
                            </button>
                        </div>
                    </div>
                    <label for="tpl-keywords" class="category-desc mandatory">Trigger Keywords (comma-separated)</label>
                    <input
                        id="tpl-keywords"
                        type="text"
                        maxlength="255"
                        class="form-control"
                        placeholder="STOP, UNSUBSCRIBE, CANCEL"
                        v-model="formInputs.subject"
                        required
                    />
                    <small class="text-muted d-block">
                        Matches exact 1-on-1 inbound SMS messages (case-insensitive, trailing punctuation ignored; never replies in group MMS). Admin permissions required. Avoid broad everyday words (e.g. YES, CANCEL) that may match normal customer replies. Note: if your SMS carrier already handles STOP/HELP automatically, adding a STOP/HELP rule here may send a second reply.
                    </small>
                    <div v-if="parsedKeywordsPreview.length" class="mt-1 d-flex flex-wrap gap-1">
                        <span v-for="kw in parsedKeywordsPreview" :key="kw" class="badge bg-info text-dark">
                            {{ kw }}
                        </span>
                    </div>
                </div>
                <div class="mt-form-row mb-2">
                    <label for="tpl-name" class="category-desc mandatory">Template Name</label>
                    <input id="tpl-name" type="text" maxlength="120" class="form-control" v-model="formInputs.templateName" required />
                </div>
                <div class="mt-form-row mb-2">
                    <label for="tpl-body" class="category-desc mandatory">Body ({{ formInputs.body.length }} / 1600)</label>
                    <textarea id="tpl-body" rows="4" maxlength="1600" class="form-control" v-model="formInputs.body" required></textarea>
                </div>
                <div class="mt-form-row mb-2">
                    <label for="tpl-category" class="category-desc">Category</label>
                    <input id="tpl-category" type="text" maxlength="255" class="form-control" v-model="formInputs.category" />
                </div>
                <div class="mt-form-row mb-2">
                    <label for="tpl-description" class="category-desc">Description</label>
                    <input id="tpl-description" type="text" maxlength="255" class="form-control" v-model="formInputs.description" />
                </div>
                <div class="mt-form-row mb-3 d-flex align-items-center gap-2">
                    <input type="checkbox" id="ENABLED_CHECKBOX" v-model="formInputs.enabled" />
                    <label for="ENABLED_CHECKBOX" class="mb-0">
                        {{ isKeywordAutoResponse ? 'Enabled (auto-reply to matching inbound SMS)' : 'Enabled (show in Quick Responses menu)' }}
                    </label>
                </div>
                <button type="submit" class="submit btn btn-primary" :disabled="isSaving">
                    {{ isSaving ? 'Saving...' : 'Save Template' }}
                </button>
            </form>
        </div>
    </div>
</template>

<style scoped>
</style>
