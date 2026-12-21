<?php
/**
 * modules/DistanceCalculator/index.php
 * Trip Distance Calculator — multi-stop route planning
 * @version 1.7.0 — Each leg is checked as soon as both of its addresses are entered (live note under the
 *          address, no need to press Calculate first), using the same rules as booking distances:
 *          a Google place picked from the suggestions is used exactly, a saved destination name uses
 *          its saved location, anything else is used as typed (calculateResolvedLegDistance()).
 *          Live checks go to services/api/locations.php?action=check_leg.
 * @version 1.8.0 — Route map (assets/js/trip-map.js): every address gets a letter pin (A, B, C…), the map
 *          under Calculate Route draws the driving route as soon as legs are checked, and the results are
 *          compact leg rows; tapping a row (or a leg on the map) highlights that leg. Calculate Route hands
 *          its checked legs to the page, so nothing is asked of Google twice.
 * @version 1.8.1 — After Calculate Route the result rows and totals follow live edits of the addresses,
 *          rebuilt by the page script from the same leg answers as the notes and the map.
 */

$page_title = 'Trip Distance Calculator';
$page_subtitle = 'Calculate distance and time for multi-stop routes';
$show_breadcrumb = true;

require_once __DIR__ . '/../../config.php';
require_once ROOT_DIR . '/includes/auth.php';
require_once ROOT_DIR . '/includes/helpers.php';

$breadcrumb = buildBreadcrumb([
    ['label' => 'Location Services'],
    ['label' => 'Trip Distance Calculator'],
]);
include ROOT_DIR . '/includes/header.php';

$legs = [];
$totalKm = 0.0;
$totalMinutes = 0;
$error = null;
$checkedLegs = [];

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Collect and validate stops
    $start = trim($_POST['start_address'] ?? '');
    $final = trim($_POST['final_destination'] ?? '');
    // Stops keep their picked Google place (if any); empty stops are dropped
    $stopPlaceIds = (array) ($_POST['stop_place_ids'] ?? []);
    $stopsWithIds = [];
    foreach ((array) ($_POST['stops'] ?? []) as $i => $text) {
        $text = trim((string) $text);
        if ($text !== '') {
            $stopsWithIds[] = ['text' => $text, 'place_id' => cleanGooglePlaceId($stopPlaceIds[$i] ?? '')];
        }
    }

    // Validate we have at least start and final destination
    if (empty($start) || empty($final)) {
        $error = 'Start address and final destination are required.';
    } elseif (GOOGLE_API_KEY === 'YOUR_GOOGLE_API_KEY_HERE') {
        $error = 'Google API key not configured. Please check config.php.';
    } else {
        // Build full route: start → stops[] → final, each with its picked Google place (if any)
        $allStops = array_merge(
            [['text' => $start, 'place_id' => cleanGooglePlaceId($_POST['start_place_id'] ?? '')]],
            $stopsWithIds,
            [['text' => $final, 'place_id' => cleanGooglePlaceId($_POST['final_place_id'] ?? '')]]
        );
        $warningKm = getDistanceWarningKm($pdo);

        // Check each leg (same rules as the live check and as booking distances). The answers are also handed
        // to the page script, keyed like its own leg cache, so the notes and the map need no second lookup.
        for ($i = 0; $i < count($allStops) - 1; $i++) {
            $from = $allStops[$i];
            $to   = $allStops[$i + 1];
            $check = tripLegCheck($pdo, $from['text'], $to['text'], $from['place_id'], $to['place_id'], $warningKm);
            $checkedLegs[$from['text'] . '|' . ($from['place_id'] ?? '') . '|' . $to['text'] . '|' . ($to['place_id'] ?? '')] = $check;

            $ok = $check['km'] !== null;
            $legs[] = [
                'from'    => $from['text'],
                'to'      => $to['text'],
                'status'  => $ok ? 'ok' : 'error',
                'km'      => $check['km'],
                'minutes' => $check['minutes'],
                'message' => $check['message'],
            ];
            if ($ok) {
                $totalKm += $check['km'];
                $totalMinutes += (int) $check['minutes'];
            }
        }
    }
}

