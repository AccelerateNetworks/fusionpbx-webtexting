import { createApp } from "vue";

import { router } from "./routes";
import { calculateCPIMThreadID, RunSIPConnection } from "./lib/SIP";
import WebTextingContainer from "./components/WebTextingContainer/WebTextingContainer.vue";
import { BackfillMessages } from "./lib/backfill";
import { backfillFromTimestamp } from "./lib/backfillFromTimestamp";
import { loadPreviews } from "./lib/backfillPreviews";
import { emitter, MessageData, addMessage, updateMessageStatus, state } from "./lib/global";
import { sendMessage } from "./lib/sendMessage";
import {
  updateLastSeen,
  updateUserLastSeenOptions,
} from "./lib/updateLastSeen";
// these are passed to initializeThreadJS from php when initializeThreadJS() is called in thread.php
type ThreadOptions = {
  username: string;
  password: string;
  server: string;
  threadName?: string;
  contactEditLink?: string;
  groupMembers?: string[];
  extensionUUID: string;
  ownNumber: string;
  remoteNumber?: string;
  groupUUID?: string;
};
type ThreadPreviewOptions = {
  remoteNumber?: String;
  groupUUID?: String;
  last_message: Array<String>;
  timestamp: String;
  displayName: String;
  link: String;
  bodyPreview: String;
  ownNumber: String;
  contactEditLink: String;
  groupMembers: String[];
};
type ThreadListOptions = {
  username: string;
  password: string;
  server: string;
  extensionUUID: string;
  ownNumber: string;
  threads?: Object[];
};

type WebTextingContainerOptions = {
  username: string;
  password: string;
  server: string;
  extensionUUID: string;
  ownNumber: string;
  threads?: ThreadListOptions[];
  $thread_preview_opts: ThreadPreviewOptions[];
  displayName?: string;
  contactEditLink?: string;
  groupMembers?: string[];
  remoteNumber?: string;
  groupUUID?: string;
  refreshLink?: string;
  multiple_wt_extensions?: boolean;
};

/* This is going to be where we build and mount the app once it's been configured to run from ThreadLists worklow
 */
