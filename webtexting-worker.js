const channel = new BroadcastChannel('message-pushes');

function notificationTagForPayload(payload) {
  const ext = payload && payload.extension_uuid ? payload.extension_uuid + '-' : '';
  if (payload && payload.group_uuid) {
    return 'webtexting-group-' + ext + payload.group_uuid;
  }
  if (payload && payload.from) {
    return 'webtexting-thread-' + ext + payload.from;
  }
  return 'webtexting-general';
}

function conversationUrlForPayload(origin, payload) {
  const ext = payload && payload.extension_uuid;
  if (payload && payload.group_uuid && ext) {
    return origin + '/app/webtexting/threadlist.php?extension_uuid=' + encodeURIComponent(ext) + '&group=' + encodeURIComponent(payload.group_uuid);
  }
  if (payload && payload.from && ext) {
    return origin + '/app/webtexting/threadlist.php?extension_uuid=' + encodeURIComponent(ext) + '&number=' + encodeURIComponent(payload.from);
  }
  if (ext) {
    return origin + '/app/webtexting/threadlist.php?extension_uuid=' + encodeURIComponent(ext);
  }
  return origin + '/app/webtexting/index.php';
}

function findMatchingClient(clientList, payload) {
  if (!payload) {
    return null;
  }
  return clientList.find(function (client) {
    try {
      const u = new URL(client.url);
      const extMatch = !payload.extension_uuid || u.searchParams.get('extension_uuid') === payload.extension_uuid;
      if (payload.group_uuid) {
        return extMatch && u.searchParams.get('group') === payload.group_uuid;
      }
      return extMatch && u.searchParams.get('number') === payload.from;
    } catch (e) {
      return false;
    }
  }) || null;
}

function parsePushPayload(eventData) {
  if (!eventData) {
    return {};
  }
  try {
    return eventData.json() || {};
  } catch (e) {
    try {
      return { body: eventData.text() || '' };
    } catch (e2) {
      return {};
    }
  }
}

self.addEventListener('install', function (event) {
  event.waitUntil(self.skipWaiting());
});

self.addEventListener('activate', function (event) {
  event.waitUntil(self.clients.claim());
});

// Register event listener for the 'push' event.
// Always call showNotification() so iOS Safari / Chrome userVisibleOnly push subscriptions are never revoked.
self.addEventListener('push', function (event) {
  event.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (clientList) {
      const payload = parsePushPayload(event.data);
      channel.postMessage(payload);

      const tab = findMatchingClient(clientList, payload);
      const isFocused = Boolean(tab && tab.focused);
      return self.registration.showNotification(payload.display_name || payload.from || 'New Message', {
        body: payload.body || '',
        tag: notificationTagForPayload(payload),
        renotify: !isFocused,
        silent: isFocused,
        data: payload,
      });
    })
  );
});

self.addEventListener('notificationclick', function (event) {
  const payload = (event.notification && event.notification.data) || {};
  event.notification.close();
  event.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (clientList) {
      const tab = findMatchingClient(clientList, payload);
      if (tab && typeof tab.focus === 'function') {
        return tab.focus().catch(function () { return null; });
      }
      const targetUrl = conversationUrlForPayload(self.origin, payload);
      return self.clients.openWindow(targetUrl)
        .then(function (windowClient) {
          return windowClient && typeof windowClient.focus === 'function'
            ? windowClient.focus().catch(function () { return null; })
            : null;
        });
    })
  );
});
