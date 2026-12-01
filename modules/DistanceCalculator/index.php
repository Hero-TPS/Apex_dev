<?php
/**
 * modules/DistanceCalculator/index.php
 * Trip Distance Calculator — multi-stop route planning
 * @version 1.7.0 — Each leg is checked as soon as both of its addresses are entered (live note under the
 *          address, no need to press Calculate first), using the same rules as booking distances:
 *          a Google place picked from the suggestions is used exactly, a saved destination name uses
 *          its saved location, anything else is used as typed (calculateResolvedLegDistance()).
 *          Live checks go to services/api/locations.php?action=check_leg.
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

        // Calculate each leg (same rules as the live check and as booking distances)
        for ($i = 0; $i < count($allStops) - 1; $i++) {
            $origin = $allStops[$i]['text'];
            $destination = $allStops[$i + 1]['text'];

            $result = calculateResolvedLegDistance($pdo, null, $origin, $destination, $allStops[$i]['place_id'], $allStops[$i + 1]['place_id']);
            $check = distanceCheckMessage($result, $origin, $destination, $warningKm, '');

            if ($result['status'] !== 'ok' || $result['km'] === null) {
                $legs[] = [
                    'from'    => $origin,
                    'to'      => $destination,
                    'status'  => 'error',
                    'message' => $check['message'],
                ];
            } else {
                $legs[] = [
                    'from'     => $origin,
                    'to'       => $destination,
                    'km'       => $result['km'],
                    'minutes'  => $result['minutes'],
                    'warning'  => $check['level'] === 'warn' ? $check['message'] : '',
                    'status'   => 'ok',
                ];

                $totalKm += $result['km'];
                $totalMinutes += (int) $result['minutes'];
            }
        }
    }
}
?>

<div class="at-distcalc-wrapper">
    <form method="post" id="distCalcForm">
        <!-- Start Address -->
        <div class="form-group">
            <label for="start_address">Start Address <span class="required">*</span></label>
            <input type="text" id="start_address" name="start_address" class="at-distcalc-point" autocomplete="off"
                   placeholder="e.g., 123 Main Street, Cape Town" 
                   value="<?= htmlspecialchars($_POST['start_address'] ?? '') ?>" 
                   required>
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
            <input type="text" id="final_destination" name="final_destination" class="at-distcalc-point" autocomplete="off"
                   placeholder="e.g., 456 Beach Road, Gordon's Bay" 
                   value="<?= htmlspecialchars($_POST['final_destination'] ?? '') ?>" 
                   required>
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

    <?php if (!empty($legs)): ?>
        <div class="at-distcalc-results">
            <h3>📍 Route Breakdown</h3>
            <table class="bookings-table">
                <thead>
                    <tr>
                        <th>From</th>
                        <th>To</th>
                        <th>Distance</th>
                        <th>Time</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($legs as $leg): ?>
                        <tr class="<?= $leg['status'] === 'error' ? 'at-distcalc-leg-error' : 'at-distcalc-leg-ok' ?>">
                            <td><?= htmlspecialchars($leg['from']) ?></td>
                            <td><?= htmlspecialchars($leg['to']) ?></td>
                            <td>
                                <?php if ($leg['status'] === 'ok'): ?>
                                    <?= number_format($leg['km'], 1) ?> km
                                    <?php if ($leg['warning'] !== ''): ?>
                                        <br><span class="at-distcalc-warn-badge"><?= htmlspecialchars($leg['warning']) ?></span>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="at-distcalc-error-badge"><?= htmlspecialchars($leg['message']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($leg['status'] === 'ok'): ?>
                                    <?= $leg['minutes'] !== null ? '~' . (int) $leg['minutes'] . ' min' : '—' ?>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>

<?php if ($totalKm > 0): ?>
    <div class="at-distcalc-totals">
        <div class="at-distcalc-total-item">
            <strong>Total Distance:</strong>
            <span><?= number_format($totalKm, 1) ?> km</span>
        </div>
        <div class="at-distcalc-total-item">
            <strong>Total Driving Time:</strong>
            <span>~<?= $totalMinutes ?> minutes</span>
        </div>
        <?php
            $ratePerKm = (float) getSystemVariable($pdo, 'rate_per_km');
            if ($ratePerKm > 0) {
                $estimatedCost = $totalKm * $ratePerKm;
        ?>
        <div class="at-distcalc-total-item">
            <strong>Estimated Cost (@ R<?= number_format($ratePerKm, 2) ?>/km):</strong>
            <span>R<?= number_format($estimatedCost, 2) ?></span>
        </div>
        <?php } ?>
    </div>
<?php endif; ?>
            
        </div>
    <?php endif; ?>
</div>

<script src="<?= BASE_URL ?>/assets/js/address-check.js"></script>
<script>
$(document).ready(function () {
    var api = '<?= BASE_URL ?>/services/api/locations.php';
    // Stops entered before the page was submitted, with the Google place picked for each (if any)
    var previousStops = <?= json_encode(array_map(fn($s) => ['text' => $s['text'], 'place_id' => $s['place_id'] ?? ''], $stopsWithIds ?? []), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var container = $('#at-distcalc-stops-container');
    var cache = {};      // leg key → server answer, so unchanged legs are not asked again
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
                $note: $wrap.find('.at-distcalc-note')
            };
        });
    }

    // Check each leg as soon as both of its addresses are entered. The note for a leg sits under its end
    // address; empty stops are skipped, like Calculate Route does.
    function checkLegs() {
        var mySeq = ++seq;
        var all = points();
        var filled = all.filter(function (p) { return p.text !== ''; });
        all.forEach(function (p) { if (p.text === '') { AtAddress.showNote(p.$note, '', ''); } });
        AtAddress.showNote(filled.length ? filled[0].$note : $(), '', '');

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
                        if (mySeq !== seq) { return; }
                        AtAddress.showNote(to.$note, res.level || 'info', res.message || '');
                    },
                    error: function (xhr) {
                        if (mySeq !== seq) { return; }
                        AtAddress.showNote(to.$note, 'warn', 'The distance check could not be completed.');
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
                    '<input type="text" name="stops[]" class="at-distcalc-stop-input at-distcalc-point" autocomplete="off">' +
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

    // After Calculate Route the results table shows the legs; before that, check whatever is already filled in
    <?php if (empty($legs)): ?>
    checkLegs();
    <?php endif; ?>
});
</script>

<?php include ROOT_DIR . '/includes/footer.php'; ?>