// Hours and minutes for the totals row, e.g. "1 h 38" or "46 min"
$formatMinutes = fn(int $m): string => $m >= 60 ? intdiv($m, 60) . ' h ' . str_pad((string) ($m % 60), 2, '0', STR_PAD_LEFT) : $m . ' min';
?>

<div class="at-distcalc-wrapper">
    <form method="post" id="distCalcForm">
        <!-- Start Address -->
        <div class="form-group">
            <label for="start_address">Start Address <span class="required">*</span></label>
            <div class="at-distcalc-input-wrap">
                <span class="at-map-pin" hidden></span>
                <input type="text" id="start_address" name="start_address" class="at-distcalc-point" autocomplete="off"
                       placeholder="e.g., 123 Main Street, Cape Town"
                       value="<?= htmlspecialchars($_POST['start_address'] ?? '') ?>"
                       required>
            </div>
            <input type="hidden" name="start_place_id" class="at-distcalc-place-id" value="<?= htmlspecialchars(cleanGooglePlaceId($_POST['start_place_id'] ?? '') ?? '') ?>">
            <div class="at-addr-note at-distcalc-note"></div>
        </div>

        <!-- Dynamic Stops -->
        <div class="form-group">
            <label>Stops (Optional)</label>
            <div id="at-distcalc-stops-container" class="at-distcalc-stops-container">
                <!-- Stops will be inserted here via JavaScript -->
            </div>
            <button type="button" id="at-distcalc-add-stop-btn" class="at-distcalc-add-btn">+ Add Stop</button>
        </div>

        <!-- Final Destination -->
        <div class="form-group">
            <label for="final_destination">Final Destination <span class="required">*</span></label>
            <div class="at-distcalc-input-wrap">
                <span class="at-map-pin" hidden></span>
                <input type="text" id="final_destination" name="final_destination" class="at-distcalc-point" autocomplete="off"
                       placeholder="e.g., 456 Beach Road, Gordon's Bay"
                       value="<?= htmlspecialchars($_POST['final_destination'] ?? '') ?>"
                       required>
            </div>
            <input type="hidden" name="final_place_id" class="at-distcalc-place-id" value="<?= htmlspecialchars(cleanGooglePlaceId($_POST['final_place_id'] ?? '') ?? '') ?>">
            <div class="at-addr-note at-distcalc-note"></div>
        </div>

        <button type="submit" class="btn">🔍 Calculate Route</button>
    </form>

    <?php if ($error): ?>
        <div class="error-message">
            <?= htmlspecialchars($error) ?>
        </div>
    <?php endif; ?>

    <!-- Route map: shown once at least one leg has a route (assets/js/trip-map.js) -->
    <div id="at-distcalc-map" class="at-trip-map" hidden></div>

    <?php if (!empty($legs)): ?>
        <div class="at-distcalc-results">
            <div class="at-distcalc-legs">
                <?php foreach ($legs as $i => $leg): ?>
                    <div class="at-distcalc-leg<?= $leg['status'] === 'error' ? ' at-distcalc-leg-error' : '' ?>" data-leg="<?= (int) $i ?>">
                        <div class="at-distcalc-leg-name">
                            <?= e(chr(65 + min($i, 25)) . ' → ' . chr(65 + min($i + 1, 25))) ?>
                            <small><?= e($leg['from'] . ' → ' . $leg['to']) ?></small>
                        </div>
                        <div class="at-distcalc-leg-nums">
                            <?php if ($leg['status'] === 'ok'): ?>
                                <?= number_format($leg['km'], 1) ?> km<?= $leg['minutes'] !== null ? ' · ' . (int) $leg['minutes'] . ' min' : '' ?>
                            <?php endif; ?>
                        </div>
                        <?php if ($leg['status'] === 'error' || strpos($leg['message'], '⚠️') === 0): ?>
                            <div class="<?= $leg['status'] === 'error' ? 'at-distcalc-error-badge' : 'at-distcalc-warn-badge' ?>"><?= e($leg['message']) ?></div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>

                <?php if ($totalKm > 0): ?>
                    <div class="at-distcalc-leg at-distcalc-leg-total">
                        <div class="at-distcalc-leg-name">Total</div>
                        <div class="at-distcalc-leg-nums"><?= number_format($totalKm, 1) ?> km · <?= e($formatMinutes($totalMinutes)) ?></div>
                    </div>
                    <?php $ratePerKm = (float) getSystemVariable($pdo, 'rate_per_km'); ?>
                    <?php if ($ratePerKm > 0): ?>
                        <div class="at-distcalc-leg at-distcalc-leg-total">
                            <div class="at-distcalc-leg-name">Estimated cost<small>@ R<?= number_format($ratePerKm, 2) ?>/km</small></div>
                            <div class="at-distcalc-leg-nums">R<?= number_format($totalKm * $ratePerKm, 2) ?></div>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</div>

