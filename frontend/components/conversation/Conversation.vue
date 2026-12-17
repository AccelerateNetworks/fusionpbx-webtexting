<script lang="ts">
import { emitter, state, MessageData } from "../../lib/global";
import { CPIM } from "../../lib/CPIM";
import Message from "../message/Message.vue";
import moment from "moment";
import SendBox from "../SendBox/SendBox.vue";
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
      <div class="justify-content-end">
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
          :message="message"
          :key="message.id"
          :displayName="displayName ? displayName : null"
          :lastSender="
            index - 1 >= 0
              ? state.conversations[conversationKey][index - 1].from
              : '-1'
          "
          v-for="(message, index) in state.conversations[conversationKey]"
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