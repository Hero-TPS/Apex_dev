// assets/js/trip-map.js
// Shared trip map: lettered pins (A = start, green; last = end, red; stops blue) joined by the driving route.
// The route of each leg arrives from the server as a Google encoded polyline (requestRoutePolyline() in
// includes/helpers.php), so the map always shows the same route the km were measured on.
// Needs assets/js/address-check.js first: it loads the Google Maps script (AtAddress.init / whenReady).
// Used by: modules/DistanceCalculator/index.php, modules/Bookings/view.php
//
//   var map = AtTripMap.create(element, { onLegClick: function (index) { ... } });
//   map.setLegs([encodedPolylineOrNull, ...]);   // leg i runs from pin i to pin i + 1
//   map.setLegs([there], { back: encoded });     // round trip: the way back as a lighter line, no extra pin
//   map.highlight(index);                        // -1 shows the whole route again
(function (window, $) {
    'use strict';

    var COLOURS = { start: '#27ae60', stop: '#3498db', end: '#c0392b', route: '#3498db', highlight: '#f39c12', back: '#8e44ad' };

    function letter(i) {
        return i < 26 ? String.fromCharCode(65 + i) : String(i + 1);
    }

    function pinColour(i, count) {
        if (i === 0) { return COLOURS.start; }
        return i === count - 1 ? COLOURS.end : COLOURS.stop;
    }

    function create(el, opts) {
        opts = opts || {};
        var $el = $(el);
        var map = null;
        var lines = [];
        var markers = [];
        var backLine = null;
        var paths = [];
        var current = -1;
        var pending = null;

        function ensureMap() {
            if (!map) {
                map = new google.maps.Map(el, {
                    mapTypeControl: false,
                    streetViewControl: false,
                    gestureHandling: 'cooperative',
                    clickableIcons: false
                });
            }
        }

        function clear() {
            lines.forEach(function (l) { l.setMap(null); });
            markers.forEach(function (m) { m.setMap(null); });
            if (backLine) { backLine.setMap(null); backLine = null; }
            lines = [];
            markers = [];
        }

        function fit(list) {
            var bounds = new google.maps.LatLngBounds();
            var any = false;
            list.forEach(function (path) {
                (path || []).forEach(function (pt) { bounds.extend(pt); any = true; });
            });
            if (any) { map.fitBounds(bounds, 30); }
        }

        function draw(encoded, back) {
            var decode = google.maps.geometry.encoding.decodePath;
            paths = encoded.map(function (e) {
                try { return e ? decode(e) : null; } catch (err) { return null; }
            });
            if (!paths.some(function (p) { return p && p.length; })) {
                clear();
                $el.prop('hidden', true);
                return;
            }
            $el.prop('hidden', false);
            ensureMap();
            clear();

            paths.forEach(function (path, i) {
                if (!path || !path.length) { lines.push({ setMap: function () {}, setOptions: function () {} }); return; }
                var line = new google.maps.Polyline({
                    path: path, map: map, strokeColor: COLOURS.route, strokeOpacity: 0.9, strokeWeight: 5, zIndex: 1
                });
                line.addListener('click', function () {
                    highlight(current === i ? -1 : i);
                    if (opts.onLegClick) { opts.onLegClick(current); }
                });
                lines.push(line);
            });

            // The way back of a round trip: lighter, under the outward route, not tappable
            if (back) {
                try {
                    backLine = new google.maps.Polyline({
                        path: decode(back), map: map, strokeColor: COLOURS.back, strokeOpacity: 0.55, strokeWeight: 5, zIndex: 0,
                        clickable: false
                    });
                } catch (err) { backLine = null; }
            }

            // A pin where each leg starts, and at the end of the last leg. A pin next to a leg Google could not
            // route is taken from the neighbouring leg, or left out.
            var count = paths.length + 1;
            for (var i = 0; i < count; i++) {
                var after = paths[i], before = paths[i - 1];
                var pos = (after && after.length) ? after[0] : ((before && before.length) ? before[before.length - 1] : null);
                if (!pos) { continue; }
                markers.push(new google.maps.Marker({
                    position: pos,
                    map: map,
                    zIndex: 10 + i,
                    label: { text: letter(i), color: '#fff', fontWeight: '700', fontSize: '12px' },
                    icon: {
                        path: google.maps.SymbolPath.CIRCLE, scale: 11,
                        fillColor: pinColour(i, count), fillOpacity: 1, strokeColor: '#fff', strokeWeight: 2
                    }
                }));
            }
            current = -1;
            fit(paths);
        }

        function highlight(i) {
            current = (i >= 0 && i < lines.length) ? i : -1;
            lines.forEach(function (line, n) {
                line.setOptions({
                    strokeColor: n === current ? COLOURS.highlight : COLOURS.route,
                    strokeWeight: n === current ? 7 : 5,
                    zIndex: n === current ? 5 : 1
                });
            });
            if (map) { fit(current >= 0 ? [paths[current]] : paths); }
        }

        return {
            setLegs: function (encoded, extra) {
                pending = { legs: encoded || [], back: (extra && extra.back) || null };
                if (!window.AtAddress || !AtAddress.mapsAvailable()) { $el.prop('hidden', true); return; }
                AtAddress.whenReady(function () {
                    if (pending) { var e = pending; pending = null; draw(e.legs, e.back); }
                });
            },
            highlight: function (i) {
                if (window.google && google.maps && map) { highlight(i); }
            }
        };
    }

    window.AtTripMap = { create: create, letter: letter, colour: pinColour, colours: COLOURS };
})(window, jQuery);
