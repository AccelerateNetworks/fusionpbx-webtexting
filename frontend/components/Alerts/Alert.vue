<script lang="ts">
export type AlertData = {
    error?: string;
    ReasonPhrase?: string;
    statusCode?: string | number;
    type?: string;
};

export default {
    name: 'WTAlert',
    props: {
        error: { type: String, default: '' },
        ReasonPhrase: { type: String, default: '' },
        statusCode: { type: [String, Number], default: '' },
        type: { type: String, default: 'Error' },
        sourceURL: { type: String, default: '' },
    },
    emits: ['close'],
    computed: {
        alertClass(): string {
            const kind = (this.type || '').toLowerCase();
            if (kind === 'success') {
                return 'alert-success';
            }
            if (kind === 'warning') {
                return 'alert-warning';
            }
            return 'alert-danger';
        },
        displayMessage(): string {
            if (this.error && this.error.trim().length > 0) {
                return this.error.trim();
            }
            if (this.statusCode || this.ReasonPhrase) {
                return `Status ${this.statusCode} ${this.ReasonPhrase}`.trim();
            }
            return 'Message could not be sent.';
        },
    },
};
</script>
<template>
    <div
        class="alert alert-dismissible fade show mb-0 wt-alert"
        :class="alertClass"
        role="alert"
    >
        <div class="wt-alert-body">
            <strong>{{ displayMessage }}</strong>
            <span v-if="alertClass === 'alert-danger'" class="wt-alert-sub">
                Please try again or contact support if the problem persists.
            </span>
        </div>
        <button
            type="button"
            class="close wt-alert-close"
            aria-label="Dismiss notification"
            @click="$emit('close')"
        >
            <span aria-hidden="true">&times;</span>
        </button>
    </div>
</template>

<style scoped>
.z-6 {
    z-index: 6;
}
.wt-alert {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
}
.wt-alert-body {
    display: flex;
    flex-direction: column;
    gap: 0.15rem;
}
.wt-alert-sub {
    font-size: 0.85rem;
}
.wt-alert-close {
    border: none;
    background: transparent;
    font-size: 1.25rem;
    line-height: 1;
    cursor: pointer;
    color: inherit;
}
</style>
