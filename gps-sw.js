// gps-sw.js
// Service worker for the GPS Log state notification (modules/GPS/index.php). It does nothing else: it caches nothing
// and does not touch any request. The page shows and replaces the notification through the registration; this file
// only has to exist so Android lets a notification be shown, and to open the GPS Log when the notification is tapped.
self.addEventListener('install', function () {
    self.skipWaiting();
});

self.addEventListener('activate', function (event) {
    event.waitUntil(self.clients.claim());
});

self.addEventListener('notificationclick', function (event) {
    event.notification.close();
    var url = (event.notification.data && event.notification.data.url) || '/';
    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (list) {
            for (var i = 0; i < list.length; i++) {
                if (list[i].url === url && 'focus' in list[i]) {
                    return list[i].focus();
                }
            }
            return self.clients.openWindow(url);
        })
    );
});