export const initializeWebTextingContainer =
  function initializeWebTextingContainerJS(opts: WebTextingContainerOptions) {
    let threadPreviewMap = new Map<string, ThreadPreviewOptions>(); //buildPreviews(opts);

    //how do we want to pass props into threadlist.
    //in theory threads has to be parsed and sent to each conversation component but is that state or props
    const containerProps = {
      extensionUUID: opts.extensionUUID,
      remoteNumber: opts.remoteNumber,
      groupUUID: opts.groupUUID,
      displayName: opts.username,
      ownNumber: opts.ownNumber,
      contactEditLink: opts.contactEditLink,
      groupMembers: opts.groupMembers,
      threads: opts.threads,
      threadPreviews: threadPreviewMap,
      multipleWebTextingExtensions: opts.multiple_wt_extensions,
    };
    const app = createApp(WebTextingContainer, containerProps);
    app.config.errorHandler = (err, instance, info) => {
      console.log("error from within vue:", info, err, instance);
      console.error(err);
    };
    if (opts.ownNumber[0] === "+") {
      opts.ownNumber = opts.ownNumber.substring(1);
    }
    app.use(router);
    app.mount("#TEST_DIV_FOR_TESTING_WEBTEXTING");

    // Deep-link from push notification or bookmark (threadlist.php?extension_uuid=...&number=... or &group=...)
    const initialParams = new URLSearchParams(window.location.search);
    const deepLinkNumber = initialParams.get("number");
    const deepLinkGroup = initialParams.get("group");
    if (deepLinkGroup || deepLinkNumber) {
      const targetQuery: Record<string, string> = { extension_uuid: opts.extensionUUID };
      if (deepLinkGroup) {
        targetQuery.group = deepLinkGroup;
      } else if (deepLinkNumber) {
        targetQuery.number = deepLinkNumber;
      }
      router.replace({ path: "/thread.php", query: targetQuery });
    }

    // Keep relative sidebar timestamps ticking cleanly inside Vue (#83)
    setInterval(() => {
      state.nowTick = Date.now();
    }, 30000);

    const notifyResume = () => {
      state.nowTick = Date.now();
      emitter.emit("document-unhidden");
    };
    document.addEventListener("visibilitychange", () => {
      if (!document.hidden) {
        notifyResume();
      }
    });
    window.addEventListener("pageshow", (event: PageTransitionEvent) => {
      if (event.persisted) {
        notifyResume();
      }
    });
    window.addEventListener("online", () => {
      notifyResume();
    });

    RunSIPConnection(
      opts.username,
      opts.password,
      opts.server,
      opts.ownNumber,
      opts.extensionUUID,
      opts.remoteNumber,
      opts.groupUUID
    );
    // any event that needs absolute global scope should be listened for here
    emitter.on("backfill-requested", (key: string) => {
      console.log(`main.ts backfill key ${key}`);
      //key is either a uuid or phone number. uuid length is  16
      if (key) {
        if (key.length < 15) {
          console.log(`backfill using remotenumber: ${key}`);
          BackfillMessages(opts.extensionUUID, key, undefined);
        } else {
          console.log(`backfill using group ${key}`);
          BackfillMessages(opts.extensionUUID, undefined, key);
        }
      } else {
        console.log("ignoring backfill request with no key");
      }
    });
    emitter.on(
      "conversation-accessed",
      (updateUserLastSeenObject: updateUserLastSeenOptions) => {
        //console.log("this is where we call updateLastSeen",updateUserLastSeenObject);
        updateLastSeen(updateUserLastSeenObject);
      }
    );

    emitter.on("outbound-message", async (message: MessageData) => {
      //message.timestamp = moment();
      const m = message;
      // if plain/text use to number as key
      // if it's cpim
      if (message.cpim) {
        message.body = message.cpim.serialize();
        message.contentType = 'message/cpim';
      }
      //send message via outbound-hook.php
      let sendMessageQuery: MessageData = message;
      sendMessageQuery.from_host = opts.server;
      sendMessageQuery.extensionUUID = opts.extensionUUID;
      let sendMessageResponse = await sendMessage(sendMessageQuery);
      if (sendMessageResponse && sendMessageResponse.delivered) {
        sendMessageQuery.id = sendMessageResponse.id || sendMessageQuery.id;
        sendMessageQuery.key = sendMessageResponse.key;
        sendMessageQuery.delivered = true;
        //add message to state
        let sentGroupUUID: string | undefined;
        if (message.cpim && (message.cpim.headers['Group-UUID'] || message.cpim.headers['group-uuid'])) {
          const cpimThreadID = calculateCPIMThreadID(message.cpim, message.direction, message.to, message.from);
          sentGroupUUID = message.cpim.headers['Group-UUID'] || message.cpim.headers['group-uuid'];
          addMessage(cpimThreadID, sendMessageQuery);
        }
        else {
          addMessage(message.to, sendMessageQuery);
        }
        emitter.emit('message-success', sendMessageQuery);
        if (router.currentRoute.value.path === '/createthread.php') {
          if (sentGroupUUID) {
            await loadPreviews(opts.extensionUUID, undefined, true);
            router.push(`/thread.php?extension_uuid=${opts.extensionUUID}&group=${encodeURIComponent(sentGroupUUID)}`);
          } else if (sendMessageQuery.to) {
            router.push(`/thread.php?extension_uuid=${opts.extensionUUID}&number=${encodeURIComponent(sendMessageQuery.to)}`);
          }
        }
      }
      else {
        sendMessageQuery.id = sendMessageResponse?.id || sendMessageQuery.id;
        sendMessageQuery.key = sendMessageResponse?.key;
        sendMessageQuery.delivered = false;
        let failedGroupUUID: string | undefined;
        let threadKey: string;
        if (message.cpim && (message.cpim.headers['Group-UUID'] || message.cpim.headers['group-uuid'])) {
          threadKey = calculateCPIMThreadID(message.cpim, message.direction, message.to, message.from);
          failedGroupUUID = message.cpim.headers['Group-UUID'] || message.cpim.headers['group-uuid'];
        } else {
          threadKey = sendMessageQuery.key || message.to;
        }
        sendMessageQuery.key = threadKey;
        addMessage(threadKey, sendMessageQuery);
        if (sendMessageQuery.id) {
          updateMessageStatus(threadKey, sendMessageQuery.id, false);
        }
        emitter.emit('message-failed', {
          ...sendMessageQuery,
          statusCode: sendMessageResponse?.statusCode ?? 500,
          ReasonPhrase: sendMessageResponse?.ReasonPhrase ?? 'Failed to send message',
          error: sendMessageResponse?.error ?? 'Message could not be delivered.',
          type: 'Error',
        });
        if (router.currentRoute.value.path === '/createthread.php') {
          if (failedGroupUUID) {
            await loadPreviews(opts.extensionUUID, undefined, true);
            router.push(`/thread.php?extension_uuid=${opts.extensionUUID}&group=${encodeURIComponent(failedGroupUUID)}`);
          } else if (sendMessageQuery.to) {
            await loadPreviews(opts.extensionUUID, undefined, true);
            router.push(`/thread.php?extension_uuid=${opts.extensionUUID}&number=${encodeURIComponent(sendMessageQuery.to)}`);
          }
        }
      }

    });

  }
