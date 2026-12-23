<script lang="ts">
import { MessageData, emitter } from '../../lib/global';
import type { PropType } from 'vue';
import Moment from 'moment';
import { parseUtcTimestamp } from '../../lib/timestamps';
import type { ReactionSummary } from '../../lib/reactions';
import {
    extractAttachmentFilename,
    isVCardAttachment,
    normalizeMediaType,
    sanitizeAttachmentUrl,
} from '../../lib/vcard';
export default {
    data() {
        return {
            text: null,
            embedImage: null,
            embedVideo: null,
            download: null,
            downloadIsVCard: false,
            downloadFilename: null as string | null,
            timestampText: "-",
            interval: null,
            loaded: false,
        }
    },
    props: {
        message: {
            type: Object as PropType<MessageData>,
            required: true,
        },
        lastSender: {
            type: String,
            required: false,
        },
        displayName:{
            type: String,
            required: false            
        },
        mode:{
            type: String,
            required: true
        },
        reactions: {
            type: Array as PropType<ReactionSummary[]>,
            default: () => [],
        },
    },
    methods: {
        bumpTimestamp() {            
            if(this.message.timestamp ){
                this.timestampText = this.message.timestamp.fromNow();
            }
            else{
                this.timestampText = Moment().fromNow();
            }
        },
        emitLoaded() {
            emitter.emit('scroll-to-bottom');
        },
    },
    async updated() {
        if (!this.loaded) {
            emitter.emit('scroll-to-bottom');
            this.loaded = true;
        }
    },
    async mounted() {
        const parsedTs = parseUtcTimestamp(this.message.timestamp);
        this.timestampText = parsedTs ? parsedTs.local().format('MMM DD, YYYY h:mm') : '';
        if (this.message.cpim) {
            if (this.message.cpim.bodyText) {
                this.text = this.message.cpim.bodyText;
                return;
            }
            const mediaType = normalizeMediaType(this.message.cpim.fileContentType);
            switch (mediaType) {
                case "text/plain":
                    this.text = await this.message.cpim.getTextBody()
                    this.message.cpim.bodyText = this.text;
                    break
                case "image/png":
                case "image/jpg":
                case "image/jpeg":
                case "image/gif":
                case "image/webp": {
                    const safeImageUrl =
                        sanitizeAttachmentUrl(this.message.cpim.previewURL, true) ||
                        sanitizeAttachmentUrl(this.message.cpim.fileURL, false);
                    if (safeImageUrl) {
                        this.embedImage = safeImageUrl;
                    }
                    break;
                }
                default: {
                    const safeDownloadUrl =
                        sanitizeAttachmentUrl(this.message.cpim.previewURL, false) ||
                        sanitizeAttachmentUrl(this.message.cpim.fileURL, false);
                    if (safeDownloadUrl) {
                        this.download = safeDownloadUrl;
                        this.downloadIsVCard = isVCardAttachment(
                            this.message.cpim.fileContentType,
                            this.message.cpim.fileURL || safeDownloadUrl,
                        );
                        this.downloadFilename = extractAttachmentFilename(
                            this.message.cpim.fileURL || safeDownloadUrl,
                        );
                    }
                    break;
                }
            }
        } else if (this.message.body) {
            this.text = this.message.body;
        }
        else if (this.message.message){
            this.text = this.message.message;
        }
    },
    unmounted() {
        if (this.interval) {
            clearInterval(this.interval);
        }
    }
}
</script>

