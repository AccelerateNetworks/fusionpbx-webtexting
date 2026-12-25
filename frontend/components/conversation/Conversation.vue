<script lang="ts">
import { emitter, state, MessageData } from "../../lib/global";
import { CPIM } from "../../lib/CPIM";
import Message from "../message/Message.vue";
import moment from "moment";
import SendBox from "../SendBox/SendBox.vue";
import {
  buildHighlightSegments,
  mergeConversationSearchResults,
  MIN_MESSAGE_SEARCH_LEN,
  searchConversationMessages,
  SearchMessageHit,
} from "../../lib/messageSearch";
import { BackfillMessages } from "../../lib/backfill";
import { parseUtcTimestamp } from "../../lib/timestamps";
import { performThreadAction, ThreadActionType } from "../../lib/threadActions";
import { clearDraft } from "../../lib/drafts";
import { resolveReactionsForMessages, DecoratedMessage, ReactionResolution } from "../../lib/reactions";
let fetchingActive = false;
interface TestURLParams {
  extension_uuid: String;
  number?: String;
}
interface ConversationProps {
  extension_uuid: String;
  number?: String;
  group?: String;
}
type MessageResponseBundle = {
  messages: MessageQueryResponse[];
};
type MessageQuery = {
  extension_uuid: string;
  number?: string;
  group?: string;
  older_than?: string;
};
type MessageQueryResponse = {
  direction: string;
  start_stamp: string;
  content_type: string;
  message: string;
  group_uuid: string;
  to_number: string;
  from_number: string;
  id?: string;
  body?: string;
  cpim?: CPIM;
  extension_uuid?: string;
};
type MessageBundle = {
  messages: MessageData[];
};
const responseConverter = (arg: MessageQueryResponse): MessageData => {
  let cleanResponse: MessageData;
  cleanResponse.to = arg.to_number;
  cleanResponse.from = arg.from_number;
  cleanResponse.direction = arg.direction;
  cleanResponse.id = arg.id;
  cleanResponse.body = arg.body;
  cleanResponse.extensionUUID = arg.extension_uuid;
  cleanResponse.timestamp = moment.utc(arg.start_stamp);
  //console.log(m);
  switch (arg.content_type) {
    case "message/cpim":
      cleanResponse.cpim = CPIM.fromString(arg.message);
  }
  return cleanResponse;
};
const getMessages = async (queryParams: MessageQuery) => {
  if (fetchingActive) {
    //console.log("skipping duplicate message fetches");
    return;
  }
  fetchingActive = true;
  try {
    let params: MessageQuery = {
      extension_uuid: queryParams.extension_uuid,
    };
    if (queryParams.number) {
      params.number = queryParams.number;
    }
    if (queryParams.group) {
      params.group = queryParams.group;
    }
    let key = "";
    //console.log(params);
    let r = await fetch(
      "/app/webtexting/messages.php?" + new URLSearchParams(params).toString()
    );
    let response: MessageResponseBundle = await r.json();
    let messagesToReturn: MessageBundle;
    //console.log(`getMessages message response ${response.messages}`)
    response.messages = response.messages.reverse();
    for (let i = 0; i < response.messages.length; i++) {
      let m = response.messages[i];

      let clean: MessageData = responseConverter(m);
      messagesToReturn.messages.push(clean);
    }

    fetchingActive = false;
    return messagesToReturn.messages;
  } catch (e) {
    fetchingActive = false;
    //console.log("error retrieving messages", e)
  }
};
export default {
  name: "convo",
  props: {
    extension_uuid: {
      type: String,
    },
    remoteNumber: {
      type: String,
    },
    groupUUID: {
      type: String,
    },
    displayName: {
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
    selectedConvo: {
      type: Boolean,
    },
    threadUUID: {
      type: String,
    },
  },
  components: { Message, SendBox },

  data() {
    let title = "";
    if (this.displayName) {
      title = this.displayName;
    } else if (this.groupMembers) {
      title = this.groupMembers.join(", ");
    } else if (this.remoteNumber) {
      if (title.length > 0) {
        title += " (" + this.remoteNumber + ")";
      } else {
        title += this.remoteNumber;
      }
    } else if (this.groupUUID) {
      title += this.groupUUID;
    }
    let conversationKey = this.remoteNumber
      ? this.remoteNumber
      : this.groupUUID;
    return {
      bottomVisible: true,
      topVisible: false,
      backfillAvailable: true,
      state: state,
      enteredText: "",
      pendingAttachment: null,
      atBottom: true,
      title: title,
      // set by threadlist.php; FusionPBX 5.6 moved contacts from app/ to core/
      contactAddLink:
        (window as any).webtextingContactAddLink ||
        "/app/contacts/contact_edit.php",
      conversationKey: conversationKey,
      messages: new Array<MessageData>(),
      showAllGroupMembers: false,
      searchOpen: false,
      searchQuery: "",
      searchExecutedQuery: "",
      searchResults: [] as SearchMessageHit[],
      searchHasMore: false,
      searchLoading: false,
      searchError: "",
      searchStatusNote: "",
      deleteConfirmOpen: false,
      threadActionBusy: false,
      threadActionError: "",
      _searchTimer: null as ReturnType<typeof setTimeout> | null,
      _searchAbortController: null as AbortController | null,
      _searchRequestId: 0,
      _observer: null as IntersectionObserver | null,
      _handlers: {} as Record<string, any>,
      _touchHandlers: null as null | { el: Element; start: any; move: any; end: any },
    };
  },
  computed: {
    activeGroupMembers(): string[] {
      const groupId = (this.$route?.query?.group as string) || this.groupUUID;
      if (!groupId) {
        return [];
      }
      const previewMembers = this.state.previews?.get(groupId)?.groupMembers;
      if (Array.isArray(previewMembers) && previewMembers.length > 0) {
        return previewMembers.map(String);
      }
      if (Array.isArray(this.groupMembers) && this.groupMembers.length > 0) {
        return this.groupMembers.map(String);
      }
      return [];
    },
    contactAddHref(): string {
      if (this.remoteNumber) {
        return `${this.contactAddLink}#phone_number=${encodeURIComponent(this.remoteNumber)}`;
      }
      return this.contactAddLink;
    },
    isCurrentThreadArchived(): boolean {
      const key =
        (this.$route?.query?.group as string) ||
        (this.$route?.query?.number as string) ||
        this.conversationKey ||
        "";
      const preview = key ? this.state.previews?.get(key) : undefined;
      if (preview && typeof preview.archived === "boolean") {
        return preview.archived;
      }
      return this.state.activeView === "archived";
    },
    reactionResolution(): ReactionResolution {
      return resolveReactionsForMessages(
        this.state.conversations[this.conversationKey],
        this.ownNumber
      );
    },
    displayedMessages(): DecoratedMessage[] {
      return this.reactionResolution.items;
    },
  },

  mounted() {
    if (this.$route.query.number) {
      this.conversationKey = this.$route.query.number;
    } else if (this.$route.query.group) {
      this.conversationKey = this.$route.query.group;
      this.syncRenameGroupUuid();
    }

    const register = (evt: string, fn: any) => {
      this._handlers[evt] = fn;
      emitter.on(evt, fn);
    };

    register("scroll-to-bottom", this.toBottom);

    this._observer = new IntersectionObserver(this.onObserve, {
      root: this.$refs.message_container,
      rootMargin: "0px",
      threshold: 0.5,
    });
    if (this.$refs.top) {
      this._observer.observe(this.$refs.top);
    }
    if (this.$refs.bottom) {
      this._observer.observe(this.$refs.bottom);
    }

    register("backfill-complete", () => {
      if (!this.backfillAvailable) {
        return;
      } else if (this.topVisible && this.bottomVisible) {
        console.log("top and bottom of conversation visible, attempting to backfill immediately");
        return;
      }
      setTimeout(() => {
        if (this.topVisible) {
          console.log("top still visible backfill");
          emitter.emit("backfill-requested", this.conversationKey);
        }
      }, 5000);
    });

    register("conversation-fully-backfilled", () => {
      this.backfillAvailable = false;
    });
    register("new-message-ingested", () => {
      console.log("new message ingested, attempting to backfill conversation ", this.conversationKey);
      emitter.emit("backfill-requested", this.conversationKey);
      this.backfillAvailable = true;
    });

    register("thread-changed", (newDisplayName: String) => {
      this.title = newDisplayName;
    });

    let touchstartY: any = 0;
    const refreshElement = document.getElementsByClassName("thread-header")[0];
    if (refreshElement) {
      const onTouchStart = (touchStartEvent: TouchEvent) => {
        touchstartY = touchStartEvent.touches[0].clientY;
      };
      const onTouchMove = (touchmove: TouchEvent) => {
        const touchY: any = touchmove.touches[0].clientY;
        const touchDiff = touchY - touchstartY;
        const pullToRefresh = document.querySelector(".pull-to-refresh");
        if (touchDiff > 0 && window.scrollY === 0 && pullToRefresh) {
          pullToRefresh.classList.add("visible");
        }
      };
      const onTouchEnd = () => {
        const pullToRefresh = document.querySelector(".pull-to-refresh");
        if (pullToRefresh && pullToRefresh.classList.contains("visible")) {
          pullToRefresh.classList.remove("visible");
          location.reload();
        }
      };
      refreshElement.addEventListener("touchstart", onTouchStart);
      refreshElement.addEventListener("touchmove", onTouchMove);
      refreshElement.addEventListener("touchend", onTouchEnd);
      this._touchHandlers = { el: refreshElement, start: onTouchStart, move: onTouchMove, end: onTouchEnd };
    }
  },
  beforeUpdate() {
    // M1: Only sync hidden group UUID on re-renders — never overwrite #rename-group-name while typing!
    if (this.$route.query.group) {
      this.syncRenameGroupUuid();
    }
  },
  watch: {
    remoteNumber: async function (rN) {
      this.resetConversationSearch(true);
      this.resetThreadActionState();
      this.messages = [];
      this.backfillAvailable = true;
      if (this.$route.query.number || this.remoteNumber) {
        if (this.state.conversations[rN]) {
          //conversation found
          this.messages = this.state.conversations[rN];
        } else {
          this.messages = this.state.conversations[rN];
        }
        this.conversationKey = rN;
        emitter.emit("backfill-requested", rN);
      }
    },
    groupUUID: function (gUUID) {
      this.resetConversationSearch(true);
      this.resetThreadActionState();
      this.messages = [];
      this.showAllGroupMembers = false;
      if (this.$route.query.group) {
        this.messages = this.state.conversations[this.$route.query.group];
        this.conversationKey = this.$route.query.group;
        this.backfillAvailable = true;
        emitter.emit("backfill-requested", this.$route.query.group);
      }
      
    },
  },
  methods: {
    resetThreadActionState() {
      this.deleteConfirmOpen = false;
      this.threadActionBusy = false;
      this.threadActionError = "";
    },
    async runThreadLifecycleAction(action: ThreadActionType) {
      if (this.threadActionBusy) {
        return;
      }
      const extUUID =
        (this.$route?.query?.extension_uuid as string) ||
        this.extension_uuid ||
        "";
      const activeGroup =
        (this.$route?.query?.group as string) || this.groupUUID || "";
      const activeNumber = activeGroup
        ? ""
        : ((this.$route?.query?.number as string) || this.remoteNumber || "");
      const key = activeGroup || activeNumber || this.conversationKey || "";
      // Fable MF1: Never send the potentially stale container `this.threadUUID` prop
      // (which does not update on browser Back/Forward). Only include the preview's
      // UUID for the exact active route key, and always pair it with group_uuid/remote_number.
      const previewThreadUUID = key ? this.state.previews?.get(key)?.threadUUID : undefined;

      this.threadActionBusy = true;
      this.threadActionError = "";
      try {
        const result = await performThreadAction({
          extension_uuid: extUUID,
          action,
          thread_uuid: previewThreadUUID || undefined,
          group_uuid: activeGroup || undefined,
          remote_number: activeNumber || undefined,
        });
        const currentKeyAfterAwait =
          (this.$route?.query?.group as string) ||
          (this.$route?.query?.number as string) ||
          "";
        const stillSameThread = currentKeyAfterAwait === key;
        if (!result.ok) {
          if (stillSameThread) {
            this.threadActionError = result.error || "Unable to update conversation.";
          }
          return;
        }
        if (stillSameThread) {
          this.deleteConfirmOpen = false;
        }
        if (action === "delete" && extUUID && key) {
          clearDraft(extUUID, key);
        }
        emitter.emit("thread-mutated", { key, action });
        if (stillSameThread) {
          emitter.emit("thread-change", { key: "", editLink: null });
          if (this.$router && extUUID) {
            this.$router.push(`/threadlist.php?extension_uuid=${encodeURIComponent(extUUID)}`);
          }
        }
      } finally {
        this.threadActionBusy = false;
      }
    },
    toggleArchiveConversation() {
      this.deleteConfirmOpen = false;
      const action: ThreadActionType = this.isCurrentThreadArchived ? "unarchive" : "archive";
      this.runThreadLifecycleAction(action);
    },
    confirmDeleteConversation() {
      this.runThreadLifecycleAction("delete");
    },
    toggleConversationSearch() {
      if (this.searchOpen) {
        this.resetConversationSearch(true);
      } else {
        this.searchOpen = true;
        this.$nextTick(() => {
          const input = this.$refs.convo_search_input as HTMLInputElement | undefined;
          if (input) {
            input.focus();
          }
        });
      }
    },
    resetConversationSearch(closeBar = false) {
      if (this._searchTimer) {
        clearTimeout(this._searchTimer);
        this._searchTimer = null;
      }
      if (this._searchAbortController) {
        this._searchAbortController.abort();
        this._searchAbortController = null;
      }
      this._searchRequestId += 1;
      this.searchQuery = "";
      this.searchExecutedQuery = "";
      this.searchResults = [];
      this.searchHasMore = false;
      this.searchLoading = false;
      this.searchError = "";
      this.searchStatusNote = "";
      if (closeBar) {
        this.searchOpen = false;
      }
    },
    onSearchInput() {
      if (this._searchTimer) {
        clearTimeout(this._searchTimer);
        this._searchTimer = null;
      }
      const trimmed = this.searchQuery.trim();
      if (!trimmed) {
        this.resetConversationSearch(false);
        return;
      }
      if (trimmed.length < MIN_MESSAGE_SEARCH_LEN) {
        this.searchExecutedQuery = "";
        this.searchResults = [];
        this.searchHasMore = false;
        this.searchError = "";
        this.searchStatusNote = `Enter at least ${MIN_MESSAGE_SEARCH_LEN} characters to search.`;
        return;
      }
      this.searchStatusNote = "";
      this._searchTimer = setTimeout(() => {
        this.runConversationSearch();
      }, 250);
    },
    async runConversationSearch() {
      if (this._searchTimer) {
        clearTimeout(this._searchTimer);
        this._searchTimer = null;
      }
      const trimmed = this.searchQuery.trim();
      if (!trimmed) {
        this.resetConversationSearch(false);
        return;
      }
      if (trimmed.length < MIN_MESSAGE_SEARCH_LEN) {
        this.searchExecutedQuery = "";
        this.searchResults = [];
        this.searchHasMore = false;
        this.searchError = "";
        this.searchStatusNote = `Enter at least ${MIN_MESSAGE_SEARCH_LEN} characters to search.`;
        return;
      }
      const extUUID =
        this.extension_uuid ||
        (this.$route?.query?.extension_uuid as string) ||
        "";
      const activeGroup =
        (this.$route?.query?.group as string) || this.groupUUID || "";
      const activeNumber = activeGroup
        ? ""
        : ((this.$route?.query?.number as string) || this.remoteNumber || "");
      if (!extUUID || (!activeGroup && !activeNumber)) {
        return;
      }

      if (this._searchAbortController) {
        this._searchAbortController.abort();
      }
      const controller = new AbortController();
      this._searchAbortController = controller;
      const requestId = ++this._searchRequestId;

      this.searchLoading = true;
      this.searchError = "";
      this.searchStatusNote = "";

      try {
        const res = await searchConversationMessages({
          extensionUUID: extUUID,
          query: trimmed,
          groupUUID: activeGroup || undefined,
          remoteNumber: activeNumber || undefined,
          signal: controller.signal,
        });
        if (requestId !== this._searchRequestId) {
          return;
        }
        const loaded = this.state.conversations[this.conversationKey];
        this.searchResults = mergeConversationSearchResults(
          res.messages,
          loaded,
          trimmed
        );
        this.searchExecutedQuery = res.query || trimmed;
        this.searchHasMore = res.hasMore;
      } catch (err: any) {
        if (err?.name === "AbortError" || requestId !== this._searchRequestId) {
          return;
        }
        this.searchError = err?.message || "Failed to search messages.";
        this.searchResults = [];
        this.searchHasMore = false;
      } finally {
        if (requestId === this._searchRequestId) {
          this.searchLoading = false;
          if (this._searchAbortController === controller) {
            this._searchAbortController = null;
          }
        }
      }
    },
    highlightSearchSegments(text: string) {
      return buildHighlightSegments(text, this.searchExecutedQuery || this.searchQuery);
    },
    formatSearchHitTimestamp(raw: string): string {
      const parsed = parseUtcTimestamp(raw);
      return parsed ? parsed.local().format("MMM D, YYYY h:mm A") : "";
    },
    formatSearchHitSender(hit: SearchMessageHit): string {
      if (hit.direction === "outgoing") {
        return "You";
      }
      if (!this.groupUUID && !this.$route?.query?.group && this.title) {
        return String(this.title);
      }
      return hit.from_number || "Contact";
    },
    findMessageWrapper(messageId: string): HTMLElement | null {
      const container = this.$refs.message_container as HTMLElement | undefined;
      if (!container || !messageId) {
        return null;
      }
      const wrappers = container.querySelectorAll(".message-wrapper[data-message-id]");
      for (const el of Array.from(wrappers)) {
        if (el.getAttribute("data-message-id") === messageId) {
          return el as HTMLElement;
        }
      }
      return null;
    },
    scrollAndFlashMessage(targetEl: HTMLElement) {
      targetEl.scrollIntoView({ behavior: "smooth", block: "center" });
      targetEl.classList.remove("search-jump-highlight");
      void targetEl.offsetWidth;
      targetEl.classList.add("search-jump-highlight");
      setTimeout(() => {
        targetEl.classList.remove("search-jump-highlight");
      }, 2000);
    },
    async jumpToSearchHit(hit: SearchMessageHit) {
      this.searchStatusNote = "";
      if (!hit.message_uuid) {
        return;
      }
      // Fable MF1: If the matched row was collapsed into a reaction pill on its target bubble,
      // jump directly to the target bubble instead of triggering a 20-page backfill miss.
      const resolveDisplayId = (id: string): string =>
        this.reactionResolution.collapsedTargetById.get(id) || id;

      const existingEl = this.findMessageWrapper(resolveDisplayId(hit.message_uuid));
      if (existingEl) {
        this.scrollAndFlashMessage(existingEl);
        return;
      }

      // Skip backfill if the message is already loaded in memory
      const startKey = this.conversationKey;
      const loadedMessages = this.state.conversations[startKey] || [];
      if (loadedMessages.some((m) => m && m.id === hit.message_uuid)) {
        this.searchStatusNote = "Message is already loaded in this conversation.";
        return;
      }

      // Backfill older pages until the matched message is loaded in the conversation (bounded to 20 pages)
      const extUUID =
        this.extension_uuid ||
        (this.$route?.query?.extension_uuid as string) ||
        "";
      const activeGroup =
        (this.$route?.query?.group as string) || this.groupUUID || "";
      const activeNumber = activeGroup
        ? ""
        : ((this.$route?.query?.number as string) || this.remoteNumber || "");
      if (!extUUID || (!activeGroup && !activeNumber)) {
        this.searchStatusNote = "Scroll up to load older messages in this conversation.";
        return;
      }

      this.searchStatusNote = "Loading older messages to jump to match...";
      const MAX_JUMP_PAGES = 20;
      for (let page = 0; page < MAX_JUMP_PAGES; page++) {
        if (this.conversationKey !== startKey || !this.searchOpen) {
          return;
        }
        const fetched = await BackfillMessages(
          extUUID,
          activeNumber || undefined,
          activeGroup || undefined
        );
        if (this.conversationKey !== startKey || !this.searchOpen) {
          return;
        }
        if (fetched === -1) {
          // Another backfill is in flight; wait briefly and retry
          await new Promise((r) => setTimeout(r, 200));
          continue;
        }
        await this.$nextTick();
        const loadedEl = this.findMessageWrapper(resolveDisplayId(hit.message_uuid));
        if (loadedEl) {
          this.searchStatusNote = "";
          this.scrollAndFlashMessage(loadedEl);
          return;
        }
        if (fetched === 0) {
          break;
        }
      }

      this.searchStatusNote = "Match is further back in history — scroll up to load more messages.";
    },
    getCurrentGroupName(groupId: string): string {
      const preview = this.state.previews?.get(groupId);
      const rawName =
        preview && preview.displayName && preview.displayName !== groupId
          ? preview.displayName
          : this.title && this.title !== groupId
            ? String(this.title)
            : "";
      // Unnamed groups fall back to a raw comma-separated list of phone numbers; leave blank so placeholder shows
      if (!rawName || /^[\d,\s+]+$/.test(rawName)) {
        return "";
      }
      return rawName;
    },
    syncRenameGroupUuid() {
      const groupId = (this.$route.query.group as string) || this.groupUUID;
      if (!groupId) {
        return;
      }
      const groupTag =
        (document.getElementById("rename-group-uuid") as HTMLInputElement | null) ||
        (document.getElementsByName("group")[0] as HTMLInputElement | undefined);
      if (groupTag) {
        groupTag.value = groupId;
      }
    },
    openRenameGroupModal() {
      const groupId = (this.$route.query.group as string) || this.groupUUID;
      this.syncRenameGroupUuid();
      if (groupId) {
        const nameInput =
          (document.getElementById("rename-group-name") as HTMLInputElement | null) ||
          (document.querySelector('#modal-rename-group input[name="name"]') as HTMLInputElement | null);
        if (nameInput) {
          nameInput.value = this.getCurrentGroupName(groupId);
        }
      }
      if (typeof window !== "undefined" && typeof (window as any).modal_open === "function") {
        (window as any).modal_open("modal-rename-group");
      }
    },
    scrollToBottom() {
      const messageContainer = this.$refs.message_container;
      messageContainer.scrollTo(0, messageContainer.scrollHeight);
    },
    onObserve(entries: IntersectionObserverEntry[]) {
      entries.forEach((e) => {
        switch (e.target) {
          case this.$refs.bottom:
            this.bottomVisible = e.isIntersecting;
            if (e.isIntersecting) {
              this.atBottom = true;
            }
            break;
          case this.$refs.top:
            this.topVisible = e.isIntersecting;
            if (e.isIntersecting && this.backfillAvailable) {
              console.log("onObserve", this.conversationKey);
              emitter.emit("backfill-requested", this.conversationKey);
            }
            break;
          default:
        }
      });
    },
    onScroll() {
      if (this.atBottom != this.bottomVisible) {
        this.atBottom = this.bottomVisible;
      }
    },
    toBottom() {
      if (this.atBottom) {
        const messageContainer = this.$refs.message_container;
        if (messageContainer) {
          messageContainer.scrollTo(0, messageContainer.scrollHeight);
        }
      }
    },
  },
  beforeUnmount() {
    this.resetConversationSearch(true);
    if (this._observer) {
      this._observer.disconnect();
      this._observer = null;
    }
    if (this._touchHandlers) {
      this._touchHandlers.el.removeEventListener("touchstart", this._touchHandlers.start);
      this._touchHandlers.el.removeEventListener("touchmove", this._touchHandlers.move);
      this._touchHandlers.el.removeEventListener("touchend", this._touchHandlers.end);
      this._touchHandlers = null;
    }
    for (const [evt, fn] of Object.entries(this._handlers)) {
      emitter.off(evt, fn);
    }
    this._handlers = {};
  },
};
</script>

<template>
  <div
    class="thread-container"
    v-bind:class="selectedConvo ? 'show-convo' : 'hide'"
    id="THREAD"
  >
    <div
      class="thread-header d-flex justify-content-between align-items-center"
    >
      <div class="back-container">
        <router-link
          class="back-link fa fa-arrow-left btn btn-large"
          :to="`/threadlist.php?extension_uuid=${this.$route.query.extension_uuid}`"
          aria="Go Back to threadlist!"
        ></router-link>
      </div>
      <div class="m-auto text-center thread-header-title-block">
        <h5 class="m-auto">{{ title }}</h5>
        <button
          v-if="this.$route.query.group && activeGroupMembers.length > 0"
          type="button"
          class="group-members-toggle"
          :class="{ expanded: showAllGroupMembers }"
          :aria-expanded="showAllGroupMembers ? 'true' : 'false'"
          :title="activeGroupMembers.join(', ')"
          @click="showAllGroupMembers = !showAllGroupMembers"
        >
          {{ activeGroupMembers.join(', ') }}
        </button>
      </div>
      <div class="justify-content-end d-flex align-items-center">
        <button
          type="button"
          class="white btn btn-large conversation-search-toggle"
          :aria-expanded="searchOpen ? 'true' : 'false'"
          aria-label="Search messages in this conversation"
          title="Search conversation"
          @click="toggleConversationSearch"
        >
          <span class="fas fa-search fa-fw"></span>
        </button>
        <button
          type="button"
          class="white btn btn-large conversation-archive-btn"
          :disabled="threadActionBusy"
          :aria-label="isCurrentThreadArchived ? 'Unarchive conversation' : 'Archive conversation'"
          :title="isCurrentThreadArchived ? 'Move back to Inbox' : 'Archive conversation'"
          @click="toggleArchiveConversation"
        >
          <span :class="isCurrentThreadArchived ? 'fas fa-inbox fa-fw' : 'fas fa-archive fa-fw'"></span>
        </button>
        <button
          type="button"
          class="white btn btn-large conversation-delete-btn"
          :disabled="threadActionBusy"
          :aria-expanded="deleteConfirmOpen ? 'true' : 'false'"
          aria-label="Delete conversation"
          title="Delete conversation"
          @click="deleteConfirmOpen = !deleteConfirmOpen; threadActionError = ''"
        >
          <span class="fas fa-trash-alt fa-fw"></span>
        </button>
        <a
          v-if="contactEditLink"
          :href="contactEditLink"
          class="white btn btn-large"
          target="_blank"
        >
          <span class="fas fa-edit fa-fw"> </span>
        </a>

        <a
          v-else-if="this.$route.query.group"
          href="javascript: void(0);"
          class="white btn btn-large"
          @click.prevent="openRenameGroupModal"
        >
          <span class="fas fa-edit fa-fw"> </span>
        </a>
        <a
          v-else
          :href="contactAddHref"
          class="white btn btn-large"
          target="_blank"
        >
          <span class="fas fa-edit fa-fw"> </span>
        </a>
      </div>
    </div>
    <div
      v-if="deleteConfirmOpen"
      class="thread-delete-confirm"
      role="alertdialog"
      tabindex="-1"
      aria-label="Confirm delete conversation"
      @keydown.esc="deleteConfirmOpen = false"
    >
      <span class="thread-delete-confirm-text">
        Delete this conversation? Past messages will be hidden; new messages will start a fresh thread.
      </span>
      <div class="thread-delete-confirm-actions">
        <button
          type="button"
          class="btn btn-sm btn-secondary"
          :disabled="threadActionBusy"
          @click="deleteConfirmOpen = false"
        >
          Cancel
        </button>
        <button
          type="button"
          class="btn btn-sm btn-danger"
          :disabled="threadActionBusy"
          @click="confirmDeleteConversation"
        >
          {{ threadActionBusy ? 'Deleting...' : 'Delete' }}
        </button>
      </div>
    </div>
    <div v-if="threadActionError" class="thread-action-error" role="alert">
      <span>{{ threadActionError }}</span>
      <button type="button" class="thread-action-error-close" aria-label="Dismiss error" @click="threadActionError = ''">&times;</button>
    </div>
    <div v-if="searchOpen" class="conversation-search-panel">
      <form class="conversation-search-bar" @submit.prevent="runConversationSearch">
        <input
          ref="convo_search_input"
          v-model="searchQuery"
          type="search"
          maxlength="200"
          class="form-control form-control-sm conversation-search-input"
          placeholder="Search messages in this conversation..."
          aria-label="Search messages in this conversation"
          @input="onSearchInput"
          @keydown.esc="resetConversationSearch(true)"
        />
        <button
          type="submit"
          class="btn btn-sm btn-primary"
          :disabled="searchLoading || searchQuery.trim().length < 2"
        >
          Search
        </button>
        <button
          type="button"
          class="btn btn-sm btn-default"
          aria-label="Close message search"
          @click="resetConversationSearch(true)"
        >
          &times;
        </button>
      </form>
      <div v-if="this.$route.query.group || groupUUID" class="conversation-search-meta">
        Group search covers all received messages and currently loaded sent messages.
      </div>
      <div v-if="searchLoading" class="conversation-search-meta">Searching...</div>
      <div v-else-if="searchError" class="conversation-search-error" role="alert">
        {{ searchError }}
      </div>
      <div v-else-if="!searchExecutedQuery && searchStatusNote" class="conversation-search-meta">
        {{ searchStatusNote }}
      </div>
      <div v-else-if="searchExecutedQuery" class="conversation-search-results-wrap">
        <div class="conversation-search-meta">
          <span v-if="searchResults.length === 0">
            No messages matching "{{ searchExecutedQuery }}"
          </span>
          <span v-else>
            {{ searchResults.length }}{{ searchHasMore ? "+" : "" }}
            {{ searchResults.length === 1 ? "match" : "matches" }}
          </span>
          <span v-if="searchStatusNote" class="conversation-search-note">
            &middot; {{ searchStatusNote }}
          </span>
        </div>
        <div v-if="searchResults.length > 0" class="conversation-search-results">
          <button
            v-for="hit in searchResults"
            :key="hit.message_uuid"
            type="button"
            class="conversation-search-hit"
            @click="jumpToSearchHit(hit)"
          >
            <div class="conversation-search-hit-header">
              <strong>{{ formatSearchHitSender(hit) }}</strong>
              <span class="conversation-search-hit-time">{{ formatSearchHitTimestamp(hit.start_stamp) }}</span>
            </div>
            <div class="conversation-search-hit-body">
              <template v-for="(seg, idx) in highlightSearchSegments(hit.body)" :key="idx">
                <mark v-if="seg.match">{{ seg.text }}</mark>
                <template v-else>{{ seg.text }}</template>
              </template>
            </div>
          </button>
        </div>
      </div>
    </div>
    <div class="messages">
      <div
        class="message-container"
        ref="message_container"
        v-on:scroll="onScroll"
      >
        <div ref="top" :backfillAvailable="backfillAvailable" />
        <div ref="top">
          <div class="backfill" v-if="backfillAvailable">
            loading older messages
          </div>
        </div>
        <Message
          v-for="(item, index) in displayedMessages"
          :key="item.message.id || index"
          :message="item.message"
          :reactions="item.reactions"
          :displayName="displayName ? displayName : null"
          :lastSender="
            index - 1 >= 0
              ? displayedMessages[index - 1].message.from
              : '-1'
          "
          :mode="groupUUID ? 'group' : 'solo'"
        />
        <div class="message-wrapper" ref="bottom">&nbsp;</div>
      </div>
      <SendBox
        :remoteNumber="remoteNumber"
        :groupUUID="this.$route.query.group"
        :ownNumber="ownNumber"
        :extensionUUID="extension_uuid"
        location="Conversation"
      />
      <div class="statusbox">
        {{ state.connectivityStatus }} - Sending as {{ ownNumber }}
      </div>
    </div>
  </div>
</template>

<style>
#conversation {
  grid-column-start: 2;
  grid-column-end: 2;
}

