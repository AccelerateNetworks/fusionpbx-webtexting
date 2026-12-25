<script lang='ts'>
import { emitter } from '../../lib/global';
import { isKeywordAutoResponseType } from '../../lib/keywordTemplates';

export type TemplatePreviewInterface = {
    link?: string;
    template_uuid?: string;
    body: string;
    category: string;
    subcategory: string;
    language: string;
    subject: string;
    templateType: string;
    templateName: string;
    enabled: string;
    description: string;
};

export default {
    name: 'TemplatePreview',
    props: {
        link: { type: String, optional: true },
        template_uuid: { type: String, optional: true },
        body: { type: String },
        category: { type: String },
        subcategory: { type: String },
        language: { type: String },
        subject: { type: String },
        templateType: { type: String },
        enabled: { type: String },
        description: { type: String },
        templateName: { type: String },
    },
    computed: {
        isAutoReply(): boolean {
            return isKeywordAutoResponseType(this.templateType);
        },
    },
    methods: {
        deleteTemplateRequest() {
            const label = this.templateName || 'this template';
            if (typeof window !== 'undefined' && typeof window.confirm === 'function') {
                if (!window.confirm(`Delete "${label}"?`)) {
                    return;
                }
            }
            emitter.emit('delete-template-request', { template_uuid: this.template_uuid });
        },
    },
};
</script>
<template>
    <tr class="align-middle" :class="{ 'text-muted': enabled === 'false' || enabled === '0' }">
        <td class="align-middle">
            {{ templateName }}
            <span v-if="isAutoReply" class="badge bg-info text-dark ms-1">
                Auto-Reply{{ subject ? ': ' + subject : '' }}
            </span>
            <span v-if="enabled === 'false' || enabled === '0'" class="badge bg-secondary ms-1">Disabled</span>
        </td>
        <td class="align-middle">{{ category }}</td>
        <td class="align-middle">{{ description }}</td>
        <td class="align-items-center align-middle">
            <div class="d-flex gap-1">
                <router-link aria-label="Edit Template" :to="link || '/manage_templates.php'" class="btn-primary p-2 btn rounded align-middle text-center">
                    <span class="fa fa-cog"></span>
                </router-link>
                <button type="button" aria-label="Delete Template" class="btn-danger btn p-2 rounded align-middle text-center" @click="deleteTemplateRequest">
                    <span class="fa fa-trash"></span>
                </button>
            </div>
        </td>
    </tr>
</template>

<style scoped>
</style>