<template>
    <div class="message-wrapper" :data-message-id="message.id">
        <div class="author" :class="this.message.direction">{{ this.lastSender == this.message.from ? "" :
            this.message.from }}</div>
        <div class="message" :class="this.message.direction">
            <p class="message-body text-break" v-if="this.text">{{ this.text }}</p>
            <p class="message-body" v-if="this.embedImage" ref="embed">
                <a :href="embedImage" target="_blank" rel="noopener noreferrer">
                    <img class="message-body-inline-media" :src="embedImage" v-on:load="emitLoaded" />
                </a>
            </p>
            <p class="message-body" v-if="this.download">
                <a
                    :href="download"
                    :download="downloadFilename || undefined"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="message-attachment-link"
                >
                    <span v-if="downloadIsVCard">
                        <i class="fas fa-address-card fa-fw" aria-hidden="true"></i>
                        {{ downloadFilename || 'Contact card (.vcf)' }}
                    </span>
                    <span v-else>{{ downloadFilename || 'click to download' }}</span>
                </a>
            </p>
            <div class="d-flex flex-row-reverse text-end align-items-center gap-1" v-if="this.message.direction=='outgoing'">
                <div class="">
                    <i class="fa fa-regular fa-circle-check pl-4 end-0 mr-0 right-0" v-if="this.message.delivered === true" aria-hidden="true" title="Message Delivered"></i>
                    <i class="fa fa-regular fa-circle pl-4 end-0 mr-0 right-0" v-else-if="this.message.delivered == undefined" aria-hidden="true" title="Delivery Pending"></i>
                    <span v-else class="message-delivery-failed" role="status">
                        <i class="fa fa-regular fa-circle-xmark" aria-hidden="true" title="Message Failed to Send"></i>
                        Failed to send
                    </span>
                </div>
                <span class="ts" :title="timestampText">{{ timestampText }} </span>
            </div>
            <div class="text-end" v-else>
                <span class="ts" :title="timestampText">{{ timestampText }} </span>
            </div>
            
        </div>
        <div
            v-if="reactions && reactions.length > 0"
            class="message-reactions"
            :class="this.message.direction"
            role="group"
            aria-label="Message reactions"
        >
            <span
                v-for="r in reactions"
                :key="r.emoji"
                class="message-reaction-pill"
                role="img"
                :title="r.tooltip"
                :aria-label="r.tooltip"
            >
                <span class="message-reaction-emoji">{{ r.emoji }}</span>
                <span v-if="r.count > 1" class="message-reaction-count">{{ r.count }}</span>
            </span>
        </div>
    </div>
</template>
<style>
/*MESSAGE STYLE*/
.message-wrapper {
    margin-top: 0.5em;
}

.message {
    border: solid #aaa 1px;
    border-radius: 1em;
    padding-left: 1em;
    padding-right: 1em;
    padding-top: 0.25em;
    padding-bottom: 0.25em;
    width: fit-content;
    max-width: 75%;
}

.message.incoming {
    float: left;
    border-radius: 1em 1em 1em 0;
    background-color: #BB6025;
    color: #fff;
}

.message.outgoing{
    float:right;
    background-color: #3178B1;    
    border-radius: 1em 1em 0 1em;
    color: #fff;
    margin-right:0.5rem;
}

.author.incoming {
    margin-left: 0.75rem;
    text-align: left;
}
.author.outgoing{
    margin-right: 1.25rem;
    text-align:right;
}

.ts {
    font-size: 0.7rem;
}

.message-body {
    margin: 0;
    font-size: 1rem;
    white-space: pre-wrap;
    overflow-wrap: break-word;
}

.message-body-inline-media {
    margin-top: 0.5rem;
    max-width: 100%;
    border-radius: 0.5em;
    max-height: 300px;
    background-color:white; /* This is for png transparency so the blue / orange message bubble doesn't ruin anything*/
}

.message-reactions {
    clear: both;
    display: flex;
    flex-wrap: wrap;
    gap: 0.25rem;
    padding-top: 0.2rem;
}

.message-reactions.incoming {
    justify-content: flex-start;
    margin-left: 0.5rem;
}

.message-reactions.outgoing {
    justify-content: flex-end;
    margin-right: 0.75rem;
}

.message-reaction-pill {
    display: inline-flex;
    align-items: center;
    gap: 0.2rem;
    padding: 0.1rem 0.45rem;
    border-radius: 999px;
    background-color: #ffffff;
    border: 1px solid #d7e3ee;
    box-shadow: 0 1px 2px rgba(0, 0, 0, 0.08);
    font-size: 0.85rem;
    line-height: 1.2;
    color: #2c3e50;
}

.message-reaction-count {
    font-size: 0.75rem;
    font-weight: 600;
}

.message-attachment-link {
    color: inherit;
    text-decoration: underline;
}

.message-delivery-failed {
    display: inline-flex;
    align-items: center;
    gap: 0.25rem;
    font-size: 0.74rem;
    font-weight: 600;
    color: #ffffff;
    background-color: rgba(150, 20, 20, 0.85);
    padding: 0.1rem 0.4rem;
    border-radius: 0.25rem;
    margin-left: 0.35rem;
}

/* MESSAGE STYLES */

</style>