<script lang="ts">
import { emitter } from '../../lib/global';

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
        return {
            isSaving: false,
            formError: '',
            formSuccess: '',
            _handlers: {} as Record<string, any>,
            formInputs: {
                template_uuid: queryStr(this.$route.query.email_template_uuid),
                language: queryStr(this.$route.query.template_language),
                category: queryStr(this.$route.query.template_category),
                subcategory: queryStr(this.$route.query.template_subcategory),
                subject: queryStr(this.$route.query.template_subject),
                body: queryStr(this.$route.query.template_body),
                templateType: queryStr(this.$route.query.template_type) || 'Quick Response',
                templateName: queryStr(this.$route.query.template_name),
                enabled: parseEnabledFlag(this.$route.query.template_enabled),
                description: queryStr(this.$route.query.template_description),
            },
        };
    },
    methods: {
        backArrowClickHandler() {
            emitter.emit('menu-change', 'templates');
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
                this.formError = 'Quick Response templates must include both a Template Name and Body.';
                return;
            }
            if (body.length > 1600) {
                this.formError = 'Template body must be 1600 characters or fewer.';
                return;
            }

            this.isSaving = true;
            emitter.emit('edit-template', {
                ...this.formInputs,
                templateName: name,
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
                    <label for="ENABLED_CHECKBOX" class="mb-0">Enabled (show in Quick Responses menu)</label>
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
