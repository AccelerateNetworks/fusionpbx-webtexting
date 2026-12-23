<script lang="ts">
import { emitter } from '../../lib/global';

export default {
    name: 'TemplateDropUpItem',
    props: {
        templateName: String,
        templateText: String,
    },
    emits: {
        'dropup-selection-recieved': String,
    },
    methods: {
        selectTemplate() {
            emitter.emit('dropup-selection-recieved', this.templateText || '');
        },
    },
};
</script>
<template>
    <a class="dropdown-content-item" href="#" @click.prevent="selectTemplate">{{ templateName }}</a>
</template>
