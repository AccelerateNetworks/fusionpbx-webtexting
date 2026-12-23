<script lang="ts">
import { uploadText } from "../../lib/upload";
import { CPIM } from "../../lib/CPIM";
import { MessageData, GlobalState, emitter, state } from "../../lib/global";
import TemplateDropUpItem from "../TemplateDropUp/TemplateDropUpItem.vue";
import TemplateDropUpProps from "../TemplateDropUp/TemplateDropUpItem.vue";
import moment from "moment";
import {v4 as uuidv4} from 'uuid';
import { normalizeOutboundNumber } from "../../lib/phoneSearch";
import { saveDraft, loadDraft, clearDraft } from "../../lib/drafts";
import { isTemplateEnabled } from "../../lib/loadTemplates";

type PendingAttachment = {
  file: File;
  previewURL: string;
  progress: number;
  upload: Promise<void>;
  uploadedURL: string;
};
function validNumber(value:any):Boolean {
  return !isNaN(Number(value));
}

type TemplateDropUpProps = typeof TemplateDropUpProps;

// createRandomToken borrowed from sip.js, which does not export it :(
// https://github.com/onsip/SIP.js/blob/main/src/core/messages/utils.ts#L85
function createRandomToken(size: number, base = 32): string {
  let token = "";
  for (let i = 0; i < size; i++) {
    const r: number = Math.floor(Math.random() * base);
    token += r.toString(base);
  }
  return token;
}
export const MAXFILESIZE = 500000; //<---500KB in bytes
function verifyFileSize(file: File) {
  if (file.size < MAXFILESIZE) {
    return true;
  }
  return false;
}
function phoneNumbertoPhoneString(number: Number) {
  return number.toString().replace(/[^\d+]/g, "");
}