.hide {
  display: none;
}

.messages {
  height: 77vh;
  margin: 0 auto;

  border-bottom-left-radius: 0.5em;
  border-bottom-right-radius: 0.5em;
  padding-left: 0.5em;
  padding-right: 0.5em;

  /* stupid hack to get the text entry box to display inside the bounds of the thread */
  display: flex;
  flex-direction: column;
}

.thread-header {
  box-shadow: 0 4px 4px -2px white;
  margin: 0 auto 3px auto;
  padding: 1em;
  background-color: #5f9fd3;
  color: #fff;
  display: flex;
  font-weight: bold;
}

.thread-header-title-block {
  min-width: 0;
  max-width: 75%;
}

.group-members-toggle {
  display: block;
  margin: 0.2rem auto 0 auto;
  padding: 0;
  border: none;
  background: transparent;
  color: rgba(255, 255, 255, 0.9);
  font-size: 0.78rem;
  font-weight: normal;
  max-width: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  cursor: pointer;
}

.group-members-toggle.expanded {
  white-space: normal;
  word-break: break-word;
}

.conversation-search-toggle {
  background: transparent;
  border: none;
}

.conversation-search-panel {
  background: #f5f9fc;
  border-bottom: 1px solid #d4e4f2;
  padding: 0.45rem 0.65rem;
}

