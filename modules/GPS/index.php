<?php
// modules/GPS/index.php

$page_title = 'GPS Log';
$show_breadcrumb = true;
$hide_gps_banner = true;

require_once __DIR__ . '/../../config.php';
require_once ROOT_DIR . '/includes/auth.php';
require_once ROOT_DIR . '/includes/helpers.php';
require_once ROOT_DIR . '/includes/gps_import.php';
require_once ROOT_DIR . '/includes/gps_session.php';
$breadcrumb = buildBreadcrumb([
    ['label' => 'Location Services'],
    ['label' => 'GPS Log'],
]);

if (empty($_SESSION['gps_session_csrf'])) {
    $_SESSION['gps_session_csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['gps_session_csrf'];

// Import whatever GPSLogger has uploaded, then read the state the page starts with
gpsImportOnDemand($pdo);
$state = null;
try {
    $state = gpsSessionState($pdo);
} catch (PDOException $e) {
    logError('GPS', 'GPS Log page could not read its tables', ['error' => $e->getMessage()]);
}

include ROOT_DIR . '/includes/header.php';
?>

<div>

    <?php if ($state === null): ?>
        <div class="error-message">The GPS Log could not load. Run the pending updates in Services → Database Updates.
            If that does not help, the reason is in Services → System Logs (category GPS).</div>
    <?php else: ?>

        <div id="gpsState" class="at-gps-state"></div>
        <div id="gpsFresh" class="at-gps-fresh"></div>
        <div id="gpsMessage"></div>

        <!-- Shown when a button of the other job is pressed while going to a pickup: a mistaken go to pickup, or a cancelled job -->
        <div id="gpsSwitchBox" class="at-gps-switch" hidden>
            <strong id="gpsSwitchTitle"></strong>
            <button type="button" class="page-action-btn at-gps-btn" id="gpsSwitchYes"></button>
            <button type="button" class="page-action-btn at-gps-btn" id="gpsSwitchCancelJob"></button>
            <button type="button" class="page-action-btn back at-gps-btn" id="gpsSwitchBack">↩️ Back, save nothing</button>
        </div>

        <div class="at-gps-buttons">
            <button type="button" class="page-action-btn save at-gps-btn" data-press="start">▶️ Start logging</button>
            <button type="button" class="page-action-btn delete at-gps-btn" data-press="end">⏹️ End logging</button>
        </div>

        <div class="at-gps-buttons" id="gpsResume" hidden></div>

        <div class="at-gps-buttons">
            <button type="button" class="page-action-btn edit at-gps-btn" data-press="go_apex">Go to Apex pickup</button>
            <button type="button" class="page-action-btn edit at-gps-btn" data-press="pickup_apex">Apex pickup</button>
            <button type="button" class="page-action-btn edit at-gps-btn" data-press="drop_apex">Apex drop off</button>
        </div>

        <div class="at-gps-buttons">
            <button type="button" class="page-action-btn at-gps-btn at-gps-uber" data-press="go_uber">Go to Uber pickup</button>
            <button type="button" class="page-action-btn at-gps-btn at-gps-uber" data-press="pickup_uber">Uber pickup</button>
            <button type="button" class="page-action-btn at-gps-btn at-gps-uber" data-press="drop_uber">Uber drop off</button>
        </div>

        <div class="at-gps-buttons">
            <button type="button" class="page-action-btn at-gps-btn at-gps-pause" data-press="pause_apex" id="gpsPause" hidden>⏸️ Pause Apex trip</button>
            <button type="button" class="page-action-btn back at-gps-btn" id="gpsUndo">↩️ Undo last</button>
        </div>

        <h3 id="gpsEventsTitle">Events</h3>
        <div id="gpsEvents"></div>

        <details class="at-update-section">
            <summary>How the buttons work</summary>
            <ul>
                <li>Start logging when you begin a day of driving and End logging when you finish. Make sure GPSLogger is running.</li>
                <li>A job has three buttons: go to pickup, pickup, drop off. Every press is saved with the time it was pressed.</li>
                <li>If you skip a button, the missing steps are filled in at the same moment. Pressing "Uber drop off" straight
                    after "Go to Uber pickup" also fills in the pickup.</li>
                <li>If you start another job, or press an earlier step, the job in progress is closed first with a drop off.
                    A job that only reached "go to pickup" is counted as cancelled.</li>
                <li>Going to a pickup and pressing a button of the other job asks first: change the go to pickup to the other
                    job (it was pressed by mistake), or cancel the job. ⇄ next to a go to pickup in the events does the same change afterwards.</li>
                <li>Everything outside a job counts as between jobs. Time stopped and driving after a drop off are worked out later
                    from the GPS points.</li>
                <li>"Pause Apex trip" (shown after Apex pickup, while the passenger is on board) stops that trip from counting, so you can do other jobs.
                    Each paused trip gets a "Resume Apex" button with the time it started; resume carries it on as the same trip
                    and leaves the paused time and km out of it. Several Apex trips can be paused at once. A job running
                    when you resume is closed as normal: drop off filled in, or cancelled if it only reached "go to pickup".
                    End logging ends as normal: a paused trip counts up to the moment it was paused.</li>
                <li>The phone position is saved with each press when the browser allows it. If it does not, the press is still saved.</li>
                <li>End logging while a job is running asks first. A passenger on board gets a drop off at that moment,
                    a job that only reached "go to pickup" is counted as cancelled.</li>
                <li>Undo last removes the last button together with the steps filled in for it. After End logging it opens the session again.</li>
                <li>Use the pencil to correct a time. It has to stay between the buttons before and after it.</li>
                <li>"Last upload from the phone" is the check that GPSLogger works. The latest GPS point stays old while
                    the car is parked, because no points are recorded then.</li>
            </ul>
        </details>

        <script>
            $(document).ready(function () {
                var csrf = <?= json_encode($csrf) ?>;
                var apiUrl = '<?= BASE_URL ?>/modules/GPS/api/';
                var state = <?= json_encode($state, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
                var busy = false;
                // Two missed uploads at GPSLogger's 10 minute interval, with a little slack
                var UPLOAD_LATE_SECONDS = 25 * 60;
                var editingId = null;

                // State notification: one line with the action in progress, replaced on every change (gps-sw.js).
                // Only shown when Android notifications are allowed; the page works the same without it.
                var swUrl = '<?= BASE_URL ?>/gps-sw.js';
                var logUrl = '<?= BASE_URL ?>/modules/GPS/';
                var iconUrl = '<?= BASE_URL ?>/assets/android-chrome-192x192.png';
                var badgeBase = '<?= BASE_URL ?>/assets/gps-badge-';
                var lastNotice;
                // Anything but the live site is marked, so a dev notice cannot be mistaken for a live one
                var noticePrefix = <?= json_encode((defined('APP_ENV') && APP_ENV === 'production') ? '' : 'DEV · ') ?>;

                function noticeText() {
                    if (!(state.session && state.session.open)) return null;
                    var stage = state.stage;
                    return noticePrefix + noticeLine(stage);
                }

                function noticeLine(stage) {
                    var dot = stage.job === 'Uber' ? '🔴' : (stage.job === 'Apex' ? '🔵' : '🟠');
                    var line = '🟠 BETWEEN JOBS';
                    if (stage.code === 'loaded') line = dot + ' ' + stage.job.toUpperCase() + ' · PASSENGER ON BOARD';
                    if (stage.code === 'to_pickup') line = dot + ' ' + stage.job.toUpperCase() + ' · GOING TO PICKUP';
                    // Paused Apex trips stay in sight: "· ⏸️ APEX", or "· ⏸️ 2 APEX" for more than one
                    var paused = state.paused || [];
                    if (paused.length) line += ' · ⏸️ ' + (paused.length > 1 ? paused.length + ' ' : '') + 'APEX';
                    return line;
                }

                /** Small status bar icon: outline circle going to a pickup, solid circle passenger on board */
                function noticeBadge(stage) {
                    if (stage.code === 'loaded' || stage.code === 'to_pickup') {
                        return badgeBase + stage.job.toLowerCase() + (stage.code === 'loaded' ? '-on' : '-go') + '.png';
                    }
                    return badgeBase + 'between.png';
                }

                function updateNotice() {
                    if (!('serviceWorker' in navigator) || !window.Notification || Notification.permission !== 'granted') return;
                    var text = noticeText();
                    if (text === lastNotice) return;
                    lastNotice = text;
                    navigator.serviceWorker.register(swUrl).then(function () {
                        return navigator.serviceWorker.ready;
                    }).then(function (registration) {
                        if (text === null) {
                            return registration.getNotifications({ tag: 'gps-state' }).then(function (list) {
                                list.forEach(function (n) { n.close(); });
                            });
                        }
                        return registration.showNotification(text, {
                            tag: 'gps-state', silent: true, requireInteraction: true, renotify: false,
                            icon: iconUrl, badge: noticeBadge(state.stage), data: { url: logUrl }
                        });
                    }).catch(function (error) {
                        lastNotice = undefined;
                        if (window.logJsError) window.logJsError('warning', 'GPS state notification failed', { error: String(error) });
                    });
                }

                /** Ask for notification permission on the first button press (needs a tap), then show the notice */
                function askNoticePermission() {
                    if (window.Notification && Notification.permission === 'default') {
                        Notification.requestPermission().then(updateNotice);
                    }
                }

                function pad(n) { return (n < 10 ? '0' : '') + n; }

                /** "2026-11-26 14:05:09" -> "14:05:09" */
                function timeOf(value) { return value.substring(11, 19); }

                function hourMinute(value) { return value.substring(11, 16); }

                function minutesText(minutes) {
                    if (minutes < 60) return minutes + ' min';
                    return Math.floor(minutes / 60) + ' h ' + pad(minutes % 60) + ' min';
                }

                function ageText(seconds) {
                    if (seconds < 60) return 'just now';
                    return minutesText(Math.floor(seconds / 60)) + ' ago';
                }

                function showMessage(text, ok) {
                    var box = $('#gpsMessage').empty();
                    if (text) box.append($('<div>').addClass(ok ? 'success-message' : 'error-message').text(text));
                }

                function render() {
                    var session = state.session;
                    var logging = !!(session && session.open);

                    // State line
                    // Coloured like the job (Uber red, Apex blue, between jobs orange), so it reads at a glance
                    var stateBox = $('#gpsState').empty().attr('class', 'at-gps-state at-gps-state-' + state.stage.code
                        + (logging && state.stage.job ? ' at-gps-state-' + state.stage.job.toLowerCase() : ''));
                    if (logging) {
                        stateBox.append($('<strong>').text(state.stage.text));
                        stateBox.append($('<span>').addClass('at-gps-since').text(' since ' + timeOf(state.stage.since).substring(0, 5)));
                        (state.paused || []).forEach(function (job) {
                            stateBox.append($('<div>').addClass('at-gps-paused').text(
                                '⏸️ ' + job.job + ' trip from ' + hourMinute(job.started_at) + ' paused since ' + hourMinute(job.paused_at)
                                + ' (' + job.step_text + ')'));
                        });
                    } else {
                        stateBox.append($('<strong>').text('Not logging'));
                    }

                    // One Resume button per paused Apex trip, named by the time the trip started
                    var resumeBox = $('#gpsResume').empty();
                    var pausedJobs = logging ? (state.paused || []) : [];
                    pausedJobs.forEach(function (job) {
                        resumeBox.append($('<button type="button" class="page-action-btn at-gps-btn at-gps-resume">')
                            .text('▶️ Resume ' + job.job + ' ' + hourMinute(job.started_at))
                            .prop('disabled', busy)
                            .on('click', function () { send('resume', { job: job.id }); }));
                    });
                    resumeBox.prop('hidden', !pausedJobs.length);
                    // Only after Apex pickup, with the passenger on board
                    $('#gpsPause').prop('hidden', !(logging && state.stage.job === 'Apex' && state.stage.code === 'loaded'));

                    // Last upload from the phone, and the newest GPS point. The point stops moving while the car
                    // is parked (GPSLogger records nothing then), so only a late upload is a warning.
                    var fresh = $('#gpsFresh').empty();
                    var upload = $('<div>');
                    if (state.last_upload_at === null) {
                        upload.text('Last upload from the phone: none in the inbox.');
                    } else {
                        var uploadAge = Math.max(0, state.now - state.last_upload_at);
                        upload.text('Last upload from the phone: ' + ageText(uploadAge));
                        if (logging && uploadAge > UPLOAD_LATE_SECONDS) {
                            upload.addClass('at-gps-fresh-old').append(' ⚠️ Check that GPSLogger is running and uploading.');
                        }
                    }
                    fresh.append(upload);
                    var point = $('<div>');
                    if (state.last_point_at === null) {
                        point.text('Latest GPS point: none imported yet.');
                    } else {
                        point.text('Latest GPS point: ' + ageText(Math.max(0, state.now - state.last_point_at))
                            + ' (none are recorded while parked)');
                    }
                    fresh.append(point);

                    // Buttons
                    $('[data-press]').each(function () {
                        var type = $(this).data('press');
                        var disabled = busy || (type === 'start' ? logging : !logging);
                        $(this).prop('disabled', disabled);
                    });
                    $('#gpsUndo').prop('disabled', busy || !state.can_undo);

                    renderEvents();
                    updateNotice();
                }

                /** Compact list of notices, newest first, the same on every screen size */
                function renderEvents() {
                    var box = $('#gpsEvents').empty();
                    if (!state.session || !state.events.length) {
                        box.append($('<p>').addClass('at-update-empty').text('No events yet.'));
                        $('#gpsEventsTitle').text('Events');
                        return;
                    }
                    $('#gpsEventsTitle').text(state.session.open ? 'Events of this session' : 'Events of the last session');

                    var list = $('<div>').addClass('at-gps-events');
                    var firstDate = state.events[0].time.substring(0, 10);

                    // Newest first, so the latest press is at the top while driving
                    var events = state.events.slice().reverse();
                    $.each(events, function (index, ev) {
                        var row = $('<div>').addClass('at-gps-event').toggleClass('at-gps-auto', ev.auto);
                        var date = ev.time.substring(0, 10);

                        if (editingId === ev.id) {
                            var input = $('<input type="datetime-local" step="60" class="at-gps-time-input">')
                                .val(ev.time.replace(' ', 'T').substring(0, 16));
                            row.addClass('at-gps-event-editing')
                                .append($('<span>').addClass('at-gps-event-label').text(ev.label))
                                .append(input)
                                .append($('<span>').addClass('at-gps-event-tools')
                                    .append($('<button type="button" class="page-action-btn save at-gps-small">').text('Save').on('click', function () {
                                        send('edit_time', { event_id: ev.id, time: input.val() }, function () { editingId = null; });
                                    }))
                                    .append($('<button type="button" class="page-action-btn back at-gps-small">').text('Cancel').on('click', function () {
                                        editingId = null;
                                        render();
                                    })));
                        } else {
                            row.append($('<span>').addClass('at-gps-event-time').attr('title', date)
                                .text((date !== firstDate ? date.substring(5) + ' ' : '') + timeOf(ev.time)));
                            var label = $('<span>').addClass('at-gps-event-label').text(ev.label);
                            if (ev.auto) label.append($('<span>').addClass('at-gps-tag').text('filled in'));
                            if (ev.has_location) label.append($('<span>').addClass('at-gps-tag at-gps-tag-pos').text('📍'));
                            var tools = $('<span>').addClass('at-gps-event-tools');
                            if (ev.editable) {
                                tools.append($('<button type="button" class="at-gps-icon" title="Change time">✏️</button>').on('click', function () {
                                    editingId = ev.id;
                                    render();
                                }));
                            }
                            if (ev.switchable) {
                                var other = /_uber$/.test(ev.type) ? 'Apex' : 'Uber';
                                tools.append($('<button type="button" class="at-gps-icon">⇄</button>').attr('title', 'Switch to ' + other).on('click', async function () {
                                    if (await askConfirm('Change "' + ev.label + '" to ' + other + '? Its time stays the same.', 'Change', 'confirm')) {
                                        send('switch_job', { event_id: ev.id });
                                    }
                                }));
                            }
                            if (ev.deletable) {
                                tools.append($('<button type="button" class="at-gps-icon" title="Delete">🗑️</button>').on('click', async function () {
                                    if (await askConfirm('Delete "' + ev.label + '" and the steps filled in for it?', 'Delete', 'delete')) {
                                        send('delete', { event_id: ev.id });
                                    }
                                }));
                            }
                            row.append(label).append(tools);
                        }
                        list.append(row);
                    });
                    box.append(list);
                }

                /** Ask for the phone position and attach it to the press. A refusal or a timeout is fine. */
                function capturePosition(eventId) {
                    if (!eventId || !navigator.geolocation) return;
                    navigator.geolocation.getCurrentPosition(function (position) {
                        $.ajax({
                            type: 'POST',
                            url: apiUrl + '?action=location',
                            data: {
                                csrf: csrf,
                                event_id: eventId,
                                lat: position.coords.latitude,
                                lon: position.coords.longitude,
                                acc: position.coords.accuracy
                            },
                            dataType: 'json',
                            success: function (response) {
                                if (response.state && !busy) {
                                    state = response.state;
                                    render();
                                }
                            }
                        });
                    }, function () { /* position denied or not found in time: the press is already saved */ },
                        { enableHighAccuracy: true, timeout: 8000, maximumAge: 15000 });
                }

                function send(action, data, beforeRender) {
                    if (busy) return;
                    busy = true;
                    render();
                    $.ajax({
                        type: 'POST',
                        url: apiUrl + '?action=' + action,
                        data: $.extend({ csrf: csrf }, data || {}),
                        dataType: 'json',
                        success: function (response) {
                            if (response.state) state = response.state;
                            if (beforeRender && response.success) beforeRender();
                            if (action !== 'state') showMessage(response.message, response.success);
                            busy = false;
                            render();
                            if ((action === 'press' || action === 'resume') && response.success && response.event_id) {
                                capturePosition(response.event_id);
                            }
                        },
                        error: function (xhr) {
                            var message = '❌ Request failed. Please reload and try again.';
                            try {
                                var body = JSON.parse(xhr.responseText);
                                if (body && body.message) message = body.message;
                            } catch (ignore) { }
                            showMessage(message, false);
                            busy = false;
                            render();
                        }
                    });
                }

                $('[data-press]').on('click', async function () {
                    var type = $(this).data('press');
                    askNoticePermission();
                    if (type === 'start' && !await askConfirm('Is GPSLogger running?', 'Yes, start', 'save', 'Not yet')) return;
                    if (type === 'end' && !(await confirmEnd())) return;
                    if (askSwitch(type)) return;
                    send('press', { type: type });
                });

                var JOB_NAMES = { uber: 'Uber', apex: 'Apex' };
                var JOB_CLASSES = { uber: 'at-gps-uber', apex: 'edit' };
                var JOB_DOTS = { uber: '🔴', apex: '🔵' };

                /**
                 * Going to a pickup and a button of the other job pressed: ask whether the go to pickup was for the wrong
                 * job (switch it) or the job is cancelled. Returns true when the box is shown and the press waits for it.
                 */
                function askSwitch(type) {
                    var match = /^(go|pickup|drop)_(uber|apex)$/.exec(type);
                    var stage = state.stage;
                    if (!match || stage.code !== 'to_pickup' || !stage.job || stage.job.toLowerCase() === match[2]) return false;
                    var oldJob = stage.job.toLowerCase(), newJob = match[2];
                    $('#gpsSwitchTitle').text('You are going to an ' + JOB_NAMES[oldJob] + ' pickup.');
                    $('#gpsSwitchYes').attr('class', 'page-action-btn at-gps-btn ' + JOB_CLASSES[newJob])
                        .text(JOB_DOTS[newJob] + ' It was ' + JOB_NAMES[newJob] + ': change it')
                        .off('click').on('click', function () {
                            $('#gpsSwitchBox').prop('hidden', true);
                            send('press', { type: type, switch: '1' });
                        });
                    $('#gpsSwitchCancelJob').attr('class', 'page-action-btn at-gps-btn ' + JOB_CLASSES[oldJob])
                        .text(JOB_DOTS[oldJob] + ' Cancel the ' + JOB_NAMES[oldJob] + ' job')
                        .off('click').on('click', function () {
                            $('#gpsSwitchBox').prop('hidden', true);
                            send('press', { type: type });
                        });
                    $('#gpsSwitchBox').prop('hidden', false)[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
                    return true;
                }

                $('#gpsSwitchBack').on('click', function () {
                    $('#gpsSwitchBox').prop('hidden', true);
                });

                /** Ask before End logging closes a job that is still running. Answers true when logging may end. */
                function confirmEnd() {
                    var stage = state.stage;
                    if (stage.code === 'loaded') {
                        return askConfirm(stage.job + ' passenger on board. End logging will mark the ' + stage.job + ' drop off now.',
                            'Drop off and end', 'delete', 'Keep logging');
                    }
                    if (stage.code === 'to_pickup') {
                        return askConfirm('Going to ' + stage.job + ' pickup. End logging will count this job as cancelled.',
                            'Cancel the job and end', 'delete', 'Keep logging');
                    }
                    return Promise.resolve(true);
                }

                $('#gpsUndo').on('click', async function () {
                    if (state.session && !state.session.open && !await askConfirm('Reopen the session that was ended?', 'Reopen', 'confirm')) return;
                    send('undo');
                });

                render();
            });
        </script>
    <?php endif; ?>
</div>

<?php include ROOT_DIR . '/includes/footer.php'; ?>
