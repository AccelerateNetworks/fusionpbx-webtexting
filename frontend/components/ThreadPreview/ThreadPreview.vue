<script lang="ts">
import Conversation from '../conversation/Conversation.vue';
import { MessageData, emitter, state, ThreadChangePayload } from '../../lib/global';
import { formatPreviewTimestamp } from '../../lib/timestamps';

export default {
    name: 'ThreadPreview',
    props: {
        displayName: {
            type: String,
        },
        bodyPreview: {
            type: String,
        },
        link: {
            type: String,
        },
        timestamp: {
            type: [String, Number, Object],
        },
        remoteNumber: {
            type: String,
        },
        groupUUID: {
            type: String,
        },
        ownNumber: {
            type: String,
            required: true,
        },
        contactEditLink: {
            type: String,
        },
        groupMembers: {
            type: Array<String>,
        },
        activeThread: {
            type: String,
        },
        isFiltered:{
            type: Boolean,
        },
        newMessages:{
            type: Number
        },
        threadUUID:{
            type:String
        },
    },
    components: { Conversation },
    data() {
        return {
            state: state,
            newMessagesData: this.$props.newMessages ? this.$props.newMessages : 0,
            _onUpdateLastMessage: null as null | ((message: any) => void),
        };
    },
    watch: {
        newMessages(val: number | undefined) {
            if (!this.currentThread) {
                this.newMessagesData = val ? Number(val) : 0;
            }
        },
    },
    computed: {
        currentThread() {
            if(this.displayName && this.displayName == this.activeThread){
                return this.displayName;
            }
            else if (this.remoteNumber && this.remoteNumber == this.activeThread) {
                return this.remoteNumber;
            }
            else if (this.groupUUID && this.groupUUID == this.activeThread) {
                return this.groupUUID;
            }
            return false;
        },
        updatedTimestamp() {
            return formatPreviewTimestamp(this.$props.timestamp as any, this.state.nowTick);
        }
    },
    emits: {
        'thread-change': String,
        'change-active-thread': String
    },
    methods: {
        routerLinkClickHandler(event) {
            let payload:ThreadChangePayload= {key:' ',};
            if(this.displayName){
                payload.key=this.displayName;
            }
            else if (this.remoteNumber) {
                payload.key=this.remoteNumber;
            }
            else{
                payload.key=this.groupUUID;
            }
            if(this.threadUUID){
                payload.threadUUID = this.threadUUID;
            }
            payload.editLink = this.contactEditLink;
            this.newMessagesData=0;
            emitter.emit("thread-change",payload)
        },
        newMessageHandler(){
            if(this.currentThread){
                this.newMessagesData = 0;
            }
        }
    },
    mounted(){
        this._onUpdateLastMessage = (message: any) => {
            if (!message || message.direction !== 'incoming') {
                return;
            }
            if (this.currentThread) {
                return;
            }
            const contentType = message.contentType || message.content_type;
            const fromNumber = message.from || message.from_number;
            const groupUuid =
                message.group_uuid ||
                message.cpim?.headers?.['Group-UUID'] ||
                message.cpim?.headers?.['group-uuid'];

            if (contentType == "message/cpim") {
                if (groupUuid && this.groupUUID && groupUuid == this.groupUUID) {
                    this.newMessagesData++;
                } else if (!groupUuid && this.remoteNumber && this.remoteNumber == fromNumber && !this.groupUUID) {
                    this.newMessagesData++;
                }
            } else {
                if (fromNumber && fromNumber == this.remoteNumber && !this.groupUUID) {
                    this.newMessagesData++;
                }
            }
        };
        emitter.on("update-last-message", this._onUpdateLastMessage);
    },
    beforeUnmount() {
        if (this._onUpdateLastMessage) {
            emitter.off("update-last-message", this._onUpdateLastMessage);
            this._onUpdateLastMessage = null;
        }
    }
}
</script>

<template>
    <div class='tr_replace' :data-displayName="this.displayName"  v-if='true' v-bind:class="currentThread ? 'activeThread' : 'inactiveThread'">
        <div class='td_preview' v-bind:class="currentThread ? 'activeThread' : 'inactiveThread'">
            <router-link :to="this.link" class="thread-link" @click="routerLinkClickHandler">
                <div class="thread-preview-container" v-bind:class="currentThread ? 'activeThread' : 'inactiveThread'">
                    <!-- <span class="dot"></span> -->
                    <span class='thread-name' v-bind:class="currentThread ? 'activeThread' : 'inactiveThread'">{{
                        this.displayName }}</span>
                    <span class='timestamp' v-bind:class="currentThread ? 'activeThread' : 'inactiveThread'"
                        :data-timestamp="this.timestamp">{{updatedTimestamp}}</span>

                    <span class='thread-last-message' v-bind:class="currentThread ? 'activeThread' : 'inactiveThread'">{{
                        this.bodyPreview }}</span>
                        <div class="new-messages">
                            <span class="new-message-alert-dot bgc-AN-orange" v-if="newMessagesData>0">{{this.newMessagesData}}</span>
                        </div>
                </div>


            </router-link>
        </div>
    </div>
</template>

<style>
.thread-name {
    grid-column-start: 1;
    grid-column-end: 1;
    grid-row: 1;
    justify-self: start;
    color: black;
    font-size: 1rem;
}

.timestamp {
    display:inline-grid;
    grid-column-start: 2;
    grid-column-end: 2;
    grid-row: 2;
    justify-self: end;
    text-align: center;
    font-size: 0.7rem;
}

.thread-last-message {
    color: darkgray;
    grid-row-start: 2;
    grid-column-start: 1;
    grid-column-end: 1;
    justify-self: start;
    overflow:hidden;
    white-space: nowrap;
    text-overflow: ellipsis;
    max-width:200px;
}
.new-messages{
    grid-row:1;
    grid-column: 2;
    display: inline-block;
    justify-content: right;
    justify-self: right;
}
.new-message-alert-dot {    
         border-radius: 50%;
         -moz-border-radius: 50%;
         -webkit-border-radius: 50%;
         color: #ffffff;
         display: inline-block;
         font-weight: bold;
         line-height: 22px;
         margin-right: 2vw;
         text-align: center;
         width: 22px;
 
 }
 .dot:hover{
     color:#fff;
 }

.timestamp.activeThread {
    color: white;
}

.thread-name.activeThread {
    color: white;
}

.thread-last-message.activeThread {
    color: white;
}



.activeThread {
    color: white;
}

.thread-preview-container {
    border-radius: 1em;
    padding: 0.5625em;
    display: grid;
    grid-template-rows: auto auto auto;
    grid-template-columns: 65% 35%;
}
.tr_replace{
    max-height: 6rem;

}

.tr_replace:hover span {
    color: black;
}
.tr_replace:hover {
    background-color: #aaaaaa;
}

.tr_replace.activeThread:hover span {
    color: white;
}
.tr_replace.activeThread:hover {
    background-color: #aaaaaa;
}

.tr_replace.activeThread {
    background-color: #3178B1;
}

.tr_replace.activeThread:hover {
    background-color: #aaaaaa;
}

/*
.tr_replace:first-child {
    border-top-left-radius: 0.5rem;
    border-top-right-radius: 0.5rem;
}
*/
.tr_replace:last-child {
    border-bottom-left-radius: 0.5rem;
    border-bottom-right-radius: 0.5rem;
}
@media screen and (width <=700px) {
    .thread-last-message{
        max-width: 65vw;
    }    
}
@media screen and (width <=400px) {
    .thread-last-message{
        max-width: 60vw;
    }    
}
</style>