.conversation-search-bar {
  display: flex;
  gap: 0.4rem;
  align-items: center;
}

.conversation-search-input {
  flex: 1 1 auto;
  min-width: 0;
}

.conversation-search-meta {
  font-size: 0.8rem;
  color: #556;
  margin-top: 0.35rem;
}

.conversation-search-note {
  color: #3178b1;
}

.conversation-search-error {
  font-size: 0.82rem;
  color: #c62828;
  margin-top: 0.35rem;
}

.conversation-search-results {
  max-height: 11rem;
  overflow-y: auto;
  margin-top: 0.35rem;
  display: flex;
  flex-direction: column;
  gap: 0.3rem;
}

.conversation-search-hit {
  text-align: left;
  background: #fff;
  border: 1px solid #d9e6f2;
  border-radius: 0.35rem;
  padding: 0.4rem 0.55rem;
  cursor: pointer;
}

.conversation-search-hit:hover {
  background: #eef6fd;
  border-color: #5f9fd3;
}

.conversation-search-hit-header {
  display: flex;
  justify-content: space-between;
  gap: 0.5rem;
  font-size: 0.78rem;
  color: #3178b1;
}

.conversation-search-hit-time {
  color: #777;
  white-space: nowrap;
}

.conversation-search-hit-body {
  font-size: 0.86rem;
  color: #222;
  white-space: pre-wrap;
  word-break: break-word;
  margin-top: 0.15rem;
}

