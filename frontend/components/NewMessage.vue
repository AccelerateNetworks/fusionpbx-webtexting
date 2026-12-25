<script lang="ts">
import SendBox from './SendBox/SendBox.vue';
import { normalizeGroupRecipient, collectUniqueGroupRecipients } from '../lib/phoneSearch';

const MAX_GROUP_RECIPIENTS = 20;

export default {
    name: 'NewMessage',
    components: { SendBox },
    props:{
        ownNumber: String
    },
    data() {
        return {
            number: '',
            groupRecipients: [] as string[],
            groupName: '',
            recipientError: '',
            extensionUUID: this.$route.query.extension_uuid,
            _touchHandlers: null as null | { el: Element; start: any; move: any; end: any },
        }
    },
    computed: {
        hasPendingRecipientInput(): boolean {
            return this.groupRecipients.length > 0 && this.number.trim().length > 0;
        },
        effectiveGroupRecipients(): string[] {
            // Only committed chips form the group recipient list; leftover unadded input
            // is blocked via hasPendingRecipientInput instead of silently dropped or misrouted.
            if (this.groupRecipients.length === 0) {
                return [];
            }
            return collectUniqueGroupRecipients(this.groupRecipients, this.ownNumber);
        },
        isGroupMode(): boolean {
            return this.groupRecipients.length > 0;
        },
        effectiveSingleNumber(): string {
            if (this.groupRecipients.length > 0) {
                if (this.groupRecipients.length === 1 && !this.number.trim()) {
                    return this.groupRecipients[0];
                }
                return '';
            }
            return this.number;
        },
    },
    methods:{
        addRecipientsFromText(raw: string): boolean {
            this.recipientError = '';
            const trimmed = raw.trim();
            if (!trimmed) {
                return true;
            }
            const parts = trimmed.split(/[,;\n]+/).map((p) => p.trim()).filter(Boolean);
            const invalidParts: string[] = [];
            const ownNormalized = this.ownNumber ? normalizeGroupRecipient(this.ownNumber) : null;
            let hitOwnNumber = false;
            let hitCap = false;

            for (const part of parts) {
                const normalized = normalizeGroupRecipient(part);
                if (!normalized) {
                    invalidParts.push(part);
                    continue;
                }
                if (ownNormalized && normalized === ownNormalized) {
                    hitOwnNumber = true;
                    continue;
                }
                if (!this.groupRecipients.includes(normalized)) {
                    if (this.groupRecipients.length >= MAX_GROUP_RECIPIENTS) {
                        hitCap = true;
                        invalidParts.push(part);
                        continue;
                    }
                    this.groupRecipients.push(normalized);
                }
            }

            if (hitCap) {
                this.recipientError = `Group conversations support at most ${MAX_GROUP_RECIPIENTS} other recipients.`;
                this.number = invalidParts.join(', ');
                return false;
            }
            if (invalidParts.length > 0) {
                this.recipientError = `Invalid group phone number: ${invalidParts[0]}. Use 10 or 11-digit US/Canada numbers (short codes cannot join groups).`;
                this.number = invalidParts.join(', ');
                return false;
            }
            if (hitOwnNumber) {
                this.recipientError = 'Your own number is included automatically.';
            }
            this.number = '';
            return true;
        },
        addRecipient() {
            this.addRecipientsFromText(this.number);
        },
        removeRecipient(num: string) {
            this.groupRecipients = this.groupRecipients.filter((n) => n !== num);
            this.recipientError = '';
        },
        onNumberKeydown(e: KeyboardEvent) {
            if (e.key === 'Enter' || e.key === ',') {
                e.preventDefault();
                this.addRecipient();
            }
        },
        numberPaste(e: ClipboardEvent) {
            const pasted = e.clipboardData?.getData('text') || '';
            if (/[,;\n]/.test(pasted)) {
                e.preventDefault();
                const combined = this.number.trim() ? `${this.number}, ${pasted}` : pasted;
                this.addRecipientsFromText(combined);
            }
        }
    },
    mounted() {
        let touchstartY = 0;
        const refreshElement = document.getElementsByClassName("thread-header")[0];
        if (refreshElement) {
            const onTouchStart = (touchStartEvent: TouchEvent) => {
                touchstartY = touchStartEvent.touches[0].clientY;
            };
            const onTouchMove = (touchmove: TouchEvent) => {
                const touchY = touchmove.touches[0].clientY;
                const touchDiff = touchY - touchstartY;
                const pullToRefresh = document.querySelector('.pull-to-refresh');
                if (touchDiff > 0 && window.scrollY === 0 && pullToRefresh) {
                    pullToRefresh.classList.add('visible');
                }
            };
            const onTouchEnd = () => {
                const pullToRefresh = document.querySelector('.pull-to-refresh');
                if (pullToRefresh && pullToRefresh.classList.contains('visible')) {
                    pullToRefresh.classList.remove('visible');
                    location.reload();
                }
            };
            refreshElement.addEventListener('touchstart', onTouchStart);
            refreshElement.addEventListener('touchmove', onTouchMove);
            refreshElement.addEventListener('touchend', onTouchEnd);
            this._touchHandlers = { el: refreshElement, start: onTouchStart, move: onTouchMove, end: onTouchEnd };
        }
    },
    beforeUnmount() {
        if (this._touchHandlers) {
            this._touchHandlers.el.removeEventListener('touchstart', this._touchHandlers.start);
            this._touchHandlers.el.removeEventListener('touchmove', this._touchHandlers.move);
            this._touchHandlers.el.removeEventListener('touchend', this._touchHandlers.end);
            this._touchHandlers = null;
        }
    },
}

