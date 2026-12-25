<script lang="ts">
import Conversation from '../conversation/Conversation.vue';
import ThreadList from '../ThreadList/ThreadList.vue';
import moment from 'moment';
import NewMessage from '../NewMessage.vue';
import { backfillFromTimestamp } from '../../lib/backfillFromTimestamp';
import { BackfillMessages } from '../../lib/backfill';
import { saveTemplate, saveTemplateQuery, } from '../../lib/saveTemplates';
import { useMatchMedia } from '../../lib/matchMedia';
import { emitter, MessageData, ThreadChangePayload, state, ThreadPreviewData, updateMessageStatus, MessageSuccessPayload, updateCurrentSessionStartTime } from '../../lib/global';
import { searchPreviews, loadPreviews } from '../../lib/backfillPreviews';
import { loadTemplates, loadTemplateQuery } from '../../lib/loadTemplates';
import { deleteTemplateQuery, deleteTemplate } from '../../lib/deleteTemplate';
import { registerForwardAddress, registerForwardingRequest } from '../../lib/messageForwarding';
import AlertFactory from '../Alerts/AlertFactory.vue';
import { checkIfForwardedAddress, checkForwardingRequest } from '../../lib/checkIfForwarded';
import { ForwardingCheckResponseObject } from '../EmailForwardMenu/EmailForwardMenu.vue';
import { toIsoUtcTimestamp } from '../../lib/timestamps';
import { applyThreadMutationToPreviews, ThreadActionType, ThreadView } from '../../lib/threadActions';

const RESUME_REFRESH_THROTTLE_MS = 1500;

