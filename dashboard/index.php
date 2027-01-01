<?php
// dashboard/index.php
// One day at a glance, today by default, with Next / Prev like the Bookings index (?date= keeps the day in the address).
// Today: GPS state (only while logging), the day's trips (a tap shows the income), the current or next trip with Mark as done, all of its trips.
// Other days: totals and a short list of trips; tomorrow's also have Confirm (bookings) and Remind / Convert (prebookings).
// Every item links to the page it comes from (edit links carry ?return= to come back here). The pages themselves are
// reached from the breadcrumb Home menu and the floating bar's Menu (includes/nav.php), so this page has no menu of its own.
// Data: Bookings API (show=day, tomorrows_bookings), Prebookings API (show=day), GPS state below.
require_once __DIR__ . '/../config.php';
require_once ROOT_DIR . '/includes/auth.php';
require_once ROOT_DIR . '/includes/helpers.php';
require_once ROOT_DIR . '/includes/migrations.php';
$page_title = 'Dashboard';
$full_header = true; // the large header, on this page only
$show_breadcrumb = true;
$hide_gps_banner = true; // the GPS strip below replaces the "Logging today" banner here
$breadcrumb = buildBreadcrumb([
    ['label' => 'Dashboard'],
]);
$pendingUpdates = countPendingMigrations($pdo);
cleanOldLogs($pdo);

// GPS state for the strip: same rules as the GPS Log page (gpsSessionJobs()), without its upload scan.
// Null (no strip) when GPS is not logging, or when the GPS tables are not there yet.
$gps = null;
if (is_file(ROOT_DIR . '/includes/gps_session.php')) {
    require_once ROOT_DIR . '/includes/gps_session.php';
    try {
        $session = gpsSessionOpen($pdo);
        if ($session !== null) {
            $rows = gpsSessionEvents($pdo, (int) $session['id']);
            $jobs = gpsSessionJobs($rows);
            $running = $jobs['running'];
            $sinceAt = $rows ? end($rows)['occurred_at'] : $session['started_at'];
            $gps = ['since' => date('H:i', strtotime($sinceAt)), 'paused' => count($jobs['paused'])];
            if ($running === null) {
                $gps['class'] = 'at-gps-state-between';
                $gps['text'] = 'Between jobs';
            } else {
                $jobName = GPS_SESSION_JOBS[$running['job']];
                $code = $running['step'] === 1 ? 'to_pickup' : 'loaded';
                $gps['class'] = 'at-gps-state-' . $code . ' at-gps-state-' . $running['job'];
                $gps['text'] = $running['step'] === 1 ? "Going to $jobName pickup" : "$jobName passenger on board";
            }
        }
    } catch (PDOException $e) {
        $gps = null;
    }
}

// To-do line: last week's Uber income is not logged yet. Only while Uber weeks are still being logged
// (one in the last 8 weeks), so it does not keep asking after Uber stops.
$uberWeekToLog = null;
try {
    $lastMonday = new DateTime('monday last week', new DateTimeZone(TIME_ZONE));
    $stmt = $pdo->prepare('SELECT MAX(week_start) FROM uber_income WHERE week_start >= ?');
    $stmt->execute([(clone $lastMonday)->modify('-8 weeks')->getTimestamp()]);
    $lastLogged = $stmt->fetchColumn();
    if ($lastLogged && (int) $lastLogged < $lastMonday->getTimestamp()) {
        $uberWeekToLog = $lastMonday;
    }
} catch (PDOException $e) {
    logError('DASHBOARD', 'Failed to check the last Uber week', ['error' => $e->getMessage()]);
}

include ROOT_DIR . '/includes/header.php';
?>