export default {
  data(): {
    enteredText: string;
    pendingAttachments: PendingAttachment[];
    state: GlobalState;
    templates: Array<Object>;
    templatesLoading: boolean;
    templatesError: string;
    isSendingNewMessage: boolean;
    _windowClickHandler: ((event: MouseEvent) => void) | null;
    _handlers: Record<string, any>;
    _switchingConversation: boolean;
  } {
    return {
      enteredText: "",
      pendingAttachments: [],
      state: state,
      templates: [],
      templatesLoading: false,
      templatesError: "",
      isSendingNewMessage: false,
      _windowClickHandler: null,
      _handlers: {},
      _switchingConversation: false,
    };
  },
  computed: {
    draftConversationKey(): string {
      if (this.location !== "Conversation") {
        return "";
      }
      return this.groupUUID || this.remoteNumber || "";
    },
    effectiveExtensionUUID(): string {
      return this.extensionUUID || (this.$route?.query?.extension_uuid as string) || "";
    },
  },
  watch: {
    draftConversationKey(newKey: string, oldKey: string) {
      if (oldKey) {
        saveDraft(this.effectiveExtensionUUID, oldKey, this.enteredText);
      }
      this._switchingConversation = true;
      this.enteredText = newKey ? loadDraft(this.effectiveExtensionUUID, newKey) : "";
      this.$nextTick(() => {
        this._switchingConversation = false;
      });
    },
    enteredText(newVal: string) {
      if (this._switchingConversation || !this.draftConversationKey) {
        return;
      }
      saveDraft(this.effectiveExtensionUUID, this.draftConversationKey, newVal);
    },
  },
  name: "SendBox",
  components: { TemplateDropUpItem },
  props: {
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
    location: {
      type: String,
      required: true,
    },
    extensionUUID: {
      type: String,
    },
    groupRecipients: {
      type: Array as () => string[],
      default: () => [],
    },
    groupName: {
      type: String,
      default: "",
    },
    hasPendingRecipientInput: {
      type: Boolean,
      default: false,
    },
  },
  methods: {
    loadTemplates() {
      const dropdown = document.getElementById("myDropdown");
      if (dropdown) {
        dropdown.classList.toggle("show");
        if (dropdown.classList.contains("show")) {
          this.templatesLoading = true;
          this.templatesError = "";
          emitter.emit("load-templates", {});
        }
      }
    },
    keypress(e: KeyboardEvent) {
      if (e.key == "Enter" && !e.shiftKey) {
        e.preventDefault();
        this.send();
        return false;
      }
    },
    getRandomIntInclusive(min: number, max: number):number {
      const minCeiled = Math.ceil(min);
      const maxFloored = Math.floor(max);
      return Math.floor(
        Math.random() * (maxFloored - minCeiled + 1) + minCeiled
      ); // The maximum is inclusive and the minimum is inclusive
    },
    getMessageData(targetTo?: string): MessageData {
      return {
        direction: "outgoing",
        contentType: "text/plain",
        timestamp: moment.utc(),
        id: uuidv4(),
        from: this.ownNumber,
        to: targetTo || this.remoteNumber || this.ownNumber, // remoteNumber is null for groups but we still need a To field, so set it to our own number and strip it out server side
      };
    },
    /* 
        Hit the send button on this Sendbox component 
        => Sendbox.send (below) 
        => main.ts outbound-message 
        => sendMessage.ts -> outbound-hook.php
        */
    async send() {
      console.log("[Sendbox.send] Send button hit. Validating and sending message...");
      if (this.location === "Conversation") {
        const normalizedTo = this.groupUUID ? null : normalizeOutboundNumber(this.remoteNumber);
        if (normalizedTo || this.groupUUID) {
          const textToSend = this.enteredText.trim();
          if (
            textToSend.length == 0 &&
            this.pendingAttachments.length == 0
          ) {
            this.$refs.textbox.focus();
            return;
          }

          while (this.pendingAttachments.length > 0) {
            const attachment = this.pendingAttachments.shift();
            await attachment.upload;
            if (!attachment.uploadedURL) {
              alert("Attachment upload failed. Please try again.");
              continue;
            }

            const cpim = new CPIM(attachment.uploadedURL, attachment.file.type);
            if (this.groupUUID) {
              cpim.headers["Group-UUID"] = this.groupUUID;
            }
            cpim.previewURL = attachment.previewURL;

            let message = this.getMessageData(normalizedTo || undefined);
            message.cpim = cpim;
            emitter.emit("outbound-message", message);
          }

          if (textToSend.length > 0) {
            let message = this.getMessageData(normalizedTo || undefined);
            console.log("the message is ", message);
            if (this.groupUUID) {
              const url = await uploadText(textToSend);
              const cpim = new CPIM(url, "text/plain");
              cpim.bodyText = textToSend;
              if (this.groupUUID) {
                cpim.headers["Group-UUID"] = this.groupUUID;
              }
              message.contentType = "message/cpim";
              message.cpim = cpim;
              message.body = cpim.serialize();
            } else {
              message.contentType = "text/plain";
              message.body = textToSend;
            }
            console.log('emitting message', message);
            emitter.emit("outbound-message", message);

            this.enteredText = "";
            if (this.draftConversationKey) {
              clearDraft(this.effectiveExtensionUUID, this.draftConversationKey);
            }
          }
        } else {
          let errorString =
            "Outbound number is invalid. Enter a 10/11-digit US/Canada number or a 5–6 digit short code.\n";
          if (this.remoteNumber) {
            errorString += `Outbound Number: ${this.remoteNumber}`;
          } else {
            errorString += `GroupUUID: ${this.groupUUID}`;
          }
          alert(errorString);
        }
      } else {
        this.sendNewMessage();
      }
    },
     
    async sendNewMessage() {
      if (this.isSendingNewMessage) {
        return;
      }
      if (this.hasPendingRecipientInput) {
        alert("You have an unadded number in the recipient field. Click Add to include it in the group or clear the field before sending.");
        return;
      }
      const textToSend = this.enteredText.trim();
      if (textToSend.length == 0 && this.pendingAttachments.length == 0) {
        this.$refs.textbox.focus();
        return;
      }

      const wantsGroup = !this.groupUUID && Array.isArray(this.groupRecipients) && this.groupRecipients.length >= 2;
      const preValidatedTo = (this.groupUUID || wantsGroup) ? null : normalizeOutboundNumber(this.remoteNumber);
      if (!this.groupUUID && !wantsGroup && !preValidatedTo) {
        let errorString =
          "Outbound number is invalid. Enter a 10/11-digit US/Canada number or a 5–6 digit short code.\n";
        if (this.remoteNumber) {
          errorString += `Outbound Number: ${this.remoteNumber}`;
        } else {
          errorString += `GroupUUID: ${this.groupUUID}`;
        }
        alert(errorString);
        return;
      }

      this.isSendingNewMessage = true;
      try {
        // Wait for all pending MMS uploads BEFORE creating a group so a failed upload
        // never leaves an empty group thread bumped to the top of the sidebar (#64 / #97).
        const readyAttachments: PendingAttachment[] = [];
        for (const attachment of this.pendingAttachments) {
          await attachment.upload;
          if (!attachment.uploadedURL) {
            alert("Attachment upload failed. Please remove or re-attach the file and try again.");
            return;
          }
          readyAttachments.push(attachment);
        }

        // Group conversation creation flow (#97): 2+ distinct remote recipients
        let resolvedGroupUUID: string | undefined = this.groupUUID || undefined;
        if (wantsGroup) {
          const extUUID = this.effectiveExtensionUUID;
          if (!extUUID) {
            alert("No extension detected. Reload the page.");
            return;
          }
          try {
            const resp = await fetch("/app/webtexting/create-group.php", {
              method: "POST",
              headers: { "Content-Type": "application/json" },
              body: JSON.stringify({
                extension_uuid: extUUID,
                members: this.groupRecipients,
                name: this.groupName || "",
              }),
            });
            const data = await resp.json();
            if (!resp.ok || !data || !data.group_uuid) {
              alert(data?.error || "Failed to create group conversation.");
              return;
            }
            resolvedGroupUUID = data.group_uuid;
          } catch (err) {
            console.log("[Sendbox.sendNewMessage] Failed to create group:", err);
            alert("Failed to create group conversation. Please try again.");
            return;
          }
        }

        // Upload group text before emitting so a failed text upload aborts cleanly
        let uploadedTextUrl: string | undefined;
        if (textToSend.length > 0 && resolvedGroupUUID) {
          try {
            uploadedTextUrl = await uploadText(textToSend);
          } catch (err) {
            console.log("[Sendbox.sendNewMessage] Failed to upload group text:", err);
            alert("Failed to prepare group message. Please try again.");
            return;
          }
        }

        // Commit: clear pendingAttachments and enteredText before emitting
        this.pendingAttachments = [];
        for (const attachment of readyAttachments) {
          const cpim = new CPIM(attachment.uploadedURL, attachment.file.type);
          if (resolvedGroupUUID) {
            cpim.headers["Group-UUID"] = resolvedGroupUUID;
          }
          cpim.previewURL = attachment.previewURL;

          const attachmentMsg = this.getMessageData(preValidatedTo || undefined);
          attachmentMsg.cpim = cpim;
          attachmentMsg.contentType = "message/cpim";
          attachmentMsg.body = cpim.serialize();
          if (this.extensionUUID) {
            attachmentMsg.extensionUUID = this.extensionUUID;
          }
          emitter.emit("outbound-message", attachmentMsg);
        }

        if (textToSend.length > 0) {
          let message = this.getMessageData(preValidatedTo || undefined);
          if (resolvedGroupUUID && uploadedTextUrl) {
            const cpim = new CPIM(uploadedTextUrl, "text/plain");
            cpim.bodyText = textToSend;
            cpim.headers["Group-UUID"] = resolvedGroupUUID;
            message.contentType = "message/cpim";
            message.cpim = cpim;
            message.body = cpim.serialize();
          } else {
            message.contentType = "text/plain";
            message.body = textToSend;
          }
          if (this.extensionUUID) {
            message.extensionUUID = this.extensionUUID;
          }
          console.log('emitting message', message);
          this.enteredText = "";
          emitter.emit("outbound-message", message);
        }
      } finally {
        this.isSendingNewMessage = false;
      }
    },
    onAttach(e: Event) {
      //console.log(e.target.files);
      if (this.verifyValidLocation()) {
        const target = e.target as HTMLInputElement;
        //console.log(target);
        for (const file of target.files) {
          if (verifyFileSize(file)) {
            const a: PendingAttachment = {
              file: file,
              previewURL: URL.createObjectURL(file),
              progress: 0,
              upload: null,
              uploadedURL: null,
            };
            a.upload = this.uploadAttachment(a);
            this.pendingAttachments.push(a);
          } else {
            alert(
              `The selected file is too large. We cannot send files bigger than ${
                MAXFILESIZE / 1000
              }kB.`
            );
          }
        }
      } else {
        //alert('Attachments not supported for new conversations at this time.')
      }
    },
    removeAttachment(attachment: PendingAttachment) {
      let position = this.pendingAttachments.indexOf(attachment);
      //console.log("[Sendbox.removeAttachment] Removing attachment", position, attachment);
      this.pendingAttachments.splice(position, 1);
    },
    async uploadAttachment(attachment: PendingAttachment): Promise<void> {
      if (!this.verifyValidLocation()) {
        return;
      }
      try {
        const initResp = await fetch("upload.php", {
          method: "POST",
          body: JSON.stringify({ filename: attachment.file.name }),
        });
        if (!initResp.ok) {
          console.log("[Sendbox.uploadAttachment] upload.php failed:", initResp.status);
          attachment.uploadedURL = "";
          return;
        }
        const uploadTarget = await initResp.json();
        if (!uploadTarget?.upload_url || !uploadTarget?.download_url) {
          attachment.uploadedURL = "";
          return;
        }

        const putResp = await fetch(uploadTarget.upload_url, {
          method: "PUT",
          body: await attachment.file.arrayBuffer(),
        });
        if (!putResp.ok) {
          console.log("[Sendbox.uploadAttachment] PUT upload failed:", putResp.status);
          attachment.uploadedURL = "";
          return;
        }

        attachment.uploadedURL = uploadTarget.download_url;
        attachment.progress = 100;
      } catch (err) {
        console.log("[Sendbox.uploadAttachment] Upload error:", err);
        attachment.uploadedURL = "";
      }
    },
    verifyValidLocation() {
      if (this.location === "Conversation") {
        return true;
      } else if (this.location === "New-Message") {
        return true;
      } else {
        alert("Invalid SendBox location.");
      }
      return false;
    },
    attachPendingAttachment(file: File) {
      if (verifyFileSize(file)) {
        const a: PendingAttachment = {
          file: file,
          previewURL: URL.createObjectURL(file),
          progress: 0,
          upload: null,
          uploadedURL: null,
        };
        console.log(a);
        a.upload = this.uploadAttachment(a);
        this.pendingAttachments.push(a);
      } else {
        alert(
          `The selected file is too large. We cannot send files bigger than ${
            MAXFILESIZE / 1000
          }kB.`
        );
      }
    },
    onPaste(e: ClipboardEvent)  {
      var items = e.clipboardData.items;
      //console.log(JSON.stringify(items)); // will give you the mime types
      for (const item of items) {
        switch (item.type) {
          case "image/png":
            if (this.verifyValidLocation()) {
              const file = item.getAsFile();
              this.attachPendingAttachment(file);
              break;
            } else {
              alert(
                "Attachments not supported for new conversations at this time."
              );
              break;
            }

          case "image/jpg":
            if (this.verifyValidLocation()) {
              const file = item.getAsFile();
              this.attachPendingAttachment(file);
              break;
            } else {
              alert(
                "Attachments not supported for new conversations at this time."
              );
              break;
            }

          case "image/jpeg":
            if (this.verifyValidLocation()) {
              const file = item.getAsFile();
              this.attachPendingAttachment(file);
              break;
            } else {
              alert(
                "Attachments not supported for new conversations at this time."
              );
              break;
            }
          case "text/plain":
            continue;
          default:
            //console.log("[Sendbox.onPaste] Discarding clipboard data of unknown type:", item);
        }
      }
    },
  },
  mounted() {
    if (this.draftConversationKey) {
      this._switchingConversation = true;
      this.enteredText = loadDraft(this.effectiveExtensionUUID, this.draftConversationKey);
      this.$nextTick(() => {
        this._switchingConversation = false;
      });
    }

    // Close the dropdown if the user clicks outside of it
    this._windowClickHandler = (event: MouseEvent) => {
      const target = event.target as HTMLElement | null;
      if (target && !target.matches(".dropbtn")) {
        const dropdowns = document.getElementsByClassName(
          "dropdown-content-menu"
        );
        for (let i = 0; i < dropdowns.length; i++) {
          const openDropdown = dropdowns[i];
          if (openDropdown.classList.contains("show")) {
            openDropdown.classList.remove("show");
          }
        }
      }
    };
    window.addEventListener("click", this._windowClickHandler);

    const onDropup = (payload: string) => {
      const text = typeof payload === "string" ? payload : "";
      if (this.enteredText.trim().length === 0) {
        this.enteredText = text;
      } else {
        this.enteredText = `${this.enteredText}\n${text}`;
      }
      const dropdown = document.getElementById("myDropdown");
      if (dropdown) {
        dropdown.classList.remove("show");
      }
      this.$nextTick(() => {
        const tb = this.$refs.textbox as HTMLTextAreaElement | undefined;
        if (tb) {
          tb.focus();
        }
      });
    };
    const onTemplates = (payload: Array<any>) => {
      const list = Array.isArray(payload) ? payload : [];
      this.templates = list.filter((tpl) => isTemplateEnabled(tpl));
      this.templatesLoading = false;
      this.templatesError = "";
    };
    const onTemplatesFailed = (err: { message?: string }) => {
      this.templatesLoading = false;
      this.templatesError = err?.message || "Failed to load quick responses.";
    };
    const onThreadMutated = (payload: { key?: string; action?: string }) => {
      if (payload?.action === "delete" && payload.key && payload.key === this.draftConversationKey) {
        this._switchingConversation = true;
        this.enteredText = "";
        clearDraft(this.effectiveExtensionUUID, payload.key);
        this.$nextTick(() => {
          this._switchingConversation = false;
        });
      }
    };
    this._handlers = {
      "dropup-selection-recieved": onDropup,
      "backfill-template-complete": onTemplates,
      "templates-load-failed": onTemplatesFailed,
      "thread-mutated": onThreadMutated,
    };
    for (const [evt, fn] of Object.entries(this._handlers)) {
      emitter.on(evt, fn);
    }
  },
  beforeUnmount() {
    if (this.draftConversationKey) {
      saveDraft(this.effectiveExtensionUUID, this.draftConversationKey, this.enteredText);
    }
    if (this._windowClickHandler) {
      window.removeEventListener("click", this._windowClickHandler);
      this._windowClickHandler = null;
    }
    for (const [evt, fn] of Object.entries(this._handlers)) {
      emitter.off(evt, fn);
    }
    this._handlers = {};
  },
};
</script>