//this component kind of functions as a partial state controller for the app
export default {
    name: 'WebTextingContainer',
    props: {
        ownNumber: String,
        username: String,
        threads: Array<Object>,
        extensionUUID: String,
        threadPreviews: Map<String, ThreadPreviewData>,
        multipleWebTextingExtensions: Boolean,
    },
    computed: {
        conversationSelected() {
            let selectedConvo = false;
            if (this.$route.query.number || this.$route.query.group) {
                selectedConvo = true;
            }
            return selectedConvo;
        },
        newThreadSelected() {
            let newThreadSelected = false;
            if (this.$route.path === ("/createthread.php")) {
                newThreadSelected = true;
            }
            return newThreadSelected;
        },
    },
    components: { Conversation, ThreadList, AlertFactory },
    data() {
        let contactEditLink = null;
        let title = '';
        let threadUUID = '';
        let smallScreen = useMatchMedia('(width<=700px)');
        let loadedPreviews = false;
        let remoteNumber = '';
        let email = '';
        let emailVerified = ''
        return {
            contactEditLink,
            title,
            smallScreen,
            state: state,
            previews: state.previews,
            loadedPreviews,
            threadUUID,
            email,
            emailVerified,
            lastResumeRefreshAt: 0,
            _pollingInterval: null as ReturnType<typeof setInterval> | null,
            _handlers: {} as Record<string, any>,
        };
    },
    methods: {
        calculateDisplayName() {
            if (this.$route.query.group) {
                for (let m in this.state.previews) {
                    //console.log(`group: ${m}`);
                }
            }
            else {
                for (let m in this.state.previews) {
                    //console.log(`contact: ${m}`);
                }
            }
            //console.log("display name calculated");
            return "tested";
        },
        updateLastMessage(message: MessageData) {
            if (!message) {
                return;
            }
            const isoTimestamp = toIsoUtcTimestamp(message.timestamp);
            const setPreview = (previewKey: string | undefined | null, bodyText: string) => {
                if (!previewKey) {
                    return false;
                }
                const temp = this.state.previews.get(previewKey);
                if (!temp) {
                    return false;
                }
                temp.bodyPreview = bodyText;
                temp.timestamp = isoTimestamp;
                // Fable MF3: live activity unarchives the thread immediately on the client
                temp.archived = false;
                this.state.previews.set(previewKey, temp);
                return true;
            };

            if (message.contentType == "message/cpim") {
                const groupKey =
                    message.cpim?.headers?.['group-uuid'] ||
                    message.cpim?.headers?.['Group-UUID'];
                if (groupKey) {
                    if (setPreview(groupKey, "New MMS Message")) {
                        return;
                    }
                } else {
                    const soloKey =
                        message.direction === 'incoming'
                            ? message.from
                            : message.to || (this.$route.query.number as string | undefined);
                    if (setPreview(soloKey, "New MMS Message")) {
                        return;
                    }
                }
            } else {
                const previewKey =
                    message.direction === 'incoming'
                        ? message.from
                        : message.from == this.ownNumber
                            ? message.to
                            : message.to || message.from;
                if (setPreview(previewKey, message.body ?? '')) {
                    return;
                }
            }
            // Fable MF3: If a reply arrives for a just-archived or previously deleted conversation
            // (not currently in state.previews), refresh the first page of Inbox immediately.
            if (state.activeView === 'active' && this.extensionUUID) {
                loadPreviews(this.extensionUUID, undefined, true, 'active');
            }
            this.$forceUpdate();
        },
        async handleDocumentUnhidden() {
            const nowMs = Date.now();
            if (nowMs - this.lastResumeRefreshAt < RESUME_REFRESH_THROTTLE_MS) {
                return;
            }
            this.lastResumeRefreshAt = nowMs;

            // M4: await message backfills BEFORE loadPreviews so the server's authoritative
            // unread count (`newMessages`) always lands last and never double-counts.
            const activeNumber = (this.$route.query.number as string | undefined) || undefined;
            const activeGroup = (this.$route.query.group as string | undefined) || undefined;

            await backfillFromTimestamp(this.extensionUUID, state.currentSessionStartTime);
            if (activeNumber || activeGroup) {
                const activeKey = activeGroup || activeNumber!;
                const existing = this.state.conversations[activeKey];
                if (!existing || existing.length === 0) {
                    // Conversation cache was cleared (e.g. >30 messages saturated global backfill) or not yet loaded
                    await BackfillMessages(this.extensionUUID, activeNumber, activeGroup);
                } else {
                    // Anchor on the newest server-backed message, falling back to session start
                    let anchor: string | undefined = state.currentSessionStartTime;
                    for (let i = existing.length - 1; i >= 0; i--) {
                        const msg = existing[i];
                        if (msg && msg.timestamp && typeof msg.timestamp.toISOString === 'function') {
                            anchor = msg.timestamp.toISOString();
                            break;
                        }
                    }
                    await backfillFromTimestamp(this.extensionUUID, anchor, activeNumber, activeGroup);
                }
            }
            await loadPreviews(this.extensionUUID);
        },
    },
    watch: {
        threadPreviews: {
            handler(oldPreviews, newPreviews) {
            },
            deep: true,
        },
        smallScreen: {
            handler(oldScreen, newScreen) {
                let smallScreen = useMatchMedia('(max-width<=700px)');
                if (smallScreen) {
                    let pullToRefresh = document.querySelector('.pull-to-refresh');
                }
                else {
                    let pullToRefresh = false;
                }
            }
        }
    },
    async created() {
        loadPreviews(this.extensionUUID, state.oldestMessage);
    },
    mounted() {
        const register = (event: string, fn: any) => {
            this._handlers[event] = fn;
            emitter.on(event, fn);
        };
        register('document-unhidden', () => {
            this.handleDocumentUnhidden();
        });
        register('thread-change', (payload: ThreadChangePayload) => {
            this.contactEditLink = payload.editLink;
            this.threadUUID = payload.threadUUID;
            this.title = payload.key;
            const updateUserLastSeenObject = { thread_uuid: payload.threadUUID, extension_uuid: this.$route.query.extension_uuid }
            emitter.emit("conversation-accessed", updateUserLastSeenObject)
            emitter.emit('thread-changed', payload.key);
        });
        register("new-message-ingested", (message: MessageData) => {
        });
        register("update-last-message", (message: MessageData) => {
            this.updateLastMessage(message);
        });
        register("thread-search-request", async (queryString: string) => {
            const extUUID = (this.$route.query.extension_uuid as string) || this.extensionUUID;
            if (extUUID) {
                this.loadedPreviews = false;
                await searchPreviews(queryString, extUUID, state.activeView);
            }
            else {
                emitter.emit("previews-done-loading");
                alert("No Extension detected. Reload the page");
            }
        });
        register("thread-view-change", async (payload: ThreadView | { view: ThreadView; filterString?: string }) => {
            const rawView = typeof payload === 'string' ? payload : payload?.view;
            const filterText = typeof payload === 'object' && payload?.filterString ? payload.filterString.trim() : '';
            const nextView: ThreadView = rawView === 'archived' ? 'archived' : 'active';
            if (state.activeView === nextView) {
                return;
            }
            state.activeView = nextView;
            state.previews.clear();
            state.oldestMessage = null;
            this.loadedPreviews = false;
            emitter.emit("reset-more-previews");
            if (filterText) {
                await searchPreviews(filterText, this.extensionUUID, nextView);
            } else {
                await loadPreviews(this.extensionUUID, undefined, true, nextView);
            }
        });
        register("thread-mutated", (payload: { key: string; action: ThreadActionType }) => {
            if (!payload || !payload.key) {
                return;
            }
            applyThreadMutationToPreviews(state.previews, payload.key, payload.action, state.activeView);
            if (payload.action === 'delete') {
                delete state.conversations[payload.key];
            }
            const activeKey = (this.$route.query.group as string) || (this.$route.query.number as string) || '';
            if (activeKey === payload.key && (payload.action === 'delete' || (payload.action === 'archive' && state.activeView === 'active') || (payload.action === 'unarchive' && state.activeView === 'archived'))) {
                this.title = '';
                this.threadUUID = '';
                this.contactEditLink = null;
            }
        });
        register("previews-built-and-loaded", () => {
            this.loadedPreviews = true;
        });
        register("backfill-previews-requested", () => {
            loadPreviews(this.extensionUUID, state.oldestMessage, false, state.activeView);
        });
        register("add-template", async (queryString: saveTemplateQuery) => {
            if (queryString.template_uuid) {
                queryString.template_uuid = null;
            }
            queryString.extension_uuid = this.extensionUUID;
            await saveTemplate(queryString);
        });
        register("edit-template", async (queryString: saveTemplateQuery) => {
            queryString.extension_uuid = this.extensionUUID;
            await saveTemplate(queryString);
        });
        register("load-templates", async (queryString: loadTemplateQuery) => {
            queryString.extension_uuid = this.extensionUUID;
            return await loadTemplates(queryString);
        });
        register("delete-template-request", async (args: deleteTemplateQuery) => {
            args.extension_uuid = this.extensionUUID;
            await deleteTemplate(args);
        });

        register("register-email-forwarding", async (args: registerForwardingRequest) => {
            args.extension_uuid = this.extensionUUID;
            await registerForwardAddress(args)
        });
        register("forwarded-email-check", async (args: checkForwardingRequest) => {
            args.extension_uuid = this.extensionUUID;
            await checkIfForwardedAddress(args);
        });
        register("forwarding-check-response", (args: ForwardingCheckResponseObject) => {
            this.$data.email = args.email;
            this.$data.emailVerified = args.emailVerified
            emitter.emit('returned-forwarding-check', args);
        });
        register("completed-email-forwarding-registration", (args: ForwardingCheckResponseObject) => {
            this.$data.email = args.email;
            if (args.email.length > 0) {
                this.$data.emailVerified = true;
                args.emailVerified = true;
            }
            else {
                this.$data.emailVerified = false;
                args.emailVerified = false;
            }
            emitter.emit("email-forwarding-register-success", args);
        });
        register("update-db-message-failed", (payload: { key?: string; id?: string }) => {
            if (payload?.key && payload?.id) {
                updateMessageStatus(payload.key, payload.id, false);
            }
        });
        register("message-success", (payload: MessageSuccessPayload) => {
            updateMessageStatus(payload.key, payload.id, true);
        });

        register("last-checked-timestamp", (timestamp: string) => {
            updateCurrentSessionStartTime(timestamp);
        });

        register('backfill-poll-complete', () => {
        });
        register("group-dropup-selection-recieved", (uuid: string) => {
            console.log("dev test menu", uuid);
            emitter.emit("dev-menu-group-selection", uuid);
        });
        register('web-socket-error', (err: Error) => {
            console.log("web socket error received in wtc", err);
            console.log("state.polling: ", state.polling);
            if (state.polling) {
                console.log("Web Socket Error while attempting to reconnect")
            }
            else {
                console.log("Web socket error starting 10 second polling interval")
                state.polling = true;
                this._pollingInterval = setInterval(() => backfillFromTimestamp(this.extensionUUID, state.currentSessionStartTime, undefined, undefined), 10000)
            }
        });
        register('web-socket-connected', () => {
            console.log("web socket connected received in wtc");
        });
        register('web-socket-registered', () => {
            console.log("web socket registered received in wtc");
            if (state.polling) {
                state.polling = false;
                if (this._pollingInterval) {
                    clearInterval(this._pollingInterval);
                    this._pollingInterval = null;
                }
            }
        });
    },
    beforeUnmount() {
        if (this._pollingInterval) {
            clearInterval(this._pollingInterval);
            this._pollingInterval = null;
            state.polling = false;
        }
        for (const [evt, fn] of Object.entries(this._handlers)) {
            emitter.off(evt, fn);
        }
        this._handlers = {};
    },
}
</script>

