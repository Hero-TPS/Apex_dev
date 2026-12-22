<?php
// dashboard/index.php
// Today at a glance: GPS state, the day's totals, the next trip, all of today's trips and prebookings, and
// tomorrow's confirmations. Every item links to the page it comes from (edit links carry ?return= to come back here). The pages themselves are reached from
// the breadcrumb Home menu and the ☰ menu (includes/nav.php), so this page has no menu of its own.
// Data: Bookings API (show=day, tomorrows_bookings), Prebookings API (show=day / upcoming), GPS state below.
require_once __DIR__ . '/../config.php';
require_once ROOT_DIR . '/includes/auth.php';
require_once ROOT_DIR . '/includes/helpers.php';
require_once ROOT_DIR . '/includes/migrations.php';
$page_title = 'Dashboard';
$show_breadcrumb = true;
$hide_gps_banner = true; // the GPS strip below replaces the "Logging today" banner here
$breadcrumb = buildBreadcrumb([
    ['label' => 'Dashboard'],
]);
$pendingUpdates = countPendingMigrations($pdo);

$tz = new DateTimeZone(TIME_ZONE);
$todayStr = (new DateTime('today', $tz))->format('Y-m-d');
$tomorrowStr = (new DateTime('tomorrow', $tz))->format('Y-m-d');
$todayLabel = (new DateTime('now', $tz))->format('D j M Y');