<template>
  <div class="sendbox-container">
    <div class="attachment-previews">
      <div
        class="attachment-preview-wrapper"
        v-for="attachment,key in pendingAttachments"
                      :key="key"

      >
        <img
        
          :src="attachment.previewURL"
          v-if="attachment.previewURL"
          class="attachment-preview-img"
        />
        <span
          class="fas fa-trash fa-fw remove-attachment-btn"
          v-on:click="removeAttachment(attachment)"
        ></span>
        <span class="attachment-upload-progress"
          >{{ attachment.progress }}%</span
        >
      </div>
    </div>
    <div class="sendbox">
      <textarea
        maxlength="1600"
        rows="5"
        class="textentry text-break"
        autofocus="true"
        @keypress="keypress"
        v-model="enteredText"
        ref="textbox"
        v-on:paste="onPaste"
        name="text-message-entry-box"
      ></textarea>
      <div class="btn-group align-middle dropup p-2">
        <label
          v-if="location === 'Conversation' || location === 'New-Message'"
          for="attachment-upload"
          class="btn btn-attach"
        >
          <span
            class="fas fa-paperclip fa-fw"
          ></span>
        </label>
        <input
          v-if="location === 'Conversation' || location === 'New-Message'"
          type="file"
          id="attachment-upload"
          style="display: none"
          v-on:change="onAttach"
          multiple
        />
        <button
          class="btn btn-send"
          :disabled="(pendingAttachments.length == 0 && enteredText.trim().length == 0) || isSendingNewMessage || hasPendingRecipientInput"
          v-on:click="send"
        >
          <span class="fas fa-paper-plane fa-fw"></span>
        </button>
        <button
          class="btn dropdown-toggle dropbtn"
          data-toggle="dropmedown"
          aria-haspopup="true"
          aria-expanded="false"
          @click="loadTemplates"
        >
          <span class="dropbtn fas fa-comment-dots" aria-hidden="true"></span>
        </button>
        <div class="dropmedown dropup">
          <div id="myDropdown" class="dropdown-content-menu">
            <div v-if="templatesLoading && templates.length === 0" class="dropdown-content-item text-muted">
              Loading quick responses...
            </div>
            <div v-else-if="templatesError && templates.length === 0" class="dropdown-content-item text-danger">
              {{ templatesError }}
            </div>
            <div v-else-if="templates.length === 0" class="dropdown-content-item text-muted">
              No quick responses yet
            </div>
            <TemplateDropUpItem
              v-for="message in templates"
              :templateName="message.template_name"
              :templateText="message.template_body"
              :key="message.email_template_uuid || message.template_name"
            />
          </div>
        </div>
      </div>
    </div>
    <div class="char-counter-box">
      <div class="char-counter-display">{{ enteredText.length }} / 1600</div>
    </div>
  </div>
