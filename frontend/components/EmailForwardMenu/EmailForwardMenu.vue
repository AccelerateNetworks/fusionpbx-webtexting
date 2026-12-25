<script lang="ts">
import { emitter } from '../../lib/global';
import { formatMissedCallNumber } from '../../lib/missedCallAutoResponse';
import {
    UNANSWERED_DELAY_OPTIONS,
    UNANSWERED_COOLDOWN_OPTIONS,
    UnansweredAlertLastActivity,
    snapOption,
    fetchUnansweredAlerts,
    saveUnansweredAlerts,
} from '../../lib/unansweredAlerts';

export type ForwardingCheckResponseObject = {
    email: string;
    emailVerified: boolean;
};

export default {
    name: 'ForwardingPlaceholder',
    props: {
        selectedConvo: Boolean,
        ownNumber: String,
        extensionUUID: { type: String, default: '' },
        extension_uuid: { type: String, default: '' },
    },
    data() {
        return {
            phoneNumber: this.$props.ownNumber,
            emailAddress: '',
            emailVerified: false,
            alertLoaded: false,
            alertSaving: false,
            alertLocalNumber: '',
            alertLocalNumbers: [] as string[],
            alertEnabled: false,
            alertEmail: '',
            alertDelay: 15,
            alertCooldown: 60,
            alertError: '',
            alertSuccess: '',
            alertLastActivity: null as UnansweredAlertLastActivity | null,
            alertWorkerLastRunAt: null as string | null,
            delayOptions: UNANSWERED_DELAY_OPTIONS,
            cooldownOptions: UNANSWERED_COOLDOWN_OPTIONS,
            _alertLoadSeq: 0,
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
        formattedAlertNumber(): string {
            return formatMissedCallNumber(this.alertLocalNumber || this.ownNumber || '');
        },
        alertLastActivitySummary(): string {
            const act = this.alertLastActivity;
            if (!act || !act.status) {
                return '';
            }
            const who = act.remote_number ? formatMissedCallNumber(act.remote_number) : 'contact';
            let when = act.created_at || '';
            if (when) {
                const parsed = new Date(when);
                if (!Number.isNaN(parsed.getTime())) {
                    when = parsed.toLocaleString();
                }
            }
            const statusLabel = act.status === 'sent'
                ? 'Sent'
                : act.status === 'failed'
                    ? 'Failed'
                    : act.error_message === 'cooldown_active'
                        ? 'Skipped (cooldown active)'
                        : act.status;
            const reason = act.error_message && act.error_message !== 'cooldown_active' ? ` (${act.error_message})` : '';
            return `Last alert: ${statusLabel} for ${who}${when ? ' at ' + when : ''}${reason}`;
        },
        alertWorkerNotScheduled(): boolean {
            return this.alertLoaded && this.alertEnabled && !this.alertWorkerLastRunAt;
        },
    },
    watch: {
        effectiveExtensionUUID(newExt: string, oldExt: string) {
            if (newExt !== oldExt) {
                this.resetUnansweredAlertForm();
                this.loadUnansweredAlertSettings();
            }
        },
    },
    methods: {
        formatPhoneOption(num: string): string {
            return formatMissedCallNumber(num);
        },
        submitEmailForwardingRegisterRequest(e?: Event) {
            if (e) e.preventDefault();
            const params = {
                email: this.emailAddress.trim(),
                dialedNumber: this.$props.ownNumber,
            };
            emitter.emit('register-email-forwarding', params);
        },
        backArrowClickHandler() {
            emitter.emit('menu-change');
        },
        submitEmailForwardingDeregisterRequest(e?: Event) {
            if (e) e.preventDefault();
            const params = {
                email: '',
                dialedNumber: this.$props.ownNumber,
            };
            emitter.emit('register-email-forwarding', params);
            this.emailVerified = false;
        },
        resetUnansweredAlertForm() {
            this.alertLoaded = false;
            this.alertLocalNumber = '';
            this.alertLocalNumbers = [];
            this.alertEnabled = false;
            this.alertEmail = '';
            this.alertDelay = 15;
            this.alertCooldown = 60;
            this.alertError = '';
            this.alertSuccess = '';
            this.alertLastActivity = null;
        },
        async loadUnansweredAlertSettings(requestedNumber?: string) {
            const seq = ++this._alertLoadSeq;
            const ext = this.effectiveExtensionUUID;
            if (!ext) {
                this.alertLoaded = true;
                return;
            }
            const res = await fetchUnansweredAlerts(ext, requestedNumber);
            if (seq !== this._alertLoadSeq || ext !== this.effectiveExtensionUUID) {
                return;
            }
            this.alertLoaded = true;
            if (!res.ok) {
                this.alertError = res.error;
                return;
            }
            this.alertError = '';
            this.alertLocalNumber = res.localNumber;
            this.alertLocalNumbers = res.localNumbers;
            this.alertLastActivity = res.lastActivity || null;
            this.alertWorkerLastRunAt = res.workerLastRunAt || null;
            if (res.setting) {
                this.alertEnabled = Boolean(res.setting.enabled);
                this.alertEmail = res.setting.email_address || res.suggestedEmail || this.emailAddress || '';
                this.alertDelay = snapOption(res.setting.delay_minutes, UNANSWERED_DELAY_OPTIONS, 15);
                this.alertCooldown = snapOption(res.setting.cooldown_minutes, UNANSWERED_COOLDOWN_OPTIONS, 60);
            } else {
                this.alertEnabled = false;
                this.alertEmail = res.suggestedEmail || this.emailAddress || '';
                this.alertDelay = 15;
                this.alertCooldown = 60;
            }
        },
        onAlertNumberChange() {
            this.alertError = '';
            this.alertSuccess = '';
            this.loadUnansweredAlertSettings(this.alertLocalNumber);
        },
        async submitUnansweredAlertSettings() {
            if (this.alertSaving) {
                return;
            }
            this.alertError = '';
            this.alertSuccess = '';
            const ext = this.effectiveExtensionUUID;
            if (!ext) {
                this.alertError = 'No active texting extension selected.';
                return;
            }
            const email = (this.alertEmail || '').trim();
            if (this.alertEnabled && (!email || !email.includes('@'))) {
                this.alertError = 'Enter a valid email address before enabling unanswered message alerts.';
                return;
            }
            const targetNumber = this.alertLocalNumber;
            this.alertSaving = true;
            try {
                const res = await saveUnansweredAlerts({
                    extensionUUID: ext,
                    localNumber: targetNumber,
                    enabled: this.alertEnabled,
                    emailAddress: email,
                    delayMinutes: snapOption(this.alertDelay, UNANSWERED_DELAY_OPTIONS, 15),
                    cooldownMinutes: snapOption(this.alertCooldown, UNANSWERED_COOLDOWN_OPTIONS, 60),
                });
                if (ext !== this.effectiveExtensionUUID || targetNumber !== this.alertLocalNumber) {
                    return;
                }
                if (!res.ok) {
                    this.alertError = res.error;
                    return;
                }
                this.alertEnabled = Boolean(res.setting.enabled);
                this.alertEmail = res.setting.email_address || '';
                this.alertDelay = snapOption(res.setting.delay_minutes, UNANSWERED_DELAY_OPTIONS, 15);
                this.alertCooldown = snapOption(res.setting.cooldown_minutes, UNANSWERED_COOLDOWN_OPTIONS, 60);
                this.alertSuccess = this.alertEnabled
                    ? 'Unanswered message email alerts saved and enabled.'
                    : 'Unanswered message email alerts saved (currently disabled).';
            } finally {
                this.alertSaving = false;
            }
        },
    },
    mounted() {
        const checkParams = {
            dialedNumber: this.$props.ownNumber,
        };
        const onCheck = (args: ForwardingCheckResponseObject) => {
            this.emailAddress = String(args.email || '');
            this.emailVerified = Boolean(args.emailVerified);
            if (!this.alertEmail && this.emailAddress) {
                this.alertEmail = this.emailAddress;
            }
        };
        const onRegister = (args: ForwardingCheckResponseObject) => {
            this.emailAddress = String(args.email || '');
            this.emailVerified = Boolean(args.emailVerified);
            if (!this.alertEmail && this.emailAddress) {
                this.alertEmail = this.emailAddress;
            }
        };
        this._handlers = {
            'returned-forwarding-check': onCheck,
            'email-forwarding-register-success': onRegister,
        };
        for (const [evt, fn] of Object.entries(this._handlers)) {
            emitter.on(evt, fn);
        }
        emitter.emit('forwarded-email-check', checkParams);
        this.loadUnansweredAlertSettings();
    },
    beforeUnmount() {
        this._alertLoadSeq++;
        for (const [evt, fn] of Object.entries(this._handlers)) {
            emitter.off(evt, fn);
        }
        this._handlers = {};
    },
};
</script>
<template>
    <div id="EMAIL_FORWARD">
        <div class="templates-container overflow-scroll">
            <div class="thread-header new-message-header">
                <div class="thread-header-container d-flex justify-content-between align-middle align-items-center">
                    <div class="row align-items-center align-middle">
                        <router-link class="fa fa-arrow-left btn btn-large align-middle" :to="`/menu.php`"
                            @click="backArrowClickHandler" aria="Go Back to Settings Menu"></router-link>

                        <div>
                            <h6 class="mb-0">Email Forwarding &amp; Alerts</h6>
                        </div>
                    </div>
                </div>
            </div>
            <div class="p-3">
                <div class="template-form align-content-center">
                    <div class="mt-form-row pt-1">
                        <label for="formSelect1">Select the number to register for Email forwarding (supports replying by email).</label>
                        <select class="custom-select" id="formSelect1">
                            <option>{{ this.$props.ownNumber }}</option>
                        </select>
                    </div>
                    <div class="mt-form-row">
                        <label class="category-desc" for="emailInput">Email Address to forward messages to.</label>
                        <div class="area-for-text input-group">
                            <input type="email" class="form-control" id="emailInput" v-model="emailAddress" />
                            <div class="input-group-append">
                                <button class="btn btn-default" @click="submitEmailForwardingRegisterRequest">
                                    <span class="fas fa-check fa-fw"></span>
                                    <span class="pl-1">Register</span>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
                <div>
                    <label v-if="!selectedConvo" class="">Forward new text messages to your Email and reply directly from your inbox.</label>
                </div>
                <div>
                    <button class="btn btn-danger mb-1" @click="submitEmailForwardingDeregisterRequest">
                        <span class="fas fa-times fa-fw"></span>
                        <span class="pl-1">Unregister</span>
                    </button>
                </div>
                <div>
                    <label v-if="emailVerified">✓ Email Forwarding set up.</label>
                </div>

                <div class="card mt-3" role="region" aria-label="Unanswered Message Email Alerts">
                    <div class="card-header d-flex align-items-center justify-content-between py-2">
                        <strong>Unanswered Message Email Alerts</strong>
                        <select
                            v-if="alertLocalNumbers.length > 1"
                            aria-label="Select texting number for unanswered alerts"
                            class="form-select form-select-sm w-auto"
                            v-model="alertLocalNumber"
                            @change="onAlertNumberChange"
                        >
                            <option v-for="num in alertLocalNumbers" :key="num" :value="num">
                                {{ formatPhoneOption(num) }}
                            </option>
                        </select>
                        <span v-else-if="formattedAlertNumber" class="badge bg-light text-dark">{{ formattedAlertNumber }}</span>
                    </div>
                    <form class="card-body py-2 px-3" @submit.prevent="submitUnansweredAlertSettings">
                        <div v-if="alertLoaded && !alertLocalNumber && !alertError" class="alert alert-info py-1 px-2 small" role="status">
                            This extension has no texting number assigned.
                        </div>
                        <div v-if="alertWorkerNotScheduled" class="alert alert-warning py-1 px-2 small" role="status">
                            Background alert worker has not reported a recent run yet; ask your administrator to schedule <code>scripts/process-unanswered-email-alerts.php</code>.
                        </div>
                        <div v-if="alertError" class="alert alert-danger py-1 px-2 small" role="alert">
                            {{ alertError }}
                        </div>
                        <div v-if="alertSuccess" class="alert alert-success py-1 px-2 small" role="status">
                            {{ alertSuccess }}
                        </div>
                        <div class="form-check mb-2">
                            <input
                                id="unanswered-alert-enabled"
                                type="checkbox"
                                class="form-check-input"
                                v-model="alertEnabled"
                                :disabled="!alertLoaded || !alertLocalNumber"
                            />
                            <label for="unanswered-alert-enabled" class="form-check-label">
                                Email me when an unread 1-on-1 text from an external number goes unanswered
                            </label>
                        </div>
                        <div class="mb-2">
                            <label for="unanswered-alert-email" class="form-label small mb-1">Alert Email Address</label>
                            <input
                                id="unanswered-alert-email"
                                type="email"
                                class="form-control form-control-sm"
                                v-model="alertEmail"
                                maxlength="254"
                                placeholder="you@example.com"
                                :disabled="!alertLoaded || !alertLocalNumber"
                            />
                        </div>
                        <div class="row g-2 mb-2">
                            <div class="col-sm-6">
                                <label for="unanswered-alert-delay" class="form-label small mb-1">Notify After</label>
                                <select
                                    id="unanswered-alert-delay"
                                    class="form-select form-select-sm"
                                    v-model.number="alertDelay"
                                    :disabled="!alertLoaded || !alertLocalNumber"
                                >
                                    <option v-for="opt in delayOptions" :key="opt.value" :value="opt.value">
                                        {{ opt.label }}
                                    </option>
                                </select>
                            </div>
                            <div class="col-sm-6">
                                <label for="unanswered-alert-cooldown" class="form-label small mb-1">Per-Thread Cooldown</label>
                                <select
                                    id="unanswered-alert-cooldown"
                                    class="form-select form-select-sm"
                                    v-model.number="alertCooldown"
                                    :disabled="!alertLoaded || !alertLocalNumber"
                                >
                                    <option v-for="opt in cooldownOptions" :key="opt.value" :value="opt.value">
                                        {{ opt.label }}
                                    </option>
                                </select>
                            </div>
                        </div>
                        <button
                            type="submit"
                            class="btn btn-sm btn-primary"
                            :disabled="alertSaving || !alertLoaded || !alertLocalNumber"
                        >
                            {{ alertSaving ? 'Saving...' : 'Save Alert Settings' }}
                        </button>
                        <div v-if="alertLastActivitySummary" class="text-muted small mt-2" data-testid="unanswered-alert-last-activity">
                            {{ alertLastActivitySummary }}
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</template>
<style scoped>
#EMAIL_FORWARD {
    grid-column-start: 2;
    grid-column-end: 2;
    display: grid;
    grid-template-columns: 100%;
    grid-template-rows: auto auto auto;
    height: 85vh;
    overflow-y: scroll;
}
.center {
    grid-column-start: 1;
    grid-row-start: 1;
    align-self: center;
    justify-self: center;
}

@media screen and (width <= 700px) {
    #NO_MESSAGES {
        display: none;
    }
    #EMAIL_FORWARD {
        grid-column-start: 1;
        grid-column-end: 2;
    }
}
</style>
