// gps-sw.js
// Service worker for the GPS Log state notification (modules/GPS/index.php). It does nothing else: it caches nothing
// and does not touch any request. The page shows and replaces the notification through the registration; this file
// only has to exist so Android lets a notification be shown, and to open the GPS Log when the notification is tapped
// (the notification is shown again at once, so it stays).
self.addEventListener('install', function () {
    self.skipWaiting();
});

self.addEventListener('activate', function (event) {
    event.waitUntil(self.clients.claim());
});

self.addEventListener('notificationclick', function (event) {
    var notification = event.notification;
    var url = (notification.data && notification.data.url) || '/';
    // Android removes a notification when it is tapped. The state notice has to stay, so the same one is shown again
    // (same tag, so it replaces nothing and does not stack) while the GPS Log is opened.
    var again = {
        body: notification.body, tag: notification.tag, icon: notification.icon, badge: notification.badge,
        data: notification.data, silent: true, requireInteraction: true, renotify: false
    };
    notification.close();
    event.waitUntil(Promise.all([
        self.registration.showNotification(notification.title, again),
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (list) {
            for (var i = 0; i < list.length; i++) {
                if (list[i].url === url && 'focus' in list[i]) {
                    return list[i].focus();
                }
            }
            return self.clients.openWindow(url);
        })
    ]));
});