<script src=\"<?= assetUrl('/assets/js/address-check.js') ?>\"></script>
<script src=\"<?= assetUrl('/assets/js/trip-map.js') ?>\"></script>
<script>
$(document).ready(function () {
    var api = '<?= BASE_URL ?>/services/api/locations.php';
    // Stops entered before the page was submitted, with the Google place picked for each (if any)
    var previousStops = <?= json_encode(array_map(fn($s) => ['text' => $s['text'], 'place_id' => $s['place_id'] ?? ''], $stopsWithIds ?? []), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var container = $('#at-distcalc-stops-container');
    // leg key → server answer, so unchanged legs are not asked again. Starts with the legs Calculate Route checked.
    var cache = <?= json_encode((object) $checkedLegs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var $legs = $('.at-distcalc-legs');   // the result rows, only there after Calculate Route
    var ratePerKm = <?= json_encode((float) getSystemVariable($pdo, 'rate_per_km')) ?>;
    var selected = -1;
    var shown = {};      // leg key → last answer for this page view, failed ones included (for the result rows)
    var tripMap = AtTripMap.create(document.getElementById('at-distcalc-map'), {
        onLegClick: function (i) { selectRow(i); }
    });
    var timer = null;
    var seq = 0;

    AtAddress.init('<?= e(GOOGLE_MAPS_BROWSER_KEY) ?>');

    // Every address field in route order: start, stops (top to bottom), final destination
    function points() {
        return $('#start_address, #at-distcalc-stops-container .at-distcalc-point, #final_destination').toArray().map(function (el) {
            var $wrap = $(el).closest('.form-group, .at-distcalc-stop-field');
            return {
                text: $.trim(el.value),
                placeId: $wrap.find('.at-distcalc-place-id').val() || '',
                $note: $wrap.find('.at-distcalc-note'),
                $pin: $wrap.find('.at-map-pin')
            };
        });
    }

    // Check each leg as soon as both of its addresses are entered. The note for a leg sits under its end
    // address; empty stops are skipped, like Calculate Route does.
    function checkLegs() {
        var mySeq = ++seq;
        var all = points();
        var filled = all.filter(function (p) { return p.text !== ''; });
        all.forEach(function (p) { if (p.text === '') { AtAddress.showNote(p.$note, '', ''); p.$pin.prop('hidden', true); } });
        AtAddress.showNote(filled.length ? filled[0].$note : $(), '', '');

        // Letter pins in route order, matching the map; empty stops get none
        filled.forEach(function (p, i) {
            p.$pin.text(AtTripMap.letter(i)).css('background', AtTripMap.colour(i, filled.length)).prop('hidden', false);
        });

        // Redraw the map from whatever legs are known so far; each answer that arrives redraws it again
        var keys = [];
        for (var k = 1; k < filled.length; k++) {
            keys.push(filled[k - 1].text + '|' + filled[k - 1].placeId + '|' + filled[k].text + '|' + filled[k].placeId);
        }
        function redraw() {
            if (mySeq !== seq) { return; }
            tripMap.setLegs(keys.map(function (key) { return cache[key] ? (cache[key].polyline || null) : null; }));
            selected = -1;   // the map has just been redrawn without a highlighted leg
            renderRows(filled, keys);
        }
        redraw();

        for (var i = 1; i < filled.length; i++) {
            (function (from, to) {
                var key = from.text + '|' + from.placeId + '|' + to.text + '|' + to.placeId;
                if (cache[key]) {
                    AtAddress.showNote(to.$note, cache[key].level, cache[key].message);
                    return;
                }
                AtAddress.showNote(to.$note, 'info', 'Checking distance…');
                $.ajax({
                    type: 'GET',
                    url: api,
                    data: { action: 'check_leg', from: from.text, to: to.text, from_place_id: from.placeId, to_place_id: to.placeId },
                    dataType: 'json',
                    global: false,
                    success: function (res) {
                        if (res && res.success && res.level !== 'fail') { cache[key] = res; }
                        shown[key] = res || {};
                        if (mySeq !== seq) { return; }
                        AtAddress.showNote(to.$note, res.level || 'info', res.message || '');
                        redraw();
                    },
                    error: function (xhr) {
                        shown[key] = { level: 'warn', message: 'The distance check could not be completed.', km: null };
                        if (mySeq !== seq) { return; }
                        AtAddress.showNote(to.$note, 'warn', 'The distance check could not be completed.');
                        redraw();
                        if (window.logJsError) {
                            window.logJsError('WARNING', 'Distance calculator leg check failed', { status: xhr.status, page_url: window.location.href });
                        }
                    }
                });
            })(filled[i - 1], filled[i]);
        }
    }

    function schedule() {
        clearTimeout(timer);
        timer = setTimeout(checkLegs, 700);
    }

    // Google suggestions on one address field. Picking one stores that exact place; typing afterwards clears it.
    function wire(input) {
        var $wrap = $(input).closest('.form-group, .at-distcalc-stop-field');
        var $pid = $wrap.find('.at-distcalc-place-id');
        AtAddress.attachSearch(input, function (p) {
            $pid.val(p.placeId);
            input.value = p.address;
            clearTimeout(timer);
            checkLegs();
        });
        $(input).on('input', function () {
            $pid.val('');
            schedule();
        });
    }

    function addStopRow(value, placeId) {
        var index = container.find('.at-distcalc-stop-row').length;
        var row = $(
            '<div class="at-distcalc-stop-row">' +
                '<div class="at-distcalc-stop-field">' +
                    '<div class="at-distcalc-input-wrap"><span class="at-map-pin" hidden></span>' +
                        '<input type="text" name="stops[]" class="at-distcalc-stop-input at-distcalc-point" autocomplete="off">' +
                    '</div>' +
                    '<input type="hidden" name="stop_place_ids[]" class="at-distcalc-place-id">' +
                    '<div class="at-addr-note at-distcalc-note"></div>' +
                '</div>' +
                '<button type="button" class="at-distcalc-remove-stop-btn">Remove</button>' +
            '</div>'
        );
        row.find('.at-distcalc-stop-input').attr('placeholder', 'Stop ' + (index + 1) + ' (optional)').val(value || '');
        row.find('.at-distcalc-place-id').val(placeId || '');
        container.append(row);

        row.find('.at-distcalc-remove-stop-btn').on('click', function (e) {
            e.preventDefault();
            row.remove();
            schedule();
        });
        wire(row.find('.at-distcalc-stop-input')[0]);
    }

    $('#at-distcalc-add-stop-btn').on('click', function (e) {
        e.preventDefault();
        addStopRow('', '');
    });

    wire(document.getElementById('start_address'));
    wire(document.getElementById('final_destination'));
    previousStops.forEach(function (s) { addStopRow(s.text, s.place_id); });

    function esc(t) { return $('<div>').text(t == null ? '' : String(t)).html(); }
    function formatMinutes(m) {
        return m >= 60 ? Math.floor(m / 60) + ' h ' + String(m % 60).padStart(2, '0') : m + ' min';
    }

    // Rebuild the result rows from the current addresses, so they follow every edit after Calculate Route.
    // A leg still being checked shows "Checking…"; the totals count only the legs that have a distance.
    function renderRows(filled, keys) {
        if (!$legs.length) { return; }
        if (selected >= keys.length) { selected = -1; }
        var html = '', totalKm = 0, totalMin = 0, anyKm = false;
        keys.forEach(function (key, i) {
            var res = cache[key] || shown[key];
            var ok = res && res.km !== null && res.km !== undefined;
            var cls = 'at-distcalc-leg' + (res && !ok && res.level === 'fail' ? ' at-distcalc-leg-error' : '') + (i === selected ? ' at-distcalc-leg-selected' : '');
            var nums = ok ? Number(res.km).toFixed(1) + ' km' + (res.minutes !== null ? ' · ' + res.minutes + ' min' : '') : (res ? '' : 'Checking…');
            html += '<div class="' + cls + '" data-leg="' + i + '">' +
                '<div class="at-distcalc-leg-name">' + AtTripMap.letter(i) + ' → ' + AtTripMap.letter(i + 1) +
                    '<small>' + esc(filled[i].text + ' → ' + filled[i + 1].text) + '</small></div>' +
                '<div class="at-distcalc-leg-nums">' + esc(nums) + '</div>';
            if (res && (res.level === 'fail' || res.level === 'warn')) {
                html += '<div class="' + (res.level === 'fail' ? 'at-distcalc-error-badge' : 'at-distcalc-warn-badge') + '">' + esc(res.message) + '</div>';
            }
            html += '</div>';
            if (ok) { anyKm = true; totalKm += Number(res.km); totalMin += parseInt(res.minutes || 0, 10); }
        });
        if (anyKm) {
            html += '<div class="at-distcalc-leg at-distcalc-leg-total"><div class="at-distcalc-leg-name">Total</div>' +
                '<div class="at-distcalc-leg-nums">' + totalKm.toFixed(1) + ' km · ' + formatMinutes(totalMin) + '</div></div>';
            if (ratePerKm > 0) {
                html += '<div class="at-distcalc-leg at-distcalc-leg-total"><div class="at-distcalc-leg-name">Estimated cost' +
                    '<small>@ R' + ratePerKm.toFixed(2) + '/km</small></div>' +
                    '<div class="at-distcalc-leg-nums">R' + (totalKm * ratePerKm).toFixed(2) + '</div></div>';
            }
        }
        $legs.html(html);
    }

    // Tapping a leg row highlights that leg on the map; tapping it again shows the whole route
    function selectRow(i) {
        selected = i;
        $legs.find('.at-distcalc-leg[data-leg]').removeClass('at-distcalc-leg-selected');
        if (i >= 0) { $legs.find('.at-distcalc-leg[data-leg="' + i + '"]').addClass('at-distcalc-leg-selected'); }
    }
    $legs.on('click', '.at-distcalc-leg[data-leg]', function () {
        var i = $(this).hasClass('at-distcalc-leg-selected') ? -1 : parseInt($(this).data('leg'), 10);
        selectRow(i);
        tripMap.highlight(i);
    });

    // Notes, pins and map for whatever is already filled in (after Calculate Route, straight from its answers)
    checkLegs();
});
</script>

<?php include ROOT_DIR . '/includes/footer.php'; ?>
