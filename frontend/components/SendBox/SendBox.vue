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
import { isKeywordAutoResponseType } from "../../lib/keywordTemplates";
import {
  ScheduledMessage,
  defaultScheduleInputValue,
  presetInOneHour,
  presetTomorrowMorning,
  localDateTimeToUtcIso,
  formatScheduledDisplayTime,
  fetchScheduledMessages,
  createScheduledMessage,
  cancelScheduledMessage,
} from "../../lib/scheduledMessages";
import {
  buildVCard30,
  ContactCardProfile,
  emptyContactCard,
  isVCardAttachment,
  loadContactCard,
  saveContactCard,
} from "../../lib/vcard";

type PendingAttachment = {
  file: File;
  previewURL: string;
  signedDownloadURL: string;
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
    vcardPanelOpen: boolean;
    vcardError: string;
    vcardForm: ContactCardProfile;
    schedulePanelOpen: boolean;
    scheduleDateTime: string;
    scheduleError: string;
    scheduleQueueError: string;
    scheduleSuccess: string;
    scheduleSubmitting: boolean;
    scheduledMessages: ScheduledMessage[];
    _scheduledRequestSeq: number;
    _scheduledDueTimer: ReturnType<typeof setTimeout> | null;
    _windowClickHandler: ((event: MouseEvent) => void) | null;
    _windowKeydownHandler: ((event: KeyboardEvent) => void) | null;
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
      vcardPanelOpen: false,
      vcardError: "",
      vcardForm: emptyContactCard(),
      schedulePanelOpen: false,
      scheduleDateTime: defaultScheduleInputValue(),
      scheduleError: "",
      scheduleQueueError: "",
      scheduleSuccess: "",
      scheduleSubmitting: false,
      scheduledMessages: [],
      _scheduledRequestSeq: 0,
      _scheduledDueTimer: null,
      _windowClickHandler: null,
      _windowKeydownHandler: null,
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
    canScheduleCurrentConversation(): boolean {
      return this.location === "Conversation" && !this.groupUUID && Boolean(this.remoteNumber);
    },
  },
  watch: {
    draftConversationKey(newKey: string, oldKey: string) {
      if (oldKey) {
        saveDraft(this.effectiveExtensionUUID, oldKey, this.enteredText);
      }
      this.clearPendingAttachments();
      this.vcardPanelOpen = false;
      this.vcardError = "";
      this.vcardForm = emptyContactCard(this.ownNumber || "");
      this.schedulePanelOpen = false;
      this.scheduleError = "";
      this.scheduleQueueError = "";
      this.scheduleSuccess = "";
      this.scheduledMessages = [];
      this.clearScheduledDueTimer();
      this._scheduledRequestSeq++;
      this._switchingConversation = true;
      this.enteredText = newKey ? loadDraft(this.effectiveExtensionUUID, newKey) : "";
      this.$nextTick(() => {
        this._switchingConversation = false;
      });
      if (this.canScheduleCurrentConversation) {
        this.refreshScheduledMessages();
      }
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
            cpim.previewURL = attachment.previewURL || attachment.signedDownloadURL || "";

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
          cpim.previewURL = attachment.previewURL || attachment.signedDownloadURL || "";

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
        if (!target.files) {
          return;
        }
        for (const file of target.files) {
          this.attachPendingAttachment(file);
        }
      } else {
        //alert('Attachments not supported for new conversations at this time.')
      }
    },
    clearPendingAttachments() {
      for (const attachment of this.pendingAttachments) {
        if (attachment?.previewURL && typeof URL.revokeObjectURL === "function") {
          URL.revokeObjectURL(attachment.previewURL);
        }
      }
      this.pendingAttachments = [];
    },
    removeAttachment(attachment: PendingAttachment) {
      let position = this.pendingAttachments.indexOf(attachment);
      if (position >= 0) {
        this.pendingAttachments.splice(position, 1);
      }
      if (attachment?.previewURL && typeof URL.revokeObjectURL === "function") {
        URL.revokeObjectURL(attachment.previewURL);
      }
    },
    isImageFile(file: File | null | undefined): boolean {
      return Boolean(file?.type?.toLowerCase().startsWith("image/"));
    },
    isImageAttachment(attachment: PendingAttachment): boolean {
      return this.isImageFile(attachment?.file);
    },
    isVCardPending(attachment: PendingAttachment): boolean {
      return isVCardAttachment(attachment?.file?.type, attachment?.file?.name);
    },
    formatScheduledTime(isoUtc: string): string {
      return formatScheduledDisplayTime(isoUtc);
    },
    toggleSchedulePanel() {
      if (this.schedulePanelOpen) {
        this.closeSchedulePanel(false);
        return;
      }
      this.vcardPanelOpen = false;
      this.vcardError = "";
      this.scheduleError = "";
      this.scheduleSuccess = "";
      this.scheduleDateTime = defaultScheduleInputValue();
      this.schedulePanelOpen = true;
      this.refreshScheduledMessages();
    },
    closeSchedulePanel(restoreFocus = false) {
      this.schedulePanelOpen = false;
      this.scheduleError = "";
      if (restoreFocus) {
        this.$nextTick(() => {
          const btn = this.$refs.scheduleButton as HTMLButtonElement | undefined;
          if (btn && typeof btn.focus === "function") {
            btn.focus();
          }
        });
      }
    },
    applySchedulePreset(kind: "oneHour" | "tomorrowMorning") {
      this.scheduleDateTime = kind === "oneHour" ? presetInOneHour() : presetTomorrowMorning();
      this.scheduleError = "";
    },
    clearScheduledDueTimer() {
      if (this._scheduledDueTimer !== null) {
        clearTimeout(this._scheduledDueTimer);
        this._scheduledDueTimer = null;
      }
    },
    armScheduledDueTimer() {
      this.clearScheduledDueTimer();
      const pending = this.scheduledMessages.filter((m) => m.status === "pending");
      if (pending.length === 0) {
        return;
      }
      let earliestMs = Infinity;
      for (const item of pending) {
        const ms = new Date(item.scheduled_at).getTime();
        if (!Number.isNaN(ms) && ms < earliestMs) {
          earliestMs = ms;
        }
      }
      if (!Number.isFinite(earliestMs)) {
        return;
      }
      // Refresh 15s after the earliest pending item becomes due (clamped to [15s, 1h]) so sent items clear out.
      const delayMs = Math.min(3600_000, Math.max(15_000, earliestMs - Date.now() + 15_000));
      this._scheduledDueTimer = setTimeout(() => {
        this._scheduledDueTimer = null;
        this.refreshScheduledMessages();
      }, delayMs);
    },
    async refreshScheduledMessages() {
      if (!this.canScheduleCurrentConversation || !this.effectiveExtensionUUID || !this.remoteNumber) {
        this.scheduledMessages = [];
        this.clearScheduledDueTimer();
        return;
      }
      const seq = ++this._scheduledRequestSeq;
      const res = await fetchScheduledMessages(this.effectiveExtensionUUID, this.remoteNumber);
      if (seq !== this._scheduledRequestSeq) {
        return;
      }
      if (res.ok) {
        this.scheduledMessages = res.items;
        this.armScheduledDueTimer();
      }
    },
    async submitScheduledMessage() {
      if (this.scheduleSubmitting) {
        return;
      }
      this.scheduleError = "";
      this.scheduleQueueError = "";
      this.scheduleSuccess = "";
      if (!this.canScheduleCurrentConversation) {
        this.scheduleError = "Scheduled messages currently support 1-on-1 SMS conversations only.";
        return;
      }
      if (this.pendingAttachments.length > 0) {
        this.scheduleError = "Scheduled messages support text-only SMS (remove attachments to schedule).";
        return;
      }
      const body = this.enteredText.trim();
      if (!body) {
        this.scheduleError = "Type your message in the box below before scheduling.";
        return;
      }
      const parsedTime = localDateTimeToUtcIso(this.scheduleDateTime);
      if (!parsedTime.ok) {
        this.scheduleError = parsedTime.error;
        return;
      }
      const normalizedTo = normalizeOutboundNumber(this.remoteNumber);
      if (!normalizedTo) {
        this.scheduleError = "Recipient phone number is invalid.";
        return;
      }

      // Capture conversation identity BEFORE await so switching conversations mid-request
      // never clears the new conversation's text/draft or pollutes its scheduled queue (#57 MF-6).
      const targetKey = this.draftConversationKey;
      const targetExt = this.effectiveExtensionUUID;
      const targetSeq = this._scheduledRequestSeq;

      this.scheduleSubmitting = true;
      try {
        const res = await createScheduledMessage({
          extensionUUID: targetExt,
          remoteNumber: normalizedTo,
          message: body,
          scheduledAtUtc: parsedTime.utcIso,
        });
        const sameConversation =
          this.draftConversationKey === targetKey &&
          this.effectiveExtensionUUID === targetExt &&
          this._scheduledRequestSeq === targetSeq;

        if (!res.ok) {
          if (sameConversation) {
            this.scheduleError = res.error;
          }
          return;
        }
        if (targetKey) {
          clearDraft(targetExt, targetKey);
        }
        if (sameConversation) {
          this.scheduledMessages = [...this.scheduledMessages, res.item].sort((a, b) =>
            (a.scheduled_at || "").localeCompare(b.scheduled_at || "")
          );
          this.enteredText = "";
          this.schedulePanelOpen = false;
          this.scheduleSuccess = `Scheduled for ${this.formatScheduledTime(res.item.scheduled_at)}.`;
          this.armScheduledDueTimer();
        }
      } finally {
        this.scheduleSubmitting = false;
      }
    },
    async cancelScheduledItem(item: ScheduledMessage) {
      if (!item?.scheduled_message_uuid || !this.effectiveExtensionUUID) {
        return;
      }
      this.scheduleQueueError = "";
      const action = item.status === "failed" ? "dismiss" : "cancel";
      const res = await cancelScheduledMessage(this.effectiveExtensionUUID, item.scheduled_message_uuid, action);
      if (!res.ok) {
        this.scheduleQueueError = res.error;
        if (res.status === 409) {
          await this.refreshScheduledMessages();
        }
        return;
      }
      this.scheduledMessages = this.scheduledMessages.filter(
        (row) => row.scheduled_message_uuid !== item.scheduled_message_uuid
      );
      this.armScheduledDueTimer();
    },
    closeVCardPanel(restoreFocus = false) {
      this.vcardPanelOpen = false;
      this.vcardError = "";
      if (restoreFocus) {
        this.$nextTick(() => {
          const btn = this.$refs.vcardButton as HTMLButtonElement | undefined;
          if (btn && typeof btn.focus === "function") {
            btn.focus();
          }
        });
      }
    },
    toggleVCardPanel() {
      if (this.vcardPanelOpen) {
        this.closeVCardPanel(true);
        return;
      }
      this.vcardError = "";
      this.vcardForm = loadContactCard(this.effectiveExtensionUUID, this.ownNumber || "");
      this.vcardPanelOpen = true;
      this.$nextTick(() => {
        const firstInput = this.$refs.vcardFullNameInput as HTMLInputElement | undefined;
        if (firstInput && typeof firstInput.focus === "function") {
          firstInput.focus();
        }
      });
    },
    attachContactCard() {
      this.vcardError = "";
      const built = buildVCard30(this.vcardForm);
      if (built.ok === false) {
        this.vcardError = built.error;
        return;
      }
      saveContactCard(this.effectiveExtensionUUID, { ...this.vcardForm });
      // Replace any existing pending vCard so clicking Attach twice does not send duplicate cards
      const existingVCards = this.pendingAttachments.filter((a) => this.isVCardPending(a));
      for (const oldCard of existingVCards) {
        this.removeAttachment(oldCard);
      }
      const file = new File([built.vcard], built.filename, { type: "text/vcard" });
      this.attachPendingAttachment(file);
      this.closeVCardPanel(true);
    },
    async uploadAttachment(attachment: PendingAttachment): Promise<void> {
      if (!this.verifyValidLocation()) {
        return;
      }
      try {
        const uploadContentType = isVCardAttachment(attachment.file.type, attachment.file.name)
          ? "text/vcard; charset=utf-8"
          : (attachment.file.type || undefined);
        const payload: Record<string, string> = { filename: attachment.file.name };
        if (uploadContentType) {
          payload.content_type = uploadContentType;
        }
        const initResp = await fetch("upload.php", {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify(payload),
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

        const putHeaders: Record<string, string> = {};
        if (typeof uploadTarget.content_type === "string" && uploadTarget.content_type) {
          putHeaders["Content-Type"] = uploadTarget.content_type;
        }
        const putResp = await fetch(uploadTarget.upload_url, {
          method: "PUT",
          headers: Object.keys(putHeaders).length > 0 ? putHeaders : undefined,
          body: await attachment.file.arrayBuffer(),
        });
        if (!putResp.ok) {
          console.log("[Sendbox.uploadAttachment] PUT upload failed:", putResp.status);
          attachment.uploadedURL = "";
          return;
        }

        attachment.uploadedURL = uploadTarget.download_url;
        attachment.signedDownloadURL = typeof uploadTarget.signed_download_url === "string"
          ? uploadTarget.signed_download_url
          : "";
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
        const previewURL =
          this.isImageFile(file) && typeof URL.createObjectURL === "function"
            ? URL.createObjectURL(file)
            : "";
        const a: PendingAttachment = {
          file: file,
          previewURL: previewURL,
          signedDownloadURL: "",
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

    this._windowKeydownHandler = (event: KeyboardEvent) => {
      if (event.key === "Escape") {
        if (this.vcardPanelOpen) {
          this.closeVCardPanel(true);
        } else if (this.schedulePanelOpen) {
          this.closeSchedulePanel(true);
        }
      }
    };
    window.addEventListener("keydown", this._windowKeydownHandler);
    if (this.canScheduleCurrentConversation) {
      this.refreshScheduledMessages();
    }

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
      this.templates = list.filter(
        (tpl) => isTemplateEnabled(tpl) && !isKeywordAutoResponseType(tpl?.template_type)
      );
      this.templatesLoading = false;
      this.templatesError = "";
    };
    const onTemplatesFailed = (err: { message?: string }) => {
      this.templatesLoading = false;
      this.templatesError = err?.message || "Failed to load quick responses.";
    };
    const onThreadMutated = (payload: { key?: string; action?: string }) => {
      if (payload?.action === "delete" && payload.key && payload.key === this.draftConversationKey) {
        this.clearPendingAttachments();
        this.vcardPanelOpen = false;
        this.vcardError = "";
        this.schedulePanelOpen = false;
        this.scheduleError = "";
        this.scheduleSuccess = "";
        this.scheduledMessages = [];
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
    this.clearPendingAttachments();
    this.clearScheduledDueTimer();
    this._scheduledRequestSeq++;
    if (this.draftConversationKey) {
      saveDraft(this.effectiveExtensionUUID, this.draftConversationKey, this.enteredText);
    }
    if (this._windowClickHandler) {
      window.removeEventListener("click", this._windowClickHandler);
      this._windowClickHandler = null;
    }
    if (this._windowKeydownHandler) {
      window.removeEventListener("keydown", this._windowKeydownHandler);
      this._windowKeydownHandler = null;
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
    <div
      v-if="vcardPanelOpen"
      class="vcard-panel"
      role="dialog"
      aria-label="Share contact card (vCard)"
      @keydown.esc.stop="closeVCardPanel(true)"
    >
      <div class="vcard-panel-header">
        <strong><span class="fas fa-address-card fa-fw" aria-hidden="true"></span> Share Contact Card (.vcf)</strong>
        <button
          type="button"
          class="vcard-panel-close"
          aria-label="Close contact card form"
          @click="closeVCardPanel(true)"
        >
          &times;
        </button>
      </div>
      <div v-if="vcardError" class="vcard-panel-error" role="alert">{{ vcardError }}</div>
      <form @submit.prevent="attachContactCard" novalidate>
        <div class="vcard-panel-grid">
          <input ref="vcardFullNameInput" v-model="vcardForm.fullName" type="text" autocomplete="name" class="form-control form-control-sm" placeholder="Full name (or company below)" aria-label="Full name" maxlength="120" />
          <input v-model="vcardForm.organization" type="text" autocomplete="organization" class="form-control form-control-sm" placeholder="Company / Organization" aria-label="Company or Organization" maxlength="120" />
          <input v-model="vcardForm.title" type="text" autocomplete="organization-title" class="form-control form-control-sm" placeholder="Job title" aria-label="Job title" maxlength="100" />
          <input v-model="vcardForm.phone" type="tel" autocomplete="tel" class="form-control form-control-sm" placeholder="Phone number" aria-label="Phone number" maxlength="40" />
          <input v-model="vcardForm.email" type="email" autocomplete="email" class="form-control form-control-sm" placeholder="Email address" aria-label="Email address" maxlength="160" />
          <input v-model="vcardForm.website" type="text" autocomplete="url" class="form-control form-control-sm" placeholder="Website (https://...)" aria-label="Website" maxlength="200" />
          <input v-model="vcardForm.address" type="text" autocomplete="street-address" class="form-control form-control-sm vcard-panel-wide" placeholder="Street address" aria-label="Street address" maxlength="200" />
          <input v-model="vcardForm.note" type="text" class="form-control form-control-sm vcard-panel-wide" placeholder="Note (optional)" aria-label="Note" maxlength="250" />
        </div>
        <div class="vcard-panel-actions">
          <button type="button" class="btn btn-sm btn-secondary" @click="closeVCardPanel(true)">Cancel</button>
          <button type="submit" class="btn btn-sm btn-primary">
            Attach Contact Card (.vcf)
          </button>
        </div>
      </form>
    </div>
    <div v-if="schedulePanelOpen" class="vcard-panel schedule-panel" role="region" aria-label="Schedule message">
      <div class="vcard-panel-header">
        <strong>Schedule Message (1-on-1 SMS, local time)</strong>
        <button type="button" class="vcard-panel-close" aria-label="Close schedule panel" @click="closeSchedulePanel(true)">&times;</button>
      </div>
      <div v-if="scheduleError" class="vcard-panel-error" role="alert">{{ scheduleError }}</div>
      <form @submit.prevent="submitScheduledMessage">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
          <label for="schedule-datetime" class="mb-0 small fw-semibold">Send at (your local time):</label>
          <input
            id="schedule-datetime"
            v-model="scheduleDateTime"
            type="datetime-local"
            class="form-control form-control-sm"
            style="max-width: 220px;"
            required
          />
          <button type="button" class="btn btn-sm btn-outline-secondary" @click="applySchedulePreset('oneHour')">In 1 hour</button>
          <button type="button" class="btn btn-sm btn-outline-secondary" @click="applySchedulePreset('tomorrowMorning')">Tomorrow 9 AM</button>
        </div>
        <small class="text-muted d-block mb-2">Text-only 1-on-1 SMS. Type your message in the box below, then click Schedule Send.</small>
        <div class="vcard-panel-actions">
          <button type="button" class="btn btn-sm btn-secondary" @click="closeSchedulePanel(true)">Cancel</button>
          <button type="submit" class="btn btn-sm btn-primary" :disabled="scheduleSubmitting">
            {{ scheduleSubmitting ? 'Scheduling...' : 'Schedule Send' }}
          </button>
        </div>
      </form>
    </div>
    <div v-if="scheduleSuccess" class="alert alert-success py-1 px-2 mb-1 small d-flex justify-content-between align-items-center" role="status">
      <span>{{ scheduleSuccess }}</span>
      <button type="button" class="btn-close btn-sm" aria-label="Dismiss notice" @click="scheduleSuccess = ''"></button>
    </div>
    <div v-if="scheduleQueueError" class="alert alert-danger py-1 px-2 mb-1 small d-flex justify-content-between align-items-center" role="alert">
      <span>{{ scheduleQueueError }}</span>
      <button type="button" class="btn-close btn-sm" aria-label="Dismiss error" @click="scheduleQueueError = ''"></button>
    </div>
    <div v-if="canScheduleCurrentConversation && scheduledMessages.length > 0" class="scheduled-queue-bar mb-1" role="region" aria-label="Scheduled messages">
      <div
        v-for="item in scheduledMessages"
        :key="item.scheduled_message_uuid"
        class="scheduled-queue-item d-flex align-items-center justify-content-between gap-2 px-2 py-1 mb-1 rounded"
        :class="{ 'border-danger bg-danger-subtle text-danger-emphasis': item.status === 'failed' }"
      >
        <div class="text-truncate small">
          <span
            :class="item.status === 'failed' ? 'fas fa-exclamation-triangle fa-fw text-danger me-1' : 'fas fa-clock fa-fw text-primary me-1'"
            aria-hidden="true"
          ></span>
          <strong v-if="item.status === 'failed'">Failed ({{ formatScheduledTime(item.scheduled_at) }}):</strong>
          <strong v-else>{{ formatScheduledTime(item.scheduled_at) }}:</strong>
          {{ item.message }}
          <span v-if="item.status === 'failed' && item.error_message" class="ms-1">({{ item.error_message }})</span>
        </div>
        <button
          type="button"
          class="btn btn-sm btn-outline-danger py-0 px-2"
          :aria-label="(item.status === 'failed' ? 'Dismiss failed scheduled message for ' : 'Cancel scheduled message for ') + formatScheduledTime(item.scheduled_at)"
          @click="cancelScheduledItem(item)"
        >
          {{ item.status === 'failed' ? 'Dismiss' : 'Cancel' }}
        </button>
      </div>
    </div>
    <div class="attachment-previews">
      <div
        class="attachment-preview-wrapper"
        v-for="attachment,key in pendingAttachments"
        :key="key"
      >
        <img
          v-if="attachment.previewURL && isImageAttachment(attachment)"
          :src="attachment.previewURL"
          class="attachment-preview-img"
        />
        <div v-else class="attachment-file-chip" :title="attachment.file?.name">
          <span
            :class="isVCardPending(attachment) ? 'fas fa-address-card fa-fw' : 'fas fa-file fa-fw'"
            aria-hidden="true"
          ></span>
          <span class="attachment-file-name">{{ attachment.file?.name || 'Attachment' }}</span>
        </div>
        <button
          type="button"
          class="remove-attachment-btn"
          aria-label="Remove attachment"
          @click="removeAttachment(attachment)"
        >
          <span class="fas fa-trash fa-fw" aria-hidden="true"></span>
        </button>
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
          title="Attach file"
        >
          <span
            class="fas fa-paperclip fa-fw"
          ></span>
        </label>
        <button
          v-if="location === 'Conversation' || location === 'New-Message'"
          ref="vcardButton"
          type="button"
          class="btn btn-vcard"
          :aria-expanded="vcardPanelOpen ? 'true' : 'false'"
          aria-label="Attach my contact card (vCard)"
          title="Attach my contact card (vCard)"
          @click="toggleVCardPanel"
        >
          <span class="fas fa-address-card fa-fw" aria-hidden="true"></span>
        </button>
        <input
          v-if="location === 'Conversation' || location === 'New-Message'"
          type="file"
          id="attachment-upload"
          style="display: none"
          v-on:change="onAttach"
          multiple
        />
        <button
          v-if="canScheduleCurrentConversation"
          ref="scheduleButton"
          type="button"
          class="btn btn-schedule"
          :aria-expanded="schedulePanelOpen ? 'true' : 'false'"
          aria-label="Schedule message"
          title="Schedule message"
          @click="toggleSchedulePanel"
        >
          <span class="fas fa-clock fa-fw" aria-hidden="true"></span>
        </button>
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
  top: 0.65em;
  right: 0.65em;
  border: none;
  background: rgba(0, 0, 0, 0.45);
  color: #fff;
  border-radius: 0.25rem;
  padding: 0.2rem 0.35rem;
  cursor: pointer;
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

.vcard-panel {
  border: 1px solid #c9d9e8;
  border-radius: 0.4rem;
  background-color: #f8fbff;
  padding: 0.6rem 0.75rem;
  margin-bottom: 0.45rem;
  max-height: 55vh;
  overflow-y: auto;
}

.vcard-panel-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 0.45rem;
  font-size: 0.9rem;
  color: #1f5c8f;
}

.vcard-panel-close {
  border: none;
  background: transparent;
  font-size: 1.2rem;
  line-height: 1;
  color: #555;
  cursor: pointer;
}

.vcard-panel-error {
  margin-bottom: 0.4rem;
  padding: 0.3rem 0.5rem;
  border-radius: 0.25rem;
  background-color: #fde8e8;
  color: #8b1e1e;
  font-size: 0.82rem;
}

.vcard-panel-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0.4rem;
}

.vcard-panel-wide {
  grid-column: 1 / -1;
}

.vcard-panel-actions {
  display: flex;
  justify-content: flex-end;
  gap: 0.4rem;
  margin-top: 0.5rem;
}

.attachment-file-chip {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 0.3rem;
  width: 100%;
  height: 100%;
  padding: 0.5rem;
  background-color: #eef5fc;
  border: 1px solid #c9d9e8;
  border-radius: 0.4rem;
  color: #1f5c8f;
  font-size: 0.8rem;
  text-align: center;
  text-shadow: none;
}

.attachment-file-name {
  max-width: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.scheduled-queue-item {
  background-color: #eef5fc;
  border: 1px solid #c9d9e8;
}

@media (max-width: 480px) {
  .vcard-panel-grid {
    grid-template-columns: 1fr;
  }
}
</style>