</template>

<style>
/*SENDBOX STYLES */

.sendbox {
  display: flex;
  margin-bottom: 0.5em;
  background-color: #eee;
}

.char-counter-box {
  display: grid;
  align-content: center;
  align-items: center;
  justify-items: center;
  justify-content: center;
}

.char-counter-display {
  align-content: center;
  align-items: center;
  justify-items: center;
  justify-content: center;
}

.textentry {
  border: 0;
  background-color: inherit;
  resize: none;
  /* prevent the user from resizing the text box */
  flex-grow: 1;
  font-size: 1rem;
  padding: 0.5rem;
}

.btn-attach {
  padding: 0;
  margin: auto 0;
}

.btn-send {
  flex-grow: 1;
  max-width: fit-content;
  margin: auto 0;
}

.textentry:focus {
  outline: none;
  /* hide the browser's extra focus outline */
}

.statusbox {
  font-size: 7pt;
  text-align: right;
}

.statusbox .error {
  color: #ff5555;
}

.attachment-previews {
  display: flex;
  flex-direction: row;
  /* overflow-x: auto; */
}

.attachment-preview {
  display: flex;
  justify-content: left;
  background-color: #aaa;
}

.attachment-preview-wrapper {
  display: inline-block;
  height: 150px;
  width: 150px;
  position: relative;
  color: #fff;
  text-shadow: black 0 0 15px;
}

.attachment-preview-img {
  width: 100%;
  height: 100%;
  object-fit: contain;
}

.remove-attachment-btn {
  position: absolute;
  top: 1em;
  right: 1em;
}

.attachment-upload-progress {
  position: absolute;
  bottom: 1em;
  right: 1em;
}

/* DROPDOWN MENU */

.dropbtn {
  /*
    background-color: #3498DB;
    color: white;
    */
  border: none;
  cursor: pointer;
}
/*
.dropmedown {
  /*position: relative; 
    display: inline-block;
} 
*/
.dropdown-content-menu {
  display: none;
  position: absolute;
  background-color: #f1f1f1;
  min-width: 180px;
  max-height: 240px;
  overflow-y: auto;
  box-shadow: 0px 8px 16px 0px rgba(0, 0, 0, 0.2);
  z-index: 1;
  bottom: 4rem;
  left: -160px;
}

.dropdown-content-menu a {
  color: black;
  padding: 12px 16px;
  text-decoration: none;
  display: block;
}

.dropmedown a:hover {
  background-color: #ddd;
}

.show {
  display: block;
}
</style>