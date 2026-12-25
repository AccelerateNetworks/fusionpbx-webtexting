<script lang="ts">
import { emitter } from '../../lib/global';
import Alert, { AlertData } from './Alert.vue';

export default {
    components: { Alert },
    name: 'AlertFactory',
    data(): {
        AlertList: Array<AlertData & { _key: number }>;
        _nextKey: number;
        _handlers: Record<string, (payload: any) => void>;
    } {
        return {
            AlertList: [],
            _nextKey: 1,
            _handlers: {},
        };
    },
    mounted() {
        const onGroupRenameFailed = (payload: AlertData) => {
            this.AddAlert({ ...payload, type: payload?.type || 'Error' });
        };
        const onGroupRenameSuccess = (payload: AlertData) => {
            this.AddAlert({ ...payload, type: payload?.type || 'Success' });
        };
        const onMessageFailed = (payload: AlertData) => {
            this.AddAlert({ ...payload, type: payload?.type || 'Error' });
            emitter.emit('update-db-message-failed', payload);
        };
        this._handlers = {
            'group-rename-failed': onGroupRenameFailed,
            'group-rename-success': onGroupRenameSuccess,
            'message-failed': onMessageFailed,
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
    methods: {
        AddAlert(arg: AlertData) {
            this.AlertList.push({ ...arg, _key: this._nextKey++ });
            if (this.AlertList.length > 5) {
                this.AlertList.shift();
            }
        },
        RemoveAlert(key: number) {
            const idx = this.AlertList.findIndex((a) => a._key === key);
            if (idx >= 0) {
                this.AlertList.splice(idx, 1);
            }
        },
    },
};
</script>
<template>
    <div class="alert-box">
        <Alert
            v-for="alert in AlertList"
            :key="alert._key"
            :statusCode="alert.statusCode"
            :error="alert.error"
            :ReasonPhrase="alert.ReasonPhrase"
            :type="alert.type"
            @close="RemoveAlert(alert._key)"
        />
    </div>
</template>
<style scoped>
.alert-box {
    position: fixed;
    top: 1rem;
    left: 50%;
    transform: translateX(-50%);
    width: min(92vw, 600px);
    z-index: 1060;
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
    pointer-events: none;
}
.alert-box :deep(.wt-alert) {
    pointer-events: auto;
    box-shadow: 0 4px 12px rgba(0, 0, 0, 0.16);
}
</style>