</script>
<template>
        <div id="NEW_MESSAGE">
            <div class="new-message-container">
                <div class="thread-header new-message-header">
                    <div class="thread-header-container  d-flex justify-content-between align-items-center">
                        <div>
                            <router-link class="back-link fa fa-arrow-left btn btn-large " :to="`/threadlist.php?extension_uuid=${$route.query.extension_uuid}`" aria="Go Back to threadlist!"></router-link>
                        </div>
                        <div>
                            <div class="new-message-headline"><h6 class="mb-0">New Conversation</h6></div>

                        </div>
                    </div>
                </div>
                <div class="form-group pt-1">
                    <label for="new-thread-number" class='new-thread-message'>Enter Number(s):</label>
                    <div class="recipient-input-row">
                        <input
                            class='form-control form-control-lg'
                            type="tel"
                            @paste="numberPaste"
                            @keydown="onNumberKeydown"
                            v-model="number"
                            id="new-thread-number"
                            name="new-thread-number"
                            placeholder="12065551212 or 741741"
                        />
                        <button
                            type="button"
                            class="btn btn-default add-recipient-btn"
                            @click="addRecipient"
                            title="Add another recipient to create a group text"
                        >
                            <span class="fas fa-user-plus fa-fw"></span> Add
                        </button>
                    </div>
                    <div v-if="groupRecipients.length > 0" class="recipient-chips" aria-label="Selected recipients">
                        <span v-for="rec in groupRecipients" :key="rec" class="recipient-chip">
                            {{ rec }}
                            <button
                                type="button"
                                class="chip-remove-btn"
                                :aria-label="`Remove ${rec}`"
                                @click="removeRecipient(rec)"
                            >&times;</button>
                        </span>
                    </div>
                    <div v-if="recipientError" class="recipient-error" role="alert">{{ recipientError }}</div>
                    <div v-else-if="hasPendingRecipientInput" class="recipient-error" role="status">
                        Click Add to include "{{ number.trim() }}" in this group, or clear the field before sending.
                    </div>
                    <div v-if="effectiveGroupRecipients.length >= 2" class="group-name-row">
                        <label for="new-group-name">Group Name (optional):</label>
                        <input
                            id="new-group-name"
                            type="text"
                            maxlength="120"
                            class="form-control"
                            v-model="groupName"
                            placeholder="My besties"
                        />
                    </div>
                    <label for="new-thread-number">Enter a 10/11-digit US/Canada number, a 5–6 digit short code, or click Add for multiple recipients to start a group text.</label>
                </div>
                <SendBox
                    :remoteNumber="effectiveSingleNumber"
                    :groupRecipients="effectiveGroupRecipients"
                    :groupName="groupName"
                    :hasPendingRecipientInput="hasPendingRecipientInput"
                    :ownNumber="ownNumber"
                    location="New-Message"
                    :extensionUUID="extensionUUID"
                />    
            </div>
        </div>
   
</template>

<style>
#NEW_MESSAGE {
    grid-column-start: 2;
    grid-column-end: 2;
    height: 83vh;
    border-radius:0.5rem;   
}
.new-message-header{
    border-radius:0.5rem;
}
.thread-header-container{
    display:flex;
    align-items: center;
}
.new-message-headline{
    align-items: center;
    padding-left: 1rem;
}

.new-message-container{
    border: 2px solid #5f9fd3;
    border-radius: 0.5rem;
    padding: 0.5rem;
}
.recipient-input-row {
    display: flex;
    gap: 0.5rem;
    align-items: center;
}
.add-recipient-btn {
    white-space: nowrap;
}
.recipient-chips {
    display: flex;
    flex-wrap: wrap;
    gap: 0.4rem;
    margin-top: 0.5rem;
}
.recipient-chip {
    display: inline-flex;
    align-items: center;
    gap: 0.35rem;
    padding: 0.2rem 0.55rem;
    border-radius: 999px;
    background-color: #3178B1;
    color: #fff;
    font-size: 0.85rem;
}
.chip-remove-btn {
    border: none;
    background: transparent;
    color: #fff;
    cursor: pointer;
    font-size: 1rem;
    line-height: 1;
    padding: 0;
}
.recipient-error {
    color: #c62828;
    font-size: 0.85rem;
    margin-top: 0.35rem;
}
.group-name-row {
    margin-top: 0.5rem;
    margin-bottom: 0.35rem;
}

@media screen and (width <=700px) {
    #NEW_MESSAGE {
        z-index: 5;
        grid-column-start: 1;
        grid-column-end: 1;
        height:94vh;
    }
}
</style>