.conversation-search-hit-body mark {
  background: #fff176;
  padding: 0 0.1em;
  border-radius: 2px;
}

.search-jump-highlight {
  outline: 2px solid #5f9fd3;
  border-radius: 0.5rem;
  background-color: rgba(95, 159, 211, 0.15);
}

.thread-delete-confirm {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  padding: 0.55rem 0.75rem;
  background-color: #fff3f3;
  border-bottom: 1px solid #f0c2c2;
  color: #7c1d1d;
  font-size: 0.85rem;
}

.thread-delete-confirm-actions {
  display: flex;
  gap: 0.4rem;
}

.thread-action-error {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 0.45rem 0.75rem;
  background-color: #fde8e8;
  border-bottom: 1px solid #f5b8b8;
  color: #8b1e1e;
  font-size: 0.85rem;
}

.thread-action-error-close {
  border: none;
  background: transparent;
  color: inherit;
  font-size: 1.1rem;
  line-height: 1;
  cursor: pointer;
}

.message-container {
  height: 100%;
  overflow-y: auto;
  display: flex;
  flex-flow: column;
  justify-content: flex-start;
  margin-bottom: 0.5em;
}

.backfill {
  max-width: 50em;
  margin: 0 auto;
  padding: 1em;
}

.white {
  color: white;
}

/* td:active {
    background-color: #3178B1;
    color: white;
}

td:hover {
    background-color: aliceblue;
}
*/
table {
  width: 100%;
  table-layout: fixed;
}

.timestamp {
  color: #999;
  font-size: 8pt;
  padding-left: 0.5em;
}
/*
td {
    border: solid #3178b1;
    border-radius: 1em;
}
*/

.thread-container {
  border: solid #5f9fd3 2px;
  border-bottom-left-radius: 0.5em;
  border-bottom-right-radius: 0.5em;
  border-top-left-radius: 0.5em;
  border-top-right-radius: 0.5em;
  height: 85vh;
}

@media screen and (width >700px) {
  .back-link {
    display: none;
  }
}

@media screen and (width <=700px) {
  #THREAD {
    z-index: 5;
    grid-column-start: 1;
    grid-column-end: 1;
    height: 91vh;
  }

  .thread-container {
    height: 90vh;
  }

  .messages {
    height: 80vh;
  }
}
</style>