<!-- This container should default to threadlist on the left and blank space on the right.
The blank space should notify the user that they can select a thread to display that thread in the threadContainer -->
<template>
    <RouterView>

        <AlertFactory />
        <div id="WEB_TEXT_ROOT">
            <div v-if="smallScreen" class="pull-to-refresh">
                <div class="spinner-border"></div>
            </div>
            <RouterView name="leftSide" :ownNumber="ownNumber" :threads="threads"
                :threadPreviews="previews" :previewsLoaded="loadedPreviews"
                :selectedConvo="conversationSelected" :newThreadView="newThreadSelected"
                :extensionUUID="extensionUUID" :multipleWebTextingExtensions="multipleWebTextingExtensions" />


            <suspense>
                <RouterView name="rightSide" :extension_uuid="$route.query.extension_uuid"
                    :extensionUUID="extensionUUID"
                    :remoteNumber="$route.query.number" :groupUUID="$route.query.group"
                    :ownNumber="ownNumber" :displayName="title"
                    :selectedConvo="conversationSelected" :contactEditLink="contactEditLink"
                    :threadUUID="threadUUID" />
            </suspense>
            <link type="text/css" href="../../../js/style.css">
        </div>
    </RouterView>
</template>

<style>
::-webkit-scrollbar {
    width: 10px;
    height: 10px;
    padding-top: 3px;
    background-color: white;
}



::-webkit-scrollbar-thumb {
    border-radius: 6px;
    -webkit-box-shadow: inset 0 0 6px rgba(255, 255, 255, 0.5);
    background-color: #BB6025;
}

.bgc-AN-orange {
    background: #BB6025;
}

.bgc-AN-blue {
    background: #3178B1;
}

.bgc-none {
    background: none;
}

#TEST_DIV_FOR_TESTING_WEBTEXTING {
    /* height: 85vh; */
    background: none;
}


@media screen and (width<=700px) {
    #main_content {
        margin-top: 48px;
        border-radius: 0;
        -webkit-border-radius: 0;
    }

    #TEST_DIV_FOR_TESTING_WEBTEXTING {
        height: 93vh;
    }

    .pull-to-refresh {
        z-index: -1;
        position: fixed;
        top: 50px;
        width: 100%;
        height: 60px;
        display: flex;
        justify-content: center;
        align-items: center;
        transition: top 0.7s ease-in-out;
    }

    .pull-to-refresh.visible {
        top: 0;
        z-index: 1;
    }
}
</style>