<div class="at-dash">
    <?php if ($pendingUpdates > 0): ?>
        <div class="at-update-banner">
            ⚠️ <?= $pendingUpdates ?> pending database update<?= $pendingUpdates !== 1 ? 's' : '' ?> —
            <a href="<?= BASE_URL ?>/services/updates.php">Run them</a>
        </div>
    <?php endif; ?>

    <!-- Prev only shows on days after today; tapping the date opens the date picker -->
    <div class="at-day-nav at-dash-nav">
        <span class="at-dash-nav-side"><button type="button" id="prevDayBtn" class="page-action-btn primary">← Prev</button></span>
        <label class="at-day-label" title="Pick a date">
            <strong id="dayLabel"></strong>
            <small id="dayDate"></small>
            <input type="date" id="dayPicker" class="at-day-picker" aria-label="Pick a date">
        </label>
        <span class="at-dash-nav-side">
            <button type="button" id="nextDayBtn" class="page-action-btn primary">Next →</button>
        </span>
    </div>

    <?php if ($gps !== null): ?>
        <a class="at-dash-gps at-dash-today-only <?= htmlspecialchars($gps['class']) ?>" href="<?= BASE_URL ?>/modules/GPS/">
            <span>📍 <?= htmlspecialchars($gps['text']) ?><?= $gps['paused'] > 0 ? ' · ' . $gps['paused'] . ' paused' : '' ?></span>
            <span>since <?= htmlspecialchars($gps['since']) ?> ›</span>
        </a>
    <?php endif; ?>

    <div id="at-dash-day">
        <!-- The trips bar; a tap shows or hides the income bar under it (hidden each time the page opens) -->
        <button type="button" class="at-dash-tiles" id="at-dash-tiles" aria-expanded="false" aria-controls="at-dash-income" title="Show or hide the income"></button>
        <div class="at-dash-tiles" id="at-dash-income" hidden></div>
        <div id="at-dash-next"></div>
        <!-- To do, on today only: trips of tomorrow to confirm (filled in once known) and an Uber week not logged -->
        <div class="at-dash-todo at-dash-today-only">
            <a href="#" id="at-dash-todo-confirm" hidden><span></span><span>Open ›</span></a>
            <?php if ($uberWeekToLog !== null): ?>
                <a href="<?= BASE_URL ?>/modules/Uber/add.php?week=<?= $uberWeekToLog->format('Y-m-d') ?>">
                    <span>🚕 Uber week <?= $uberWeekToLog->format('d/m') ?>–<?= (clone $uberWeekToLog)->modify('+6 days')->format('d/m') ?> not logged</span><span>Log ›</span>
                </a>
            <?php endif; ?>
        </div>
        <h3 class="at-dash-h at-dash-today-only">All of today</h3>
        <div class="at-dash-list" id="at-dash-list"><div class="at-dash-empty">Loading…</div></div>
    </div>

    <a class="at-dash-link" id="at-dash-bookings-link" href="<?= BASE_URL ?>/modules/Bookings/"></a>
    <a class="at-dash-link" id="at-dash-back" href="<?= BASE_URL ?>/dashboard/index.php" hidden>↩ Back to today</a>
</div>