// GPS state for the strip: same rules as the GPS Log page (gpsSessionJobs()), without its upload scan.
// Left out quietly when the GPS tables are not there yet.
$gps = ['class' => 'at-dash-gps-off', 'text' => 'GPS not logging', 'since' => null, 'paused' => 0];
if (is_file(ROOT_DIR . '/includes/gps_session.php')) {
    require_once ROOT_DIR . '/includes/gps_session.php';
    try {
        $session = gpsSessionOpen($pdo);
        if ($session !== null) {
            $rows = gpsSessionEvents($pdo, (int) $session['id']);
            $jobs = gpsSessionJobs($rows);
            $running = $jobs['running'];
            $sinceAt = $rows ? end($rows)['occurred_at'] : $session['started_at'];
            $gps['since'] = date('H:i', strtotime($sinceAt));
            $gps['paused'] = count($jobs['paused']);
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

include ROOT_DIR . '/includes/header.php';
?>

<div class="at-dash">
    <?php if ($pendingUpdates > 0): ?>
        <div class="at-update-banner">
            ⚠️ <?= $pendingUpdates ?> pending database update<?= $pendingUpdates !== 1 ? 's' : '' ?> —
            <a href="<?= BASE_URL ?>/services/updates.php">Run them</a>
        </div>
    <?php endif; ?>

    <div class="at-dash-head">
        <h2>Today</h2>
        <small><?= htmlspecialchars($todayLabel) ?> · <span id="at-dash-clock"></span></small>
    </div>

    <?php if ($gps !== null): ?>
        <a class="at-dash-gps <?= htmlspecialchars($gps['class']) ?>" href="<?= BASE_URL ?>/modules/GPS/">
            <span>📍 <?= htmlspecialchars($gps['text']) ?><?= $gps['paused'] > 0 ? ' · ' . $gps['paused'] . ' paused' : '' ?></span>
            <span><?= $gps['since'] !== null ? 'since ' . htmlspecialchars($gps['since']) : 'open GPS Log' ?> ›</span>
        </a>
    <?php endif; ?>

    <a class="at-dash-tiles" href="<?= BASE_URL ?>/modules/Bookings/?date=<?= $todayStr ?>">
        <span class="at-dash-tile"><b id="tile-trips">–</b><span>trips</span></span>
        <span class="at-dash-tile"><b id="tile-done">–</b><span>done</span></span>
        <span class="at-dash-tile"><b id="tile-booked">–</b><span>booked</span></span>
        <span class="at-dash-tile" id="tile-unpaid-box"><b id="tile-unpaid">–</b><span>unpaid</span></span>
    </a>

    <div id="at-dash-next"></div>

    <h3 class="at-dash-h">All of today</h3>
    <div class="at-dash-list" id="at-dash-today"><div class="at-dash-empty">Loading…</div></div>

    <h3 class="at-dash-h">Tomorrow</h3>
    <div class="at-dash-tom" id="confirmations-toggle" role="button" tabindex="0" aria-expanded="false">
        <span id="confirmations-summary">📲 Loading…</span><span class="at-dash-open">Open ▾</span>
    </div>
    <div id="confirmations-section" class="at-dash-conf" hidden>
        <div id="confirmations-list"></div>
    </div>

    <a class="at-dash-link" href="<?= BASE_URL ?>/modules/Bookings/?date=<?= $todayStr ?>">Open today in Bookings →</a>
</div>

<script>
    $(document).ready(function () {
        var BASE = '<?= BASE_URL ?>';
        var TODAY = '<?= $todayStr ?>';
        var TOMORROW = '<?= $tomorrowStr ?>';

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
        function rand(n) {
            return 'R' + Math.round(n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ',');
        }
        // Flight number as a Flightradar link (opens in a new tab)
        function flightLink(b, light) {
            if (!b.flight_number || !b.flightradar_url) return '';
            return ' <a class="at-dash-flight' + (light ? ' at-dash-flight-light' : '') + '" href="' + escapeHtmlAttr(b.flightradar_url) +
                '" target="_blank" rel="noopener">✈️ ' + escapeHtml(b.flight_number) + '</a>';
        }
        function payment(b) {
            return escapeHtml(b.payment_badge) + (b.payment_received ? ' ✅' : ' ❌');
        }
        function viewUrl(id) { return BASE + '/modules/Bookings/view.php?id=' + id; }

        function tickClock() {
            var d = new Date();
            $('#at-dash-clock').text(pad(d.getHours()) + ':' + pad(d.getMinutes()));
        }
        tickClock();
        setInterval(tickClock, 30000);

        // ========== Today ==========
        var todayBookings = [];

        // The first trip of today that is not marked done and has not ended yet, with a countdown.
        // Earlier trips not marked done stay in the list below only (no reminders).
        function renderNext() {
            var now = nowMinutes();
            var next = todayBookings.filter(function (b) {
                var end = toMinutes(b.end_time);
                return b.status !== 'completed' && (end === null || end > now);
            })[0];
            if (!next) {
                $('#at-dash-next').html(todayBookings.length
                    ? '<div class="at-dash-next at-dash-next-none">✓ No more trips today</div>'
                    : '');
                return;
            }
            var diff = toMinutes(next.start_time) - nowMinutes();
            var when = diff > 0 ? 'in ' + duration(diff) : (diff === 0 ? 'now' : 'started ' + duration(-diff) + ' ago');
            var passenger = next.passenger_name ? ' <span class="at-dash-for">· for ' + escapeHtml(next.passenger_name) + '</span>' : '';
            var meta = [];
            if (next.flight_number) meta.push(flightLink(next, true));
            if (next.distance) meta.push(escapeHtml(next.distance));
            $('#at-dash-next').html(
                '<div class="at-dash-next">' +
                '<div class="at-dash-next-lbl"><span>Next trip</span><span>' + escapeHtml(when) + '</span></div>' +
                '<a class="at-dash-next-body" href="' + viewUrl(next.id) + '">' +
                '<div class="at-dash-next-row"><span class="at-dash-next-time">' + escapeHtml(next.start_time) + '</span>' +
                '<span class="at-dash-next-cost">' + escapeHtml(next.cost) + ' · ' + payment(next) + '</span></div>' +
                '<div class="at-dash-next-who">' + escapeHtml(next.client_name) + passenger + '</div>' +
                '<div class="at-dash-next-route">' + escapeHtml(next.pickup_location) + ' → ' + escapeHtml(next.destination) + '</div>' +
                '</a>' +
                (meta.length ? '<div class="at-dash-next-meta">' + meta.join(' · ') + '</div>' : '') +
                '<div class="at-dash-next-acts">' +
                '<a class="at-dash-btn" href="' + viewUrl(next.id) + '">📋 View</a>' +
                (window.atWaHasTarget && window.atWaHasTarget(next) ? window.atBuildBookingWaMenu(next, 'at-dash-btn at-dash-btn-wa') : '') +
                '<button type="button" class="at-dash-btn at-dash-done" data-id="' + next.id + '">✅ Done</button>' +
                '</div></div>'
            );
        }

        // Every trip and prebooking of today in time order, with the free time between trips
        function renderToday(prebookings) {
            var items = todayBookings.map(function (b) { return { kind: 'booking', b: b, start: toMinutes(b.start_time) }; });
            prebookings.forEach(function (p) {
                items.push({ kind: 'pre', b: p, start: toMinutes(p.start_time) });
            });
            // TBC times go last
            items.sort(function (a, b) {
                return (a.start === null ? 9999 : a.start) - (b.start === null ? 9999 : b.start);
            });

            var html = '';
            var lastEnd = null;
            items.forEach(function (it) {
                var b = it.b;
                if (it.kind === 'pre') {
                    html += '<div class="at-dash-it at-dash-pre" data-href="' + BASE + '/modules/Prebookings/edit.php?id=' + b.id + '">' +
                        '<span class="at-dash-bar"></span><span class="at-dash-t">' + escapeHtml(b.start_time || 'TBC') + '</span>' +
                        '<span class="at-dash-m"><div>' + escapeHtml(b.client_name) + ' <span class="at-dash-tag">Tentative</span></div>' +
                        '<small>' + escapeHtml(b.pickup_location || 'TBC') + ' → ' + escapeHtml(b.destination || 'TBC') + '</small>' +
                        flightLink(b) + '</span>' +
                        '<span class="at-dash-c">' + escapeHtml(b.cost || 'TBC') + '</span></div>';
                    return;
                }
                // Free time since the previous trip ended (30 minutes or more)
                if (lastEnd !== null && it.start !== null && it.start - lastEnd >= 30) {
                    html += '<div class="at-dash-gap">⏳ ' + duration(it.start - lastEnd) + ' free</div>';
                }
                var end = toMinutes(b.end_time);
                if (end !== null && (lastEnd === null || end > lastEnd)) lastEnd = end;

                if (b.status === 'completed') {
                    html += '<div class="at-dash-it at-dash-done-line" data-href="' + viewUrl(b.id) + '">' +
                        '<span class="at-dash-t">' + escapeHtml(b.start_time) + '</span>' +
                        '<span class="at-dash-m"><div>✓ ' + escapeHtml(b.client_name) + ' · ' + escapeHtml(b.pickup_location) + ' → ' + escapeHtml(b.destination) + '</div></span>' +
                        '<span class="at-dash-c">' + escapeHtml(b.cost) + '</span></div>';
                    return;
                }
                var overlap = (b.overlaps || []).map(function (o) {
                    return 'overlaps ' + o.start_time + ' ' + o.client_name;
                }).join(', ');
                html += '<div class="at-dash-it' + (overlap ? ' at-dash-ovl' : '') + '" data-href="' + viewUrl(b.id) + '">' +
                    '<span class="at-dash-bar"></span>' +
                    '<span class="at-dash-t">' + escapeHtml(b.start_time) + (overlap ? ' ⚠️' : '') + '</span>' +
                    '<span class="at-dash-m"><div>' + escapeHtml(b.client_name) + '</div>' +
                    '<small>' + escapeHtml(b.pickup_location) + ' → ' + escapeHtml(b.destination) + '</small>' +
                    (overlap ? '<small class="at-dash-ovl-note">' + escapeHtml(overlap) + '</small>' : '') +
                    flightLink(b) + '</span>' +
                    '<span class="at-dash-c">' + escapeHtml(b.cost) + '<br><small class="' + (b.payment_received ? 'at-dash-paid' : 'at-dash-unpaid') + '">' +
                    payment(b) + '</small></span></div>';
            });
            $('#at-dash-today').html(html || '<div class="at-dash-empty">No trips today.</div>');
        }

        function renderTiles() {
            var done = 0, booked = 0, unpaid = 0;
            todayBookings.forEach(function (b) {
                if (b.status === 'completed') done++;
                booked += b.cost_value || 0;
                if (!b.payment_received) unpaid += b.cost_value || 0;
            });
            $('#tile-trips').text(todayBookings.length);
            $('#tile-done').text(done);
            $('#tile-booked').text(rand(booked));
            $('#tile-unpaid').text(rand(unpaid));
            $('#tile-unpaid-box').toggleClass('at-dash-tile-warn', unpaid > 0);
        }

        function loadToday() {
            $.when(
                $.ajax({ type: 'GET', url: BASE + '/modules/Bookings/api/index.php', data: { action: 'get', show: 'day', date: TODAY }, dataType: 'json' }),
                $.ajax({ type: 'GET', url: BASE + '/modules/Prebookings/api/index.php', data: { action: 'list', show: 'day', date: TODAY }, dataType: 'json' })
            ).done(function (bRes, pRes) {
                var res = bRes[0], pres = pRes[0];
                if (!res.success) {
                    $('#at-dash-today').html('<p class="error-message">Could not load today\'s bookings: ' + escapeHtml(res.message || '') + '</p>');
                    return;
                }
                todayBookings = res.bookings || [];
                renderTiles();
                renderNext();
                renderToday(pres.success ? (pres.prebookings || []) : []);
            }).fail(function () {
                $('#at-dash-today').html('<p class="error-message">Could not load today\'s bookings.</p>');
            });
        }
        loadToday();
        // Keep the countdown current while the page stays open in the car
        setInterval(renderNext, 60000);

        $('#at-dash-today').on('click', '.at-dash-it', function (e) {
            if ($(e.target).closest('a').length) return; // the flight link opens Flightradar
            window.location.href = window.withReturn($(this).data('href'));
        });

        // Done on the next trip: same as Mark Done on the Bookings index
        $('#at-dash-next').on('click', '.at-dash-done', function () {
            var btn = $(this).prop('disabled', true).text('Saving…');
            $.ajax({
                type: 'POST',
                url: BASE + '/modules/Bookings/api/index.php',
                data: { action: 'update_status', id: btn.data('id'), status: 'completed' },
                dataType: 'json'
            }).done(function (res) {
                if (res.success) {
                    loadToday();
                } else {
                    btn.prop('disabled', false).text('✅ Done');
                    alert('❌ ' + (res.message || 'Could not mark it done.'));
                }
            }).fail(function () {
                btn.prop('disabled', false).text('✅ Done');
                alert('❌ Request failed.');
            });
        });

        // ========== Tomorrow's Confirmations ==========
        $('#confirmations-toggle').on('click keydown', function (e) {
            if (e.type === 'keydown' && e.key !== 'Enter' && e.key !== ' ') return;
            e.preventDefault();
            var section = $('#confirmations-section');
            var open = section.prop('hidden');
            section.prop('hidden', !open);
            $(this).attr('aria-expanded', open ? 'true' : 'false').find('.at-dash-open').text(open ? 'Close ▴' : 'Open ▾');
        });

        var tomorrowTrips = 0;
        function updateTomorrowSummary() {
            var toConfirm = $('#confirmations-list .confirmation-row').not('.is-confirmed').length;
            if (tomorrowTrips === 0) {
                $('#confirmations-summary').html('📲 Nothing tomorrow');
                return;
            }
            $('#confirmations-summary').html('📲 ' + tomorrowTrips + ' trip' + (tomorrowTrips !== 1 ? 's' : '') +
                (toConfirm > 0 ? ' · <b class="at-dash-unpaid">' + toConfirm + ' to confirm</b>' : ' · all confirmed ✅'));
        }

        function loadTomorrowsConfirmations() {
            $.when(
                $.ajax({
                    type: 'GET',
                    url: BASE + '/modules/Bookings/api/index.php?action=tomorrows_bookings',
                    dataType: 'json'
                }),
                $.ajax({
                    type: 'GET',
                    url: BASE + '/modules/Prebookings/api/index.php?action=list&show=upcoming',
                    dataType: 'json'
                })
            ).done(function (bookingsRes, prebookingsRes) {
                var res  = bookingsRes[0];
                var pres = prebookingsRes[0];

                if (!res.success) {
                    $('#confirmations-summary').text('📲 Could not load tomorrow');
                    $('#confirmations-list').html('<p class="error-message">Failed to load confirmations.</p>');
                    return;
                }

                var tomorrowPres = (pres.success && pres.prebookings)
                    ? pres.prebookings.filter(function (p) { return p.trip_date_raw === TOMORROW; })
                    : [];
                tomorrowTrips = res.bookings.length + tomorrowPres.length;

                var html = '';

                // --- Confirmed bookings ---
                $.each(res.bookings, function (i, b) {
                    var time = b.start_time ? b.start_time.substr(0, 5) : '';
                    var cost = 'R' + parseFloat(b.cost).toFixed(2);
                    var confirmedClass = b.already_confirmed ? ' is-confirmed' : '';
                    var confirmedBadge = b.already_confirmed
                        ? '<span class="conf-confirmed-badge confirmed"> ✅ Confirmed</span>'
                        : '<span class="conf-confirmed-badge"></span>';
                    html += '<div class="confirmation-row' + confirmedClass + '" id="conf-row-' + b.id + '" ' +
                        'data-booking-id="' + b.id + '" ' +
                        'data-wa-url="' + escapeHtmlAttr(b.whatsapp_url) + '" ' +
                        'data-message="' + escapeHtmlAttr(b.message_content) + '">' +
                        '<strong>' + escapeHtml(b.client_name) + '</strong>' +
                        ' &mdash; ' + escapeHtml(time) +
                        ' &mdash; ' + escapeHtml(b.pickup_location) + ' → ' + escapeHtml(b.destination) +
                        ' &mdash; ' + escapeHtml(cost) +
                        ' &mdash; ' + escapeHtml(b.payment_badge) + (b.payment_received == 1 ? ' ✅' : ' ❌') +
                        flightLink(b) +
                        confirmedBadge +
                        '<br>' +
                        '<a href="#" class="page-action-btn whatsapp confirm-send-btn at-wa-preview">' +
                        (b.already_confirmed ? '🔁 Re-send' : '💬 Confirm &amp; Send') + '</a>' +
                        ' <a href="' + viewUrl(b.id) + '" class="page-action-btn view">📋 View Booking</a>' +
                        '</div>';
                });

                // --- Tomorrow's prebookings ---
                if (tomorrowPres.length > 0) {
                    if (html !== '') {
                        html += '<hr class="confirmations-divider">';
                    }
                    html += '<div class="confirmations-section-label">📋 Tentative (Prebookings)</div>';

                    $.each(tomorrowPres, function (i, p) {
                        var time    = p.start_time || 'TBC';
                        var pickup  = p.pickup_location || 'TBC';
                        var dest    = p.destination || 'TBC';
                        var cost    = p.cost || 'TBC';
                        var editUrl = BASE + '/modules/Prebookings/edit.php?id=' + p.id;
                        var waUrl   = p.whatsapp_url;
                        html += '<div class="confirmation-row prebooking-reminder-row" id="pre-conf-row-' + p.id + '">' +
                            '<strong>' + escapeHtml(p.client_name) + '</strong> 📋' +
                            ' &mdash; ' + escapeHtml(time) +
                            ' &mdash; ' + escapeHtml(pickup) + ' → ' + escapeHtml(dest) +
                            ' &mdash; ' + escapeHtml(cost) +
                            flightLink(p) +
                            '<br>' +
                            (waUrl && waUrl !== '#'
                                ? '<a href="' + escapeHtmlAttr(waUrl) + '" target="_blank" rel="noopener" class="page-action-btn whatsapp">💬 Send Reminder</a> '
                                : '') +
                            '<a data-return href="' + editUrl + '" class="page-action-btn edit">✏️ Edit</a> ' +
                            '<button class="page-action-btn confirm convert-pre-btn" data-id="' + p.id + '">🚗 Convert</button>' +
                            '</div>';
                    });
                }

                $('#confirmations-list').html(html || '<p>No bookings or prebookings tomorrow.</p>');
                updateTomorrowSummary();

            }).fail(function () {
                $('#confirmations-summary').text('📲 Could not load tomorrow');
                $('#confirmations-list').html('<p class="error-message">Could not load tomorrow\'s bookings.</p>');
            });
        }

        loadTomorrowsConfirmations();

        // Confirmed booking — send WA + mark confirmed
        $('#confirmations-list').on('click', '.confirm-send-btn', function (e) {
            e.preventDefault();
            var row = $(this).closest('.confirmation-row');
            var id = row.data('booking-id');
            var waUrl = row.data('wa-url');
            var message = row.data('message');
            window.open(waUrl, '_blank');
            markConfirmed(id, message);
        });

        // Convert prebooking from dashboard
        $('#confirmations-list').on('click', '.convert-pre-btn', function () {
            if (!confirm('Convert this tentative booking? The calendar event will be removed and the booking form will open prefilled.')) return;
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
                        alert('❌ ' + (res.message || 'Could not convert.'));
                        btn.prop('disabled', false).text('🚗 Convert');
                    }
                },
                error: function () {
                    alert('❌ Request failed.');
                    btn.prop('disabled', false).text('🚗 Convert');
                }
            });
        });

        function markConfirmed(bookingId, messageContent) {
            $.ajax({
                type: 'POST',
                url: BASE + '/modules/Bookings/api/index.php',
                data: { action: 'mark_confirmed', id: bookingId, message_content: messageContent },
                dataType: 'json',
                success: function (res) {
                    var row = $('#conf-row-' + bookingId);
                    if (res.success) {
                        row.addClass('is-confirmed');
                        row.find('.confirm-send-btn').html('🔁 Re-send');
                        row.find('.conf-confirmed-badge').html(' ✅ Confirmed').addClass('confirmed');
                        updateTomorrowSummary();
                    } else {
                        row.find('.confirm-send-btn')
                            .after('<span class="inline-error">⚠️ Could not save. Check Services → Database Updates for pending updates.</span>');
                    }
                },
                error: function () {
                    $('#conf-row-' + bookingId).find('.confirm-send-btn')
                        .after('<span class="inline-error">⚠️ Request failed.</span>');
                }
            });
        }
    });

    function escapeHtml(text) {
        var div = document.createElement('div');
        div.textContent = text || '';
        return div.innerHTML;
    }

    function escapeHtmlAttr(text) {
        return String(text === null || text === undefined ? '' : text)
            .replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    }
</script>

<?php include ROOT_DIR . '/includes/footer.php'; ?>
