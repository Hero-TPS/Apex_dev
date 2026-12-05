// assets/js/trip-map.js
// Shared trip map: lettered pins (A = start, green; last = end, red; stops blue) joined by the driving route.
// The route of each leg arrives from the server as a Google encoded polyline (requestRoutePolyline() in
// includes/helpers.php), so the map always shows the same route the km were measured on.
// Needs assets/js/address-check.js first: it loads the Google Maps script (AtAddress.init / whenReady).
// Used by: modules/DistanceCalculator/index.php, modules/Bookings/view.php, modules/GPS/report.php
//
//   var map = AtTripMap.create(element, { onLegClick: function (index) { ... } });
//   map.setLegs([encodedPolylineOrNull, ...]);   // leg i runs from pin i to pin i + 1
//   map.setLegs([there], { back: encoded });     // round trip: the way back as a lighter line, no extra pin
//
// AtTripMap.track(element, data) draws a driven GPS track instead (modules/GPS/report.php): coloured
// stretches, a dot at every button press and a pause marker at every stop (gpsReportSessionMap()).
//   map.highlight(index);                        // -1 shows the whole route again
(function (window, $) {
    'use strict';

    // Site colours: Apex blue (dark for a trip, light for going to a pickup or a way back), Uber red,
    // between jobs orange. Green is kept free for itineraries, except on the letter pins. Booking and calculator
    // maps are always Apex trips, so their route is Apex blue. Letter pins: A green, stops blue, last red.
    var APEX = '#1f4e9c', APEX_LIGHT = '#7fb0ea', UBER = '#c0392b', UBER_LIGHT = '#f1948a', BETWEEN = '#f39c12';
    var COLOURS = { start: '#27ae60', stop: '#3498db', end: '#c0392b', route: APEX, highlight: BETWEEN, back: APEX_LIGHT };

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
                        path: decode(back), map: map, strokeColor: COLOURS.back, strokeOpacity: 0.9, strokeWeight: 5, zIndex: 0,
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

    // GPS track colours, the same as the row edges of the GPS Report (gps.css)
    var TRACK = {
        uber_to_pickup: { color: UBER_LIGHT, opacity: 0.95 },
        uber_trip:      { color: UBER, opacity: 0.95 },
        apex_to_pickup: { color: APEX_LIGHT, opacity: 0.95 },
        apex_trip:      { color: APEX, opacity: 0.95 },
        between:        { color: BETWEEN, opacity: 0.9 }
    };

    // Draw a driven track: data = { lines: [{kind, label, from, points: [[lat, lng], ...]}],
    // presses: [{lat, lng, label, time}], stops: [{lat, lng, from, to, minutes}] }. Tapping a dot shows what it is.
    function track(el, data) {
        if (!window.AtAddress || !AtAddress.mapsAvailable()) { $(el).prop('hidden', true); return; }
        AtAddress.whenReady(function () {
            $(el).prop('hidden', false);
            var map = new google.maps.Map(el, {
                mapTypeControl: false, streetViewControl: false, gestureHandling: 'cooperative', clickableIcons: false
            });
            var info = new google.maps.InfoWindow();
            var bounds = new google.maps.LatLngBounds();
            var any = false;
            function ll(p) { return { lat: p[0], lng: p[1] }; }
            function tell(marker, text) {
                marker.addListener('click', function () {
                    info.setContent($('<div>').text(text).html());
                    info.open({ map: map, anchor: marker });
                });
            }

            (data.lines || []).forEach(function (line) {
                var style = TRACK[line.kind] || TRACK.between;
                var path = line.points.map(ll);
                path.forEach(function (p) { bounds.extend(p); any = true; });
                var poly = new google.maps.Polyline({
                    path: path, map: map, strokeColor: style.color, strokeOpacity: style.opacity, strokeWeight: 5
                });
                poly.addListener('click', function (e) {
                    info.setContent($('<div>').text(line.from + ' ' + line.label).html());
                    info.setPosition(e.latLng);
                    info.open({ map: map });
                });
            });

            (data.stops || []).forEach(function (stop) {
                var m = new google.maps.Marker({
                    position: { lat: stop.lat, lng: stop.lng }, map: map, zIndex: 5,
                    label: { text: '⏸', fontSize: '11px' },
                    icon: { path: google.maps.SymbolPath.CIRCLE, scale: 9, fillColor: '#fff', fillOpacity: 1, strokeColor: '#7f8c8d', strokeWeight: 2 }
                });
                tell(m, 'Stood still ' + stop.from + ' to ' + stop.to + ' (' + stop.minutes + ' min)');
                bounds.extend(m.getPosition()); any = true;
            });

            (data.presses || []).forEach(function (press) {
                var colour = /uber/.test(press.type) ? TRACK.uber_trip.color : (/apex/.test(press.type) ? TRACK.apex_trip.color : '#2c3e50');
                var m = new google.maps.Marker({
                    position: { lat: press.lat, lng: press.lng }, map: map, zIndex: 10,
                    icon: { path: google.maps.SymbolPath.CIRCLE, scale: 7, fillColor: colour, fillOpacity: 1, strokeColor: '#fff', strokeWeight: 2 }
                });
                tell(m, press.time + ' ' + press.label);
                bounds.extend(m.getPosition()); any = true;
            });

            if (any) { map.fitBounds(bounds, 30); } else { $(el).prop('hidden', true); }
        });
    }

    window.AtTripMap = { create: create, track: track, letter: letter, colour: pinColour, colours: COLOURS };
})(window, jQuery);