<script>
    $(document).ready(function () {
        var BASE = '<?= BASE_URL ?>';

        function pad(n) { return ('0' + n).slice(-2); }
        function nowMinutes() { var d = new Date(); return d.getHours() * 60 + d.getMinutes(); }
        function toMinutes(hhmm) {
            var m = /^(\d{1,2}):(\d{2})/.exec(hhmm || '');
            return m ? parseInt(m[1], 10) * 60 + parseInt(m[2], 10) : null;
        }
        function duration(mins) {
            var h = Math.floor(mins / 60), m = mins % 60;
            if (h === 0) return m + ' min';
            return h + ' h' + (m > 0 ? ' ' + m + ' min' : '');
        }
        // What the trip brings in: with a driver that is the profit, with the client's price after it
        function tripCost(b, ofClass) {
            if (!b.has_driver) return escapeHtml(b.cost);
            return formatMoney(b.apex_value) + ' <small class="' + (ofClass || 'at-dash-of') + '">of ' + escapeHtml(b.cost) + '</small>';
        }
        // Flight number as a Flightradar link (opens in a new tab)
        function flightLink(b, light) {
            if (!b.flight_number || !b.flightradar_url) return '';
            return ' <a class="at-dash-flight' + (light ? ' at-dash-flight-light' : '') + '" href="' + escapeHtml(b.flightradar_url) +
                '" target="_blank" rel="noopener">✈️ ' + escapeHtml(b.flight_number) + '</a>';
        }
        function payment(b) {
            return escapeHtml(b.payment_badge) + (b.payment_received ? ' ✅' : ' ❌');
        }
        // The driver, only when one is assigned (same icon as on the Double Bookings page)
        function driverTag(name) {
            return name ? ' <span class="at-dash-driver">👤 ' + escapeHtml(name) + '</span>' : '';
        }
        // An overlapping trip is covered when it has its own driver, who is not on the other trip as well
        function isCovered(b) {
            return !!b.driver_name && b.overlaps.every(function (o) { return o.driver_name !== b.driver_name; });
        }
        function viewUrl(id) { return BASE + '/modules/Bookings/view.php?id=' + id; }

        // ========== Day ==========
        function parseDay(ymd) {
            var p = ymd.split('-');
            return new Date(+p[0], +p[1] - 1, +p[2]);
        }
        function formatDay(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }

        var today = formatDay(new Date());
        var wantedDay = new URLSearchParams(window.location.search).get('date') || '';
        var currentDay = /^\d{4}-\d{2}-\d{2}$/.test(wantedDay) ? wantedDay : today;
        var bookings = [];       // of the day on screen
        var prebookings = [];
        var confirmations = {};  // tomorrow's bookings by id: WhatsApp link, message, already_confirmed
        var loadNumber = 0;      // only the newest load may fill the page (fast Next taps)
        var shownDay = null;     // the day whose trips are on screen
        var waiting = false;     // the day's bookings are being asked for
        var preLoaded = false;   // the day's prebookings are in too

        // Days from today: 0 today, 1 tomorrow, negative in the past
        function dayOffset() { return Math.round((parseDay(currentDay) - parseDay(today)) / 86400000); }

        function renderDayLabel() {
            var d = parseDay(currentDay);
            var offset = dayOffset();
            var names = { '-1': 'Yesterday', '0': 'Today', '1': 'Tomorrow' };
            var fullDate = d.toLocaleDateString('en-ZA', { weekday: 'short' }) + ' ' + formatDate(d);
            var now = new Date();
            $('#dayLabel').text(names[offset] || d.toLocaleDateString('en-ZA', { weekday: 'long' }));
            $('#dayDate').text(fullDate + (offset === 0 ? ' · ' + pad(now.getHours()) + ':' + pad(now.getMinutes()) : ''));
        }

        function toConfirmCount() {
            return Object.keys(confirmations).filter(function (id) { return !confirmations[id].already_confirmed; }).length;
        }
        // "2 trips to confirm for tomorrow" in the to-do list
        function renderToConfirm() {
            var n = toConfirmCount();
            $('#at-dash-todo-confirm').prop('hidden', n === 0)
                .find('span:first').text('💬 ' + n + ' trip' + (n === 1 ? '' : 's') + ' to confirm for tomorrow');
        }

        function showDay() {
            var offset = dayOffset();
            renderDayLabel();
            renderToConfirm();
            $('#dayPicker').val(currentDay);
            $('#prevDayBtn').toggle(offset > 0);
            $('.at-dash-today-only').toggle(offset === 0);
            $('#at-dash-back').prop('hidden', offset === 0 || offset === 1);
            $('#at-dash-bookings-link').attr('href', BASE + '/modules/Bookings/?date=' + currentDay);
            $('#at-dash-bookings-link').text('Open ' + (offset === 0 ? 'today' : offset === 1 ? 'tomorrow' : 'this day') + ' in Bookings →');
            history.replaceState(null, '', window.location.pathname + (offset === 0 ? '' : '?date=' + currentDay));
            loadDay();
        }

        function shiftDay(days) {
            var d = parseDay(currentDay);
            d.setDate(d.getDate() + days);
            currentDay = formatDay(d);
            showDay();
        }

        // The trips the user drives. A trip given to a driver is left out, except a same-day round trip where the
        // driver does one leg: that one counts for the other leg (the return has its own time and direction).
        function ownTrips() {
            return bookings.filter(function (b) { return !b.has_driver || b.own_leg; }).map(function (b) {
                if (b.own_leg !== 'return') return b;
                return $.extend({}, b, {
                    start_time: b.return_time || b.start_time,
                    pickup_location: b.destination,
                    destination: b.pickup_location
                });
            }).sort(function (a, b) { return toMinutes(a.start_time) - toMinutes(b.start_time); });
        }

        // The card on today, for the user's own trips only (drivers' trips are in the list). Current trip: started and not marked done; it stays past its planned end until it is
        // marked done or a later trip starts. Otherwise the next trip still to come, with a countdown.
        // Earlier trips not marked done stay in the list only (no reminders).
        function renderNext() {
            if (dayOffset() !== 0 || !bookings.length) {
                $('#at-dash-next').empty();
                return;
            }
            var now = nowMinutes();
            var own = ownTrips();
            var started = own.filter(function (b) { return toMinutes(b.start_time) <= now; });
            var lastStarted = started[started.length - 1];
            var current = started.filter(function (b) {
                var end = toMinutes(b.end_time);
                if (end !== null && end < toMinutes(b.start_time)) end += 1440; // ends after midnight
                return b.status !== 'completed' && (b === lastStarted || (end !== null && end > now));
            }).pop();
            var trip = current || own.filter(function (b) {
                return b.status !== 'completed' && toMinutes(b.start_time) > now;
            })[0];
            if (!trip) {
                $('#at-dash-next').html('<div class="at-dash-next at-dash-next-none">✓ No more trips ' +
                    (own.length < bookings.length ? 'for you ' : '') + 'today</div>');
                return;
            }
            var diff = toMinutes(trip.start_time) - now;
            var when = diff > 0 ? 'in ' + duration(diff) : (diff === 0 ? 'now' : 'started ' + duration(-diff) + ' ago');
            var passenger = trip.passenger_name ? ' <span class="at-dash-for">· for ' + escapeHtml(trip.passenger_name) + '</span>' : '';
            var meta = [];
            if (trip.flight_number) meta.push(flightLink(trip, true));
            if (trip.distance) meta.push(escapeHtml(trip.distance));
            if (trip.own_leg) {
                meta.push('You drive the ' + (trip.own_leg === 'return' ? 'return' : 'trip out') + ', 👤 ' + escapeHtml(trip.driver_name) +
                    ' the ' + (trip.own_leg === 'return' ? 'trip out' : 'return'));
            }
            $('#at-dash-next').html(
                '<div class="at-dash-next">' +
                '<div class="at-dash-next-lbl"><span>' + (current ? 'Current trip' : 'Next trip') + '</span><span>' + escapeHtml(when) + '</span></div>' +
                '<a class="at-dash-next-body" href="' + viewUrl(trip.id) + '">' +
                '<div class="at-dash-next-row"><span class="at-dash-next-time">' + escapeHtml(trip.start_time) + '</span>' +
                '<span class="at-dash-next-cost">' + tripCost(trip, 'at-dash-of-light') + ' · ' + payment(trip) + '</span></div>' +
                '<div class="at-dash-next-who">' + escapeHtml(trip.client_name) + passenger + '</div>' +
                '<div class="at-dash-next-route">' + escapeHtml(trip.pickup_location) + ' → ' + escapeHtml(trip.destination) + '</div>' +
                '</a>' +
                (trip.gate_code ? '<div class="at-dash-next-gate">🔑 Gate code: <strong>' + escapeHtml(trip.gate_code) + '</strong></div>' : '') +
                (meta.length ? '<div class="at-dash-next-meta">' + meta.join(' · ') + '</div>' : '') +
                '<div class="at-dash-next-acts">' +
                '<a class="at-dash-btn" href="' + viewUrl(trip.id) + '">📋 View</a>' +
                (window.atWaHasTarget && window.atWaHasTarget(trip) ? window.atBuildBookingWaMenu(trip, 'at-dash-btn at-dash-btn-wa') : '') +
                '</div>' +
                '<button type="button" class="at-dash-btn at-dash-done" data-id="' + trip.id + '">✅ Mark as done</button>' +
                '</div>'
            );
        }

        // Tomorrow's bookings: Confirm (previewed, then sent by WhatsApp); once sent, a tap sends it again
        function confirmLink(b) {
            var c = dayOffset() === 1 ? confirmations[b.id] : null;
            if (!c) return '';
            return '<br><a href="#" class="at-wa-preview at-dash-confirm ' + (c.already_confirmed ? 'at-dash-confirmed' : 'at-dash-pill') + '"' +
                ' data-id="' + b.id + '" data-wa-url="' + escapeHtml(c.whatsapp_url) + '">' +
                (c.already_confirmed ? '✅ Confirmed 🔁' : '💬 Confirm') + '</a>';
        }

        function prebookingRow(p) {
            var actions = '';
            if (dayOffset() === 1) {
                if (p.whatsapp_url && p.whatsapp_url !== '#') {
                    actions += '<a class="at-dash-pill" href="' + escapeHtml(p.whatsapp_url) + '" target="_blank" rel="noopener">💬 Remind</a> ';
                }
                actions = '<br>' + actions + '<button type="button" class="at-dash-pill at-dash-convert" data-id="' + p.id + '">🚗 Convert</button>';
            }
            return '<div class="at-dash-it at-dash-pre" data-href="' + BASE + '/modules/Prebookings/edit.php?id=' + p.id + '">' +
                '<span class="at-dash-bar"></span><span class="at-dash-t">' + escapeHtml(p.start_time || 'TBC') + '</span>' +
                '<span class="at-dash-m"><div>' + escapeHtml(p.client_name) + driverTag(p.driver_name) + '</div>' +
                '<small>' + escapeHtml(p.pickup_location || 'TBC') + ' → ' + escapeHtml(p.destination || 'TBC') + '</small>' +
                flightLink(p) + '</span>' +
                '<span class="at-dash-c"><span class="at-dash-tag">Tentative</span> ' + (escapeHtml(p.cost) || 'TBC') + actions + '</span></div>';
        }

        function bookingRow(b) {
            if (b.status === 'completed') {
                return '<div class="at-dash-it at-dash-done-line" data-href="' + viewUrl(b.id) + '">' +
                    '<span class="at-dash-t">' + escapeHtml(b.start_time) + '</span>' +
                    '<span class="at-dash-m"><div>✓ ' + escapeHtml(b.client_name) + driverTag(b.driver_name) + ' · ' + escapeHtml(b.pickup_location) + ' → ' + escapeHtml(b.destination) + '</div></span>' +
                    '<span class="at-dash-c">' + tripCost(b) + '</span></div>';
            }
            var overlap = (b.overlaps || []).map(function (o) {
                return 'overlaps ' + o.start_time + ' ' + o.client_name;
            }).join(', ');
            var covered = overlap && isCovered(b);
            return '<div class="at-dash-it' + (overlap ? (covered ? ' at-dash-covered' : ' at-dash-ovl') : '') + '" data-href="' + viewUrl(b.id) + '">' +
                '<span class="at-dash-bar"></span>' +
                '<span class="at-dash-t">' + escapeHtml(b.start_time) + (overlap && !covered ? ' ⚠️' : '') + '</span>' +
                '<span class="at-dash-m"><div>' + escapeHtml(b.client_name) + driverTag(b.driver_name) + '</div>' +
                '<small>' + escapeHtml(b.pickup_location) + ' → ' + escapeHtml(b.destination) + '</small>' +
                (overlap ? '<small class="at-dash-ovl-note">' + escapeHtml(overlap) + '</small>' : '') +
                flightLink(b) + '</span>' +
                '<span class="at-dash-c">' + tripCost(b) + (b.has_driver ? '<br>' : ' ') + '<small class="' + (b.payment_received ? 'at-dash-paid' : 'at-dash-unpaid') + '">' +
                payment(b) + '</small>' + confirmLink(b) + '</span></div>';
        }

        // Every trip and prebooking of the day in time order (TBC times last); today also shows the free time between trips
        function renderList() {
            var items = bookings.map(function (b) { return { b: b, start: toMinutes(b.start_time) }; })
                .concat(prebookings.map(function (p) { return { b: p, pre: true, start: toMinutes(p.start_time) }; }));
            items.sort(function (a, b) {
                return (a.start === null ? 9999 : a.start) - (b.start === null ? 9999 : b.start);
            });
            var isToday = dayOffset() === 0;
            var html = '';
            var lastEnd = null;
            items.forEach(function (it) {
                if (it.pre) {
                    html += prebookingRow(it.b);
                    return;
                }
                // Free time since the previous trip ended (30 minutes or more)
                if (isToday && lastEnd !== null && it.start !== null && it.start - lastEnd >= 30) {
                    html += '<div class="at-dash-gap">⏳ ' + duration(it.start - lastEnd) + ' free</div>';
                }
                var end = toMinutes(it.b.end_time);
                if (end !== null && (lastEnd === null || end > lastEnd)) lastEnd = end;
                html += bookingRow(it.b);
            });
            $('#at-dash-list').html(html || '<div class="at-dash-empty">' +
                (preLoaded ? 'No trips ' + (isToday ? 'today' : 'on this day') + '.' : 'Loading…') + '</div>');
        }

        // Income is Apex's own part (own trips in full, profit on drivers' trips), like the Financials pages.
        // Not prepaid is the full price of the trips without the Prepaid tick.
        function renderTiles() {
            var offset = dayOffset();
            var done = 0, income = 0, drivers = 0, unpaid = 0, hasDrivers = false;
            bookings.forEach(function (b) {
                if (b.status === 'completed') done++;
                income += b.apex_value || 0;
                drivers += b.driver_value || 0;
                if (b.has_driver) hasDrivers = true;
                if (!b.payment_received) unpaid += b.cost_value || 0;
            });
            var tiles = [[bookings.length, 'trips']];
            if (offset <= 0) tiles.push([done, 'done']);
            if (offset === 1) tiles.push([toConfirmCount(), 'to confirm', toConfirmCount() > 0]);
            var amounts = [[formatMoney(income), 'income']];
            if (hasDrivers) amounts.push([formatMoney(drivers), 'to drivers']);
            amounts.push([formatMoney(unpaid), 'not prepaid']);
            var html = function (list) {
                return list.map(function (t) {
                    return '<span class="at-dash-tile' + (t[2] ? ' at-dash-tile-warn' : '') + '"><b>' + t[0] + '</b><span>' + t[1] + '</span></span>';
                }).join('');
            };
            $('#at-dash-tiles').html(html(tiles));
            $('#at-dash-income').html(html(amounts));
        }

        function renderDay() {
            renderTiles();
            renderNext();
            renderList();
            renderToConfirm();
        }

        // Asks once more when the answer is not usable (the host now and then sends something other than the
        // API's reply). Each failed try is logged by error-logging.js.
        function getJson(path, data) {
            var ask = function () { return $.ajax({ type: 'GET', url: BASE + path, data: data, dataType: 'json' }); };
            var result = $.Deferred();
            ask().done(function (res) { result.resolve(res); }).fail(function () {
                setTimeout(function () {
                    ask().done(function (res) { result.resolve(res); }).fail(function () { result.reject(); });
                }, 1000);
            });
            return result.promise();
        }

        // Tomorrow's confirmations, needed on today (the note under Next) and tomorrow (the Confirm buttons)
        function loadConfirmations(number) {
            function failed() {
                if (number !== loadNumber) return;
                if (dayOffset() === 1) {
                    $('#at-dash-list').after('<p class="error-message at-dash-conf-error">Could not load the confirmations.</p>');
                } else {
                    confirmations = {};
                    renderToConfirm();
                }
            }
            getJson('/modules/Bookings/api/index.php', { action: 'tomorrows_bookings' }).done(function (res) {
                if (number !== loadNumber) return;
                if (!res.success) return failed();
                confirmations = {};
                (res.bookings || []).forEach(function (b) { confirmations[b.id] = b; });
                renderToConfirm();
                if (dayOffset() === 1) {
                    renderTiles();
                    renderList();
                }
            }).fail(failed);
        }

        // A new day clears the page at once; a reload of the same day only dims it until the answer is in
        function showLoading() {
            $('.at-dash-conf-error').remove();
            if (shownDay === currentDay) {
                $('#at-dash-day').addClass('at-dash-loading');
                return;
            }
            shownDay = null;
            bookings = [];
            prebookings = [];
            $('#at-dash-next').empty();
            $('.at-dash-tiles b').text('–');
            $('#at-dash-list').html('<div class="at-dash-empty">Loading…</div>');
        }

        // The server answers one request at a time, so they are asked for one by one, the bookings first and shown
        // as soon as they are in. Days passed over by fast Next taps are not asked for.
        function loadDay() {
            loadNumber++;
            showLoading();
            if (!waiting) loadBookings();
        }

        function loadBookings() {
            var number = loadNumber;
            var day = currentDay;
            waiting = true;

            function failed(message) {
                shownDay = null;
                bookings = [];
                prebookings = [];
                $('.at-dash-tiles, #at-dash-next').empty();
                $('#at-dash-list').html('<p class="error-message">Could not load the bookings' + (message ? ': ' + escapeHtml(message) : '.') +
                    ' <button type="button" class="at-dash-pill at-dash-retry">Try again</button></p>');
            }

            // False when another day was asked for in the meantime: that one is loaded instead
            function finished() {
                waiting = false;
                if (number !== loadNumber) {
                    loadBookings();
                    return false;
                }
                $('#at-dash-day').removeClass('at-dash-loading');
                return true;
            }

            getJson('/modules/Bookings/api/index.php', { action: 'get', show: 'day', date: day }).done(function (res) {
                if (!finished()) return;
                if (!res.success) return failed(res.message);
                if (shownDay !== day) prebookings = [];
                preLoaded = shownDay === day;
                shownDay = day;
                bookings = res.bookings || [];
                renderDay();
                loadPrebookings(number, day);
            }).fail(function () {
                if (finished()) failed('');
            });
        }

        function loadPrebookings(number, day) {
            getJson('/modules/Prebookings/api/index.php', { action: 'list', show: 'day', date: day }).always(function (pres) {
                if (number !== loadNumber) return;
                prebookings = pres && pres.success ? (pres.prebookings || []) : [];
                preLoaded = true;
                renderList();
                if (dayOffset() === 0 || dayOffset() === 1) loadConfirmations(number);
            });
        }

        $('#at-dash-tiles').on('click', function () {
            var open = $(this).attr('aria-expanded') !== 'true';
            $(this).attr('aria-expanded', open ? 'true' : 'false');
            $('#at-dash-income').prop('hidden', !open);
        });
        $('#at-dash-todo-confirm').on('click', function (e) {
            e.preventDefault();
            shiftDay(1);
        });
        $('#prevDayBtn').on('click', function () { shiftDay(-1); });
        $('#nextDayBtn').on('click', function () { shiftDay(1); });
        $('#dayPicker').on('change', function () {
            if (this.value) {
                currentDay = this.value;
                showDay();
            }
        });
        $('#at-dash-list').on('click', '.at-dash-retry', loadDay);
        $('#at-dash-back').on('click', function (e) {
            e.preventDefault();
            currentDay = today;
            showDay();
        });

        showDay();

        // Keep the clock and the countdown current while the page stays open in the car, also past midnight
        setInterval(function () {
            var newToday = formatDay(new Date());
            if (newToday !== today) {
                if (currentDay === today) currentDay = newToday;
                today = newToday;
                confirmations = {};
                showDay();
                return;
            }
            renderDayLabel();
        }, 30000);
        setInterval(function () {
            // Not while its WhatsApp menu is open or Mark as done is saving
            if (shownDay === currentDay && !$('#at-dash-day').hasClass('at-dash-loading') &&
                !$('#at-dash-next .at-wa-menu-list:not([hidden]), #at-dash-next .at-dash-done:disabled').length) {
                renderNext();
            }
        }, 60000);

        $('#at-dash-list').on('click', '.at-dash-it', function (e) {
            if ($(e.target).closest('a, button').length) return; // flight link, Confirm, Remind, Convert
            window.location.href = window.withReturn($(this).data('href'));
        });

        // Mark as done on the card: same as Mark Done on the Bookings index
        $('#at-dash-next').on('click', '.at-dash-done', function () {
            var btn = $(this).prop('disabled', true).text('Saving…');
            $.ajax({
                type: 'POST',
                url: BASE + '/modules/Bookings/api/index.php',
                data: { action: 'update_status', id: btn.data('id'), status: 'completed' },
                dataType: 'json'
            }).done(function (res) {
                if (res.success) {
                    showDay();
                    window.atOfferReview(res.review);
                } else {
                    btn.prop('disabled', false).text('✅ Mark as done');
                    showAlert('❌ ' + (res.message || 'Could not mark it done.'));
                }
            }).fail(function () {
                btn.prop('disabled', false).text('✅ Mark as done');
                showAlert('❌ Request failed.');
            });
        });

        // Confirm on a booking of tomorrow (after the preview): open WhatsApp and mark it confirmed
        $('#at-dash-list').on('click', '.at-dash-confirm', function (e) {
            e.preventDefault();
            var id = $(this).data('id');
            var c = confirmations[id];
            if (!c) return;
            window.open(c.whatsapp_url, '_blank');
            $.ajax({
                type: 'POST',
                url: BASE + '/modules/Bookings/api/index.php',
                data: { action: 'mark_confirmed', id: id, message_content: c.message_content },
                dataType: 'json'
            }).done(function (res) {
                if (!res.success) {
                    showAlert('❌ Could not save the confirmation. Check Services → Database Updates for pending updates.');
                    return;
                }
                c.already_confirmed = true;
                if (dayOffset() === 1 && shownDay === currentDay) {
                    renderTiles();
                    renderList();
                }
                renderToConfirm();
            }).fail(function () {
                showAlert('❌ Could not save the confirmation.');
            });
        });

        // Convert a prebooking of tomorrow
        $('#at-dash-list').on('click', '.at-dash-convert', async function () {
            if (!await askConfirm('Convert this tentative booking? The calendar event will be removed and the booking form will open prefilled.', 'Convert', 'confirm')) return;
            var id  = $(this).data('id');
            var btn = $(this);
            btn.prop('disabled', true).text('Converting…');

            $.ajax({
                type:     'POST',
                url:      BASE + '/modules/Prebookings/api/index.php?action=convert',
                data:     { id: id },
                dataType: 'json',
                success: function (res) {
                    if (res.success && res.redirect_url) {
                        window.location.href = res.redirect_url;
                    } else {
                        showAlert('❌ ' + (res.message || 'Could not convert.'));
                        btn.prop('disabled', false).text('🚗 Convert');
                    }
                },
                error: function () {
                    showAlert('❌ Request failed.');
                    btn.prop('disabled', false).text('🚗 Convert');
                }
            });
        });
    });
</script>

<?php include ROOT_DIR . '/includes/footer.php'; ?>
