/**
 * webtexting.js: mostly used for subscribing to webpush notifications
 */

// update displayed relative time in legacy class='timestamp' elements every 5 seconds
// (skip Vue-managed preview timestamps which update reactively via state.nowTick)
function updateTimestamps() {
    if (typeof moment === 'undefined') {
        return;
    }
    document.querySelectorAll('.timestamp').forEach((e) => {
        if (e.closest('.thread-preview-container')) {
            return;
        }
        const raw = e.dataset.timestamp;
        if (!raw) {
            return;
        }
        const m = moment.utc(raw);
        if (!m.isValid()) {
            return;
        }
        const diffSec = Math.floor((Date.now() - m.valueOf()) / 1000);
        e.textContent = diffSec < 60 ? 'now' : m.fromNow();
    });
}
$(document).ready(() => {
    updateTimestamps();
    setInterval(updateTimestamps, 5000);
});

// callback before submitting the new thread dialog, removes any non-numeric characters from the phone number input box
function clean_number() {
    document.querySelector("#new-thread-number").value = document.querySelector("#new-thread-number").value.replace(/[^\d+]/g, "");
}


function urlB64ToUint8Array(base64String) {
    const padding = '='.repeat((4 - base64String.length % 4) % 4);
    const base64 = (base64String + padding)
        .replace(/\-/g, '+')
        .replace(/_/g, '/');

    const rawData = window.atob(base64);
    const outputArray = new Uint8Array(rawData.length);

    for (let i = 0; i < rawData.length; ++i) {
        outputArray[i] = rawData.charCodeAt(i);
    }
    return outputArray;
}

function isIosDevice() {
    const ua = navigator.userAgent || '';
    return (
        /iPhone|iPad|iPod/i.test(ua) ||
        (/Macintosh/i.test(ua) && typeof navigator.maxTouchPoints === 'number' && navigator.maxTouchPoints > 1)
    );
}

function isStandalonePwa() {
    return (
        Boolean(window.navigator.standalone) ||
        Boolean(window.matchMedia && window.matchMedia('(display-mode: standalone)').matches)
    );
}

function needsIosHomeScreenForPush() {
    return isIosDevice() && !isStandalonePwa();
}

async function toggleNotifications() {
    console.log("toggling notifications for ", window.notification_data);

    // On iOS/iPadOS browsers outside Home Screen PWA mode, Web Push requires Add to Home Screen (#74)
    if (needsIosHomeScreenForPush()) {
        if (typeof modal_open === 'function' && document.getElementById('modal-ios-notifications')) {
            modal_open('modal-ios-notifications');
        } else if (confirm('To enable notifications on iOS, you will need to open WebTexting as a Home Screen app. Open the setup guide now?')) {
            window.open('https://acceleratenetworks.com/Phones/WebTexting#addhomescreen', '_blank', 'noopener,noreferrer');
        }
        return;
    }

    if (isIosDevice() && isStandalonePwa() && !('PushManager' in window)) {
        alert('Push notifications require iOS 16.4 or later. Please update iOS to enable notifications.');
        return;
    }

    if (!navigator.serviceWorker || !('PushManager' in window)) {
        alert('Push notifications are not supported in this browser.');
        return;
    }

    const registration = await navigator.serviceWorker.ready;
    var subscription = await registration.pushManager.getSubscription();
    if (!subscription) {
        const vapidKeyResponse = await fetch('notifications.php').then(r => r.json());
        const convertedVapidKey = urlB64ToUint8Array(vapidKeyResponse.vapid_key);

        // this displays the notification permission prompt to the user
        try {
            subscription = await registration.pushManager.subscribe({ applicationServerKey: convertedVapidKey,userVisibleOnly: true });
        } catch (e) {
            console.log("error subscribing: ", e);
            //document.querySelector('#notification-btn').style.display = 'none';
            return;
        }
    }

    const currentState = document.querySelector('#notification-btn').dataset.state;
    const toggleResponse = await fetch('notifications.php', {
        method: "POST",
        body: JSON.stringify({
            endpoint: subscription.toJSON(),
            //if either is "on" state is true we need to turn off notifications
            state: (currentState == "on" || currentState == "all") ? "off" : "on",
            extension_uuid: window.notification_data.extension_uuid,
            // remote_identifier: window.notification_data.remote_identifier,
        }),
    }).then((r) => r.json());
    setNotificationButtonState(toggleResponse);
}

function setNotificationButtonState(notificationState) {
    if (!notificationState || !notificationState.state) {
        return;
    }
    console.log("notificationState:", notificationState.state);
    window.__webtextingNotificationState = notificationState;

    const btn = document.querySelector('#notification-btn');
    if(!btn) {
        return;
    }
    btn.style.display = 'inline-block';
    btn.dataset.state = notificationState.state;

    switch(notificationState.state) {
        case "all":
            if(window.notification_data && window.notification_data.remote_identifier) {
                btn.classList.add("fa-bell");
                btn.classList.remove("fa-bell-slash");
                return;
            }
            // note no "break", execution continues to "on" case
        case "on":
            btn.classList.add("fa-bell");
            btn.classList.remove("fa-bell-slash");
            break;
        case "off":
            btn.classList.add("fa-bell-slash");
            btn.classList.remove("fa-bell");
            break;
    }
    
    const label = btn.querySelector('.button-label');
    if(label) {
        label.textContent = notificationState.state;
    }
}

async function refreshNotificationButtonState() {
    if (!window.notification_data || !navigator.serviceWorker || !('PushManager' in window)) {
        return;
    }
    const registration = await navigator.serviceWorker.register('webtexting-worker.js');
    const state = await registration.pushManager.permissionState({userVisibleOnly:true});
    console.log("push notification permission state:", state);
    if (state == "denied") {
        console.log("Push notification permissions denied. Please contact support@accleratenetworks.com.");
        return;
    }

    var subscription = await registration.pushManager.getSubscription();
    console.log("permissionState = " , subscription);
    var buttonState = {state: "off"};
    if (subscription) {
        console.log(subscription.toJSON());
        buttonState = await fetch('notifications.php', {
            method: "POST",
            body: JSON.stringify({
                endpoint: subscription.toJSON(),
                extension_uuid: window.notification_data.extension_uuid,
            }),
        }).then((r) => r.json());
    }
    setNotificationButtonState(buttonState);
}

// Called by ThreadList.vue on mount so navigating MenuList -> ThreadList restores the bell icon (#71)
window.syncNotificationButtonState = function syncNotificationButtonState() {
    if (window.__webtextingNotificationState) {
        setNotificationButtonState(window.__webtextingNotificationState);
        return;
    }
    refreshNotificationButtonState().catch((e) => {
        console.log("error syncing notification button state:", e);
    });
};

if (window.notification_data) {
    refreshNotificationButtonState().catch((e) => {
        console.log("error initializing notifications:", e);
    });
}
