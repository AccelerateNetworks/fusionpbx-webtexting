<script lang="ts">
import { emitter } from '../../lib/global';
import { loadTemplateResponse } from '../../lib/loadTemplates';
import TemplatePreview, { TemplatePreviewInterface } from '../TemplatePreview/TemplatePreview.vue';

const safeTrim = (value: unknown): string =>
    value === null || value === undefined ? '' : String(value).trim();

export default {
    components: { TemplatePreview },
    name: 'TemplatesMenu',
    emits: {
        'leave-menu': String
    },
    data() {
        return {
            templatesLoaded: false,
            templateError: '',
            templateSuccess: '',
            templatePreviews: [] as TemplatePreviewInterface[],
            _handlers: {} as Record<string, any>,
        };
    },
    methods: {
        backArrowClickHandler() {
            emitter.emit('menu-change');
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
