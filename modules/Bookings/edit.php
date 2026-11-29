<?php
// modules/Bookings/edit.php
//booking edit
// Shared includes
require_once __DIR__ . '/../../config.php';
require_once ROOT_DIR . '/includes/logger.php';
require_once ROOT_DIR . '/includes/auth.php';
require_once ROOT_DIR . '/includes/helpers.php';
require_once __DIR__ . '/helpers.php';

$page_title = 'Edit Booking';
$page_subtitle = 'Edit Booking';
$show_breadcrumb = true;
$breadcrumb = buildBreadcrumb([
    ['label' => 'Bookings', 'url' => BASE_URL . '/modules/Bookings/'],
    ['label' => 'Edit Booking'],
]);
include ROOT_DIR . '/includes/header.php';

$booking = null;
$error_message = '';

if (isset($_GET['id'])) {
    $bookingId = intval($_GET['id']);
    if ($bookingId > 0) {
        try {
            $booking = getBookingById($pdo, $bookingId);

            if ($booking) {
                $start_t = new DateTime($booking['start_time']);
                $end_t = new DateTime($booking['end_time']);
                $interval = $start_t->diff($end_t);
                $booking['duration'] = $interval->h + ($interval->i / 60);

                // 'cost' is the combined total actually charged (base fare +
                // after-hours surcharge, if any) — used as-is everywhere else
                // (Reports, Financials, WhatsApp message). For the edit form's
                // cost field specifically, we need the base fare on its own:
                // if we fed the combined total back into the field, a repeat
                // save with the after-hours prompt confirmed would add the
                // surcharge a second time on top of the last saved total.
                $booking['base_cost'] = round((float) $booking['cost'] - (float) ($booking['after_hours_charge'] ?? 0), 2);
            } else {
                $error_message = "Booking not found.";
            }

            // Fetch dropdowns
            $contacts = fetchData($pdo, 'contacts', 'name ASC');
            $destinations = fetchColumn($pdo, 'destinations', 'name', 'name ASC');
            $costs = fetchColumn($pdo, 'costs', 'amount', 'amount ASC');
            $durations = fetchColumn($pdo, 'durations', 'hours', 'hours ASC');
            $timeOptions = generateTimeOptions();

            // Fetch active drivers for allocation dropdown
            $driversStmt = $pdo->query("SELECT id, name, phone FROM drivers WHERE active = 1 ORDER BY name ASC");
            $drivers = $driversStmt->fetchAll(PDO::FETCH_ASSOC);

            // Booking fee dropdown: options (0–30), the default (apex_booking_fee_pct system variable) and this booking's current choice
            $feePctOptions = getBookingFeePctOptions();
            $defaultFeePct = getDefaultBookingFeePct($pdo);
            $selectedFeePct = $booking ? getBookingFeePctForForm($booking, $defaultFeePct) : $defaultFeePct;

            // Cape Town Airport pickup reminder — shown as a live hint only; never saved into description
            $airport_pickup_notice = (string) getSystemVariable($pdo, 'airport_pickup_notice');
        } catch (PDOException $e) {
            logError('BOOKINGS', 'Edit form DB error: ' . $e->getMessage());
            $error_message = "Failed to load data.";
        }
    } else {
        $error_message = "Invalid booking ID.";
    }
} else {
    $error_message = "No booking ID provided.";
}
?>

<div class="container">
    <?php if ($booking): ?>
        <form id="editBookingForm">
            <input type="hidden" name="booking_id" value="<?php echo htmlspecialchars($booking['id']); ?>">
            <div class="form-group">
                <label for="contact">Client <span class="required">*</span></label>
                <select id="contact" name="contact_id" required>
                    <?php foreach ($contacts as $contact): ?>
                        <option value="<?php echo $contact['id']; ?>" 
                                data-phone="<?php echo htmlspecialchars($contact['phone']); ?>" 
                                data-address="<?php echo htmlspecialchars($contact['address']); ?>"
                                <?php if ($contact['id'] == $booking['contact_id']) echo 'selected'; ?>>
                                    <?php echo htmlspecialchars($contact['name']); ?><?php echo !empty($contact['is_archived']) ? ' (📦 archived)' : ''; ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <input type="hidden" id="phone" name="phone" value="">

            <div class="form-row">
                <div class="form-group">
                    <label for="date">Trip Date <span class="required">*</span></label>
                    <input type="date" id="date" name="trip_date" required value="<?php echo htmlspecialchars($booking['trip_date']); ?>">
                </div>
                <div class="form-group">
                    <label for="startTime">Start Time <span class="required">*</span></label>
                    <select id="startTime" name="start_time" required>
                        <?php
                        foreach ($timeOptions as $time):
                            $time_24h = date("H:i", strtotime($booking['start_time']));
                            ?>
                            <option value="<?php echo $time; ?>" <?php if ($time == $time_24h) echo 'selected'; ?>>
                                <?php echo $time; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <!-- Duration -->
            <div class="form-group">
                <label for="duration">Duration (hours) <span class="required">*</span></label>
                <select id="duration" name="duration" required>
                    <?php foreach ($durations as $dur): ?>
                        <option value="<?= htmlspecialchars($dur) ?>" 
                                <?= (abs((float) $dur - (float) $booking['duration']) < 0.01) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($dur) ?> hour<?= ($dur != '1' && $dur != '1.0') ? 's' : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <small id="durationAutoHint" class="at-help-text hidden"></small>
            </div>

            <!-- Overlap Warning (soft — never blocks saving) -->
            <div class="form-group hidden" id="overlapWarningGroup">
                <div class="at-overlap-warning" id="overlapWarningBox"></div>
            </div>

            <div class="form-group">
                <label for="pickup">Pickup Location <span class="required">*</span></label>
                <select id="pickup" name="original_pickup" required></select>
            </div>
            <div class="form-group hidden" id="otherPickupGroup">
                <label for="otherPickup">Specify Other Pickup Location</label>
                <input type="text" id="otherPickup" name="other_pickup_location">
            </div>
            <div class="form-group">
                <label for="destination">Destination <span class="required">*</span></label>
                <select id="destination" name="original_destination" required>
                    <?php
                    $isStandardDestination = in_array($booking['original_destination'], $destinations);
                    foreach ($destinations as $dest):
                        ?>
                        <option value="<?php echo htmlspecialchars($dest); ?>" <?php if ($dest == $booking['original_destination']) echo 'selected'; ?>>
                            <?php echo htmlspecialchars($dest); ?>
                        </option>
                    <?php endforeach; ?>
                    <option value="other" <?php if (!$isStandardDestination) echo 'selected'; ?>>Other</option>
                </select>
            </div>
            <div class="form-group <?php if ($isStandardDestination) echo 'hidden'; ?>" id="otherDestinationGroup">
                <label for="otherDestination">Specify Other Destination</label>
                <input type="text" id="otherDestination" name="other_destination">
            </div>
            <div class="at-bk-distance-note" id="distanceNote"></div>
            <!-- Add to destinations list checkbox -->
            <div class="form-group hidden" id="addToDestinationGroup">
                <label>
                    <input type="checkbox" id="addToDestinations" name="add_to_destinations">
                    🔄 Add new destination to list
                </label>
            </div>
            <div class="form-group">
                <label>
                    <input type="checkbox" id="swapLocations" name="swap_locations" <?php if ($booking['was_swapped']) echo 'checked'; ?>>
                    🔄 Swap pickup and destination locations
                </label>
            </div>
            <div class="form-group">
                <label>
                    <input type="checkbox" id="roundTrip" name="round_trip" <?php if (!empty($booking['is_round_trip'])) echo 'checked'; ?>>
                    🔁 Round trip (double the calculated distance)
                </label>
            </div>
            <div class="form-group">
                <label for="cost">Cost <span class="required">*</span></label>
                <select id="cost" name="cost" required>
                    <?php
                    // Compared/selected against the base fare (surcharge excluded)
                    // — see $booking['base_cost'] above — not the combined total.
                    $isStandardCost = in_array($booking['base_cost'], $costs);
                    foreach ($costs as $c):
                        ?>
                        <option value="<?php echo htmlspecialchars($c); ?>" <?php if ($c == $booking['base_cost']) echo 'selected'; ?>>
                            R<?php echo htmlspecialchars(number_format($c, 2)); ?>
                        </option>
                    <?php endforeach; ?>
                    <option value="other" <?php if (!$isStandardCost) echo 'selected'; ?>>Other</option>
                </select>
            </div>
            <div class="form-group <?php if ($isStandardCost) echo 'hidden'; ?>" id="otherCostGroup">
                <label for="otherCost">Specify Other Cost</label>
                <input type="number" id="otherCost" name="other_cost">
            </div>
            <?php
            $isSameDayReturn = !empty($booking['is_same_day_return']);
            $returnTimeValue = !empty($booking['return_pickup_time']) ? substr((string) $booking['return_pickup_time'], 0, 5) : '';
            ?>
            <div class="form-group">
                <label>
                    <input type="checkbox" id="sameDayReturn" name="same_day_return" value="1" <?php if ($isSameDayReturn) echo 'checked'; ?>>
                    ↩️ Same-day round trip (there, wait, and back the same day at a discount)
                </label>
                <small id="sameDayCostHint" class="at-help-text hidden"></small>
            </div>
            <div class="form-group<?= $isSameDayReturn ? '' : ' hidden' ?>" id="returnTimeGroup">
                <label for="returnTime">Return Pickup Time (optional)</label>
                <select id="returnTime" name="return_pickup_time">
                    <option value="">To be confirmed</option>
                    <?php
                    $returnTimeOptions = $timeOptions;
                    if ($returnTimeValue !== '' && !in_array($returnTimeValue, $returnTimeOptions, true)) {
                        $returnTimeOptions[] = $returnTimeValue;
                        sort($returnTimeOptions);
                    }
                    foreach ($returnTimeOptions as $time): ?>
                        <option value="<?= htmlspecialchars($time) ?>" <?= $time === $returnTimeValue ? 'selected' : '' ?>><?= htmlspecialchars($time) ?></option>
                    <?php endforeach; ?>
                </select>
                <small class="at-help-text">Picked up from the destination on the trip date. Leave as "To be confirmed" until the client decides.</small>
            </div>

            <!-- Payment Method -->
            <div class="form-group">
                <label for="payment_method">Payment Method</label>
                <select id="payment_method" name="payment_method">
                    <?php foreach (PAYMENT_METHODS as $methodKey => $methodLabel): ?>
                        <option value="<?= $methodKey ?>" <?= ($booking['payment_method'] ?? 'cash') === $methodKey ? 'selected' : '' ?>><?= htmlspecialchars($methodLabel) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- Payment Received -->
            <div class="form-group">
                <label>
                    <input type="checkbox" id="payment_received" name="payment_received" value="1"
                           <?= !empty($booking['payment_received']) ? 'checked' : '' ?>>
                    Payment Received
                </label>
            </div>

            <div class="form-group">
                <label for="flightNumber">Flight Number (if applicable)</label>
                <input type="text" id="flightNumber" name="flight_number" value="<?php echo htmlspecialchars($booking['flight_number']); ?>">
            </div>
            <div class="form-group">
                <label class="at-wa-check-label">
                    <input type="checkbox" id="language" name="language" value="af" <?= ($booking['language'] ?? 'en') === 'af' ? 'checked' : '' ?>>
                    Afrikaans (WhatsApp messages for this booking are sent in Afrikaans; ticking also sets the client to Afrikaans)
                </label>
            </div>
            <div class="form-group">
                <label for="description">Additional Notes</label>
                <textarea id="description" name="description"><?php echo htmlspecialchars($booking['description']); ?></textarea>
                <small id="airportNoticeHint" class="at-help-text hidden">✈️ Airport pickup detected — this will be added to the notes automatically: "<?= htmlspecialchars($airport_pickup_notice ?? '') ?>"</small>
            </div>

            <!-- Passenger details (same collapsible panel as Allocate Driver; collapsed unless the booking has one — rarely used) -->
            <?php $pickupPersonOpen = trim($booking['passenger_name'] ?? '') !== '' || trim($booking['passenger_phone'] ?? '') !== ''; ?>
            <div class="menu-section">
                <h3 class="menu-toggle" data-target="passenger-section">👤 Passenger Details</h3>
                <div id="passenger-section" class="section-body<?= $pickupPersonOpen ? '' : ' hidden' ?>">
                    <div class="form-row">
                        <div class="form-group">
                            <label for="passengerName" class="manage-driver-label">Passenger Name</label>
                            <input type="text" id="passengerName" name="passenger_name" 
                                value="<?php echo htmlspecialchars($booking['passenger_name'] ?? ''); ?>">
                        </div>
                        <div class="form-group">
                            <label for="passengerPhone" class="manage-driver-label">Passenger Phone</label>
                            <input type="tel" id="passengerPhone" name="passenger_phone"
                                value="<?php echo htmlspecialchars($booking['passenger_phone'] ?? ''); ?>">
                        </div>
                    </div>
                </div>
            </div>

            <!-- Driver Allocation (same panel as Manage Driver on the booking view; open when a driver is already allocated) -->
            <?php $hasDriver = !empty($booking['driver_id']); ?>
            <div class="menu-section">
                <h3 class="menu-toggle" data-target="manage-driver-section">🚗 Allocate Driver<span class="driver-allocated-badge<?= $hasDriver ? '' : ' hidden' ?>" id="driverBadge"><?= htmlspecialchars($booking['driver_name'] ?? '') ?></span></h3>
                <div id="manage-driver-section" class="section-body<?= $hasDriver ? '' : ' hidden' ?>">
                    <div class="manage-driver-fields">
                        <div>
                            <label for="driver-select" class="manage-driver-label">Driver</label>
                            <select id="driver-select" name="driver_id">
                                <option value="">— No driver —</option>
                                <?php foreach ($drivers as $driver): ?>
                                    <option value="<?= htmlspecialchars($driver['id']) ?>"
                                        <?= ((int) $booking['driver_id'] === (int) $driver['id']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($driver['name']) ?>
                                        <?= $driver['phone'] ? ' (' . htmlspecialchars($driver['phone']) . ')' : '' ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div id="bookingFeePctGroup"<?= $hasDriver ? '' : ' class="hidden"' ?>>
                            <label for="booking-fee-pct-select" class="manage-driver-label">Booking Fee</label>
                            <select id="booking-fee-pct-select" name="booking_fee_pct">
                                <?php foreach ($feePctOptions as $opt): ?>
                                    <option value="<?= $opt ?>" <?= ($opt === $selectedFeePct) ? 'selected' : '' ?>>
                                        <?= $opt === 0 ? '0% — No booking fee' : $opt . '%' ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="form-group hidden" id="driverLegGroup">
                        <label for="driver-leg-select" class="manage-driver-label">Driver does</label>
                        <select id="driver-leg-select" name="driver_leg">
                            <option value="whole" <?= normalizeDriverLeg($booking['driver_leg'] ?? '') === 'whole' ? 'selected' : '' ?>>Whole trip</option>
                            <option value="outbound" <?= normalizeDriverLeg($booking['driver_leg'] ?? '') === 'outbound' ? 'selected' : '' ?>>Outbound only (half the cost)</option>
                            <option value="return" <?= normalizeDriverLeg($booking['driver_leg'] ?? '') === 'return' ? 'selected' : '' ?>>Return only (half the cost)</option>
                        </select>
                    </div>
                    <div class="form-group<?= $hasDriver ? '' : ' hidden' ?>" id="bookingFeeNote">
                        <small id="bookingFeeDisplay"></small>
                    </div>
                    <div class="form-group<?= $hasDriver ? '' : ' hidden' ?>" id="driverNotesGroup">
                        <label for="driver-notes-input" class="manage-driver-label">Driver Notes</label>
                        <textarea id="driver-notes-input" name="driver_notes" rows="3"
                            placeholder="Instructions for the driver..."><?= htmlspecialchars($booking['driver_notes'] ?? '') ?></textarea>
                    </div>
                </div>
            </div>

            <button type="submit" class="page-action-btn save" id="submitBtn">💾 Update Booking</button>
        </form>
    <?php else: ?>
        <div class="error-message"><?php echo $error_message; ?></div>
    <?php endif; ?>
    <div id="loading" class="loading"></div>
    <div id="result"></div>
</div>

<!-- Return time warning -->
<div id="returnTimeModal" class="modal-overlay">
    <div class="modal-content">
        <h3>⚠️ Check the return time</h3>
        <p id="returnTimeModalText"></p>
        <div class="modal-buttons">
            <button type="button" id="returnTimeModalOk" class="modal-btn confirm-btn">OK</button>
        </div>
    </div>
</div>

<script src="<?= BASE_URL ?>/assets/js/booking-distance.js"></script>
<script>
$(document).ready(function () {
    // After-hours surcharge check
    var afterHoursStart  = <?= json_encode(substr((string) getSystemVariable($pdo, 'after_hours_start'), 0, 5)) ?>;
    var afterHoursEnd    = <?= json_encode(substr((string) getSystemVariable($pdo, 'after_hours_end'), 0, 5)) ?>;
    var afterHoursCharge = <?= json_encode((float) getSystemVariable($pdo, 'after_hours_charge')) ?>;

    // Same-day round trip: two one-way fares less the discount, rounded to the nearest R10
    var sameDayDiscountPct = <?= json_encode((float) getSystemVariable($pdo, 'round_trip_discount_pct')) ?>;
    var oneWayFare = null;        // the fare shown before the box was ticked, put back when it is unticked
    var roundTripWasAuto = false; // the Round trip box was ticked by this box, so unticking this one clears it

    function isAfterHours(time) {
        if (!time) return false;
        if (afterHoursStart <= afterHoursEnd) {
            return time >= afterHoursStart && time < afterHoursEnd;
        }
        return time >= afterHoursStart || time < afterHoursEnd;
    }

    // ⚠️ Overlap check — soft warning only, never blocks saving; excludes this booking's own slot
    var overlapCheckTimer = null;
    var overlapExcludeId = <?= (int) $booking['id'] ?>;
    function checkOverlap() {
        var date = $('#date').val();
        var time = $('#startTime').val();
        var duration = $('#duration').val();
        var warningGroup = $('#overlapWarningGroup');
        var warningBox = $('#overlapWarningBox');

        if (!date || !time || !duration) {
            warningGroup.addClass('hidden');
            warningBox.html('');
            return;
        }

        clearTimeout(overlapCheckTimer);
        overlapCheckTimer = setTimeout(function () {
            $.ajax({
                type: 'GET',
                url: '<?= BASE_URL ?>/modules/Bookings/api/index.php',
                data: { action: 'check_overlap', trip_date: date, start_time: time, duration: duration, exclude_id: overlapExcludeId },
                dataType: 'json',
                success: function (response) {
                    if (response.success && response.overlaps && response.overlaps.length > 0) {
                        var items = response.overlaps.map(function (o) {
                            var driverText = o.driver_name ? ('Driver: ' + escapeHtml(o.driver_name)) : 'No driver assigned';
                            return '<div class="at-overlap-item">' + o.start_time + '–' + o.end_time +
                                ' — ' + escapeHtml(o.client_name) + ' (' + driverText + ')</div>';
                        }).join('');
                        warningBox.html('⚠️ Overlaps with existing booking(s):' + items);
                        warningGroup.removeClass('hidden');
                    } else {
                        warningGroup.addClass('hidden');
                        warningBox.html('');
                    }
                },
                error: function () {
                    warningGroup.addClass('hidden');
                    warningBox.html('');
                }
            });
        }, 250);
    }
    $('#date, #startTime, #duration').on('change', checkOverlap);
    checkOverlap();

    var initialPickupValue = "<?php echo addslashes(htmlspecialchars($booking['original_pickup'], ENT_QUOTES)); ?>";
    var initialDestinationValue = "<?php echo addslashes(htmlspecialchars($booking['original_destination'], ENT_QUOTES)); ?>";

    function updatePickupOptions() {
        var selectedContact = $('#contact').find('option:selected');
        var address = selectedContact.data('address');
        var phone = selectedContact.data('phone');
        var pickupSelect = $('#pickup');
        $('#phone').val(phone);

        var options = '';
        var isStandardPickup = false;

        if (address) {
            options += '<option value="' + escapeHtml(address) + '">' + escapeHtml(address) + '</option>';
            if (initialPickupValue === address) {
                isStandardPickup = true;
            }
        }
        options += '<option value="other">Other</option>';
        pickupSelect.html(options);

        if (isStandardPickup) {
            pickupSelect.val(initialPickupValue);
            $('#otherPickupGroup').addClass('hidden');
            $('#otherPickup').prop('required', false);
        } else {
            pickupSelect.val('other');
            $('#otherPickup').val(initialPickupValue);
            $('#otherPickupGroup').removeClass('hidden');
            $('#otherPickup').prop('required', true);
        }
    }

    $('#contact').on('change', updatePickupOptions);
    updatePickupOptions();

    // Pickup "other" option toggle
    $('#pickup').on('change', function () {
        if ($(this).val() === 'other') {
            $('#otherPickupGroup').removeClass('hidden');
            $('#otherPickup').prop('required', true);
        } else {
            $('#otherPickupGroup').addClass('hidden');
            $('#otherPickup').prop('required', false);
        }
    });

    // Destination "other" option toggle
    $('#destination').on('change', function () {
        if ($(this).val() === 'other') {
            $('#otherDestinationGroup').removeClass('hidden');
            $('#addToDestinationGroup').removeClass('hidden');
            $('#otherDestination').prop('required', true);
        } else {
            $('#otherDestinationGroup').addClass('hidden');
            $('#addToDestinationGroup').addClass('hidden');
            $('#otherDestination').prop('required', false);
        }
    });

    // Initialize destination on page load
    if ($('#destination').val() === 'other') {
        $('#otherDestination').val(initialDestinationValue);
        $('#otherDestinationGroup').removeClass('hidden');
        $('#addToDestinationGroup').removeClass('hidden');
        $('#otherDestination').prop('required', true);
    }

    // ✈️ Airport pickup notice hint (preview only — never written into #description)
    function updateAirportNoticeHint() {
        var swapped = $('#swapLocations').is(':checked');
        var pickupVal = $('#pickup').val() === 'other' ? $('#otherPickup').val() : $('#pickup').val();
        var destVal = $('#destination').val() === 'other' ? $('#otherDestination').val() : $('#destination').val();
        var effectivePickup = swapped ? destVal : pickupVal;
        var pickupLower = (effectivePickup || '').toLowerCase();
        var isAirport = pickupLower.indexOf('cape town') !== -1
            && pickupLower.indexOf('airport') !== -1
            && pickupLower.indexOf('pickup') !== -1;
        $('#airportNoticeHint').toggleClass('hidden', !isAirport);
    }
    $('#pickup, #destination, #swapLocations').on('change', updateAirportNoticeHint);
    $('#otherPickup, #otherDestination').on('input', updateAirportNoticeHint);
    updateAirportNoticeHint();

    // Cost "other" option toggle
    $('#cost').on('change', function () {
        var selected = $(this).val();
        if (selected === 'other') {
            $('#otherCostGroup').removeClass('hidden');
            $('#otherCost').prop('required', true);
        } else {
            $('#otherCostGroup').addClass('hidden');
            $('#otherCost').prop('required', false);
        }
        updateBookingFee();
    });

    $('#otherCost').on('input', function () {
        updateBookingFee();
    });

    // Allocate Driver panel: header toggles it, like Manage Driver on the booking view
    $('.menu-toggle[data-target="manage-driver-section"]').on('click', function () {
        $('#manage-driver-section').slideToggle(200);
    });

    $('#driver-select').on('change', function () {
        updateBookingFee();
        updateDriverSections();
    });

    $('#booking-fee-pct-select').on('change', function () {
        updateBookingFee();
    });

    function updateDriverSections() {
        var driverSelected = $('#driver-select').val() !== '';
        $('#bookingFeePctGroup').toggleClass('hidden', !driverSelected);
        $('#driverNotesGroup').toggleClass('hidden', !driverSelected);
        $('#bookingFeeNote').toggleClass('hidden', !driverSelected);
        $('#driverLegGroup').toggleClass('hidden', !(driverSelected && $('#sameDayReturn').is(':checked')));
        var badge = $('#driverBadge');
        if (driverSelected) {
            badge.text($('#driver-select option:selected').text().replace(/\s*\(.*\)\s*$/, '').trim()).removeClass('hidden');
        } else {
            badge.addClass('hidden').text('');
            $('#driver-notes-input').val('');
        }
    }

    // Fee preview: cost × the chosen percentage (0% = no booking fee, full amount to driver)
    function updateBookingFee() {
        var pct = parseInt($('#booking-fee-pct-select').val(), 10) || 0;
        var singleLeg = $('#sameDayReturn').is(':checked') && $('#driver-leg-select').val() !== 'whole';
        var costVal = $('#cost').val() === 'other'
            ? parseFloat($('#otherCost').val()) || 0
            : parseFloat($('#cost').val()) || 0;
        if (singleLeg) {
            costVal = costVal / 2;
        }
        if (pct === 0) {
            $('#bookingFeeDisplay').text('No booking fee — the full amount goes to the driver.');
        } else {
            var fee = parseFloat((costVal * pct / 100).toFixed(2));
            $('#bookingFeeDisplay').text('Booking fee: R' + fee.toFixed(2) + ' (' + (singleLeg ? 'half the cost' : 'cost') + ' × ' + pct + '%), recalculated when saved.');
        }
    }

    // Same-day round trip
    function currentCostValue() {
        return $('#cost').val() === 'other'
            ? parseFloat($('#otherCost').val()) || 0
            : parseFloat($('#cost').val()) || 0;
    }

    function setCostValue(amount) {
        var costSelect = $('#cost');
        var match = null;
        costSelect.find('option').each(function () {
            var v = $(this).val();
            if (v !== '' && v !== 'other' && parseFloat(v) === amount) match = v;
        });
        if (match !== null) {
            costSelect.val(match);
        } else {
            costSelect.val('other');
            $('#otherCost').val(amount);
        }
        costSelect.trigger('change');
    }

    function sameDayTotal(fare) {
        var pct = Math.min(100, Math.max(0, sameDayDiscountPct));
        return Math.round(fare * 2 * (1 - pct / 100) / 10) * 10;
    }

    function applySameDay(on) {
        var hint = $('#sameDayCostHint');
        $('#returnTimeGroup').toggleClass('hidden', !on);
        if (on) {
            var fare = currentCostValue();
            if (fare <= 0) {
                $('#sameDayReturn').prop('checked', false);
                $('#returnTimeGroup').addClass('hidden');
                hint.text('Select the one-way fare in Cost first, then tick this box.').removeClass('hidden');
                return;
            }
            oneWayFare = fare;
            var total = sameDayTotal(fare);
            roundTripWasAuto = !$('#roundTrip').is(':checked');
            $('#roundTrip').prop('checked', true);
            setCostValue(total);
            hint.text('The cost shown was taken as the one-way fare: R' + fare.toFixed(2) + ' × 2, less ' + sameDayDiscountPct +
                '%, to the nearest R10 = R' + total.toFixed(2) + '. You can still change the cost.').removeClass('hidden');
        } else {
            if (roundTripWasAuto) {
                $('#roundTrip').prop('checked', false);
            }
            roundTripWasAuto = false;
            if (oneWayFare !== null) {
                setCostValue(oneWayFare);
                oneWayFare = null;
                hint.addClass('hidden').text('');
            } else {
                hint.text('Check the cost: it is still the amount for the round trip.').removeClass('hidden');
            }
        }
    }

    $('#sameDayReturn').on('change', function () {
        applySameDay($(this).is(':checked'));
    });

    // Initialize cost on page load (base fare, surcharge excluded — see PHP above)
    if ($('#cost').val() === 'other') {
        $('#otherCost').val(<?php echo floatval($booking['base_cost']); ?>);
        $('#otherCostGroup').removeClass('hidden');
        $('#otherCost').prop('required', true);
    } else {
        $('#otherCostGroup').addClass('hidden');
        $('#otherCost').prop('required', false);
    }

    // Initialize driver-related sections on page load
    updateDriverSections();
    updateBookingFee();

    // Return time check, shown as a modal warning
    function returnTimeProblem() {
        if (!$('#sameDayReturn').is(':checked')) return '';
        var ret = $('#returnTime').val();
        var start = $('#startTime').val();
        if (ret && start && ret <= start) {
            return 'The return pickup time (' + ret + ') must be later than the start time (' + start + '). A return on another day is a separate booking.';
        }
        return '';
    }

    function showReturnTimeModal(text) {
        $('#returnTimeModalText').text(text);
        $('#returnTimeModal').css('display', 'flex');
    }

    $('#returnTimeModalOk').on('click', function () {
        $('#returnTimeModal').hide();
    });
    $('#returnTimeModal').on('click', function (e) {
        if (e.target === this) {
            $(this).hide();
        }
    });

    // Duration of a same-day round trip with a return time: return time - start time + half an hour, rounded
    // up to the next value in the Durations list (the server works it out the same way when saving)
    function timeToMinutes(t) {
        var parts = t.split(':');
        return parseInt(parts[0], 10) * 60 + parseInt(parts[1], 10);
    }

    function unlockDuration() {
        $('#duration').prop('disabled', false);
        $('#durationAuto').remove();
        $('#durationAutoHint').addClass('hidden').text('');
    }

    function updateAutoDuration() {
        var ret = $('#sameDayReturn').is(':checked') ? $('#returnTime').val() : '';
        var start = $('#startTime').val();
        if (!ret || !start || ret <= start) {
            unlockDuration();
            return;
        }
        var needed = (timeToMinutes(ret) - timeToMinutes(start)) / 60 + 0.5;
        var values = $('#duration option').map(function () { return parseFloat($(this).val()); }).get()
            .filter(function (v) { return v > 0; }).sort(function (a, b) { return a - b; });
        if (!values.length) {
            unlockDuration();
            return;
        }
        var pick = null;
        for (var i = 0; i < values.length; i++) {
            if (values[i] + 0.0001 >= needed) { pick = values[i]; break; }
        }
        var capped = (pick === null);
        if (capped) pick = values[values.length - 1];

        $('#duration option').each(function () {
            if (parseFloat($(this).val()) === pick) {
                $('#duration').val($(this).val());
                return false;
            }
        });
        // A disabled select is not submitted, so a hidden field carries the value
        $('#duration').prop('disabled', true);
        if (!$('#durationAuto').length) {
            $('<input type="hidden" id="durationAuto" name="duration">').appendTo('#editBookingForm');
        }
        $('#durationAuto').val($('#duration').val());
        $('#durationAutoHint')
            .text('Set from the return time: ' + start + ' to ' + ret + ' plus half an hour' +
                (capped ? '. That is longer than the longest duration in the list, so the longest (' + pick + ' hours) is used' : '') + '.')
            .removeClass('hidden');
        checkOverlap();
    }

    $('#startTime, #returnTime').on('change', updateAutoDuration);
    $('#sameDayReturn').on('change', function () {
        updateAutoDuration();
        updateDriverSections();
        updateBookingFee();
    });
    $('#returnTime, #startTime').on('change', function () {
        var problem = returnTimeProblem();
        if (problem) {
            if ($(this).attr('id') === 'returnTime') {
                $('#returnTime').val('');
                updateAutoDuration();
            }
            showReturnTimeModal(problem);
        }
    });
    $('#driver-leg-select').on('change', updateBookingFee);
    updateAutoDuration();
    updateDriverSections();


    // Passenger Details panel: header toggles it (fields stay in the form and submit even when collapsed)
    $('.menu-toggle[data-target="passenger-section"]').on('click', function () {
        $('#passenger-section').slideToggle(200);
    });

    $('#editBookingForm').on('submit', function (e) {
        e.preventDefault();

        var returnProblem = returnTimeProblem();
        if (returnProblem) {
            showReturnTimeModal(returnProblem);
            return;
        }

        // Every pickup that falls in after-hours is charged: the outbound pickup and, on a same-day
        // round trip, the return pickup
        var afterHoursConfirmed = '0';
        var startTimeVal = $('#startTime').val();
        var returnTimeVal = $('#sameDayReturn').is(':checked') ? $('#returnTime').val() : '';
        var afterHoursLegs = [];
        if (isAfterHours(startTimeVal)) afterHoursLegs.push('the pickup at ' + startTimeVal);
        if (returnTimeVal && isAfterHours(returnTimeVal)) afterHoursLegs.push('the return pickup at ' + returnTimeVal);
        if (afterHoursLegs.length) {
            var afterHoursMsg = afterHoursLegs.join(' and ').replace(/^./, function (c) { return c.toUpperCase(); }) +
            (afterHoursLegs.length > 1 ? ' fall' : ' falls') +
                ' within after-hours (' + afterHoursStart + '–' + afterHoursEnd + '). Add the R' +
                (afterHoursCharge * afterHoursLegs.length).toFixed(2) + ' after-hours surcharge' +
                (afterHoursLegs.length > 1 ? ' (R' + afterHoursCharge.toFixed(2) + ' per pickup)' : '') + ' to the cost?';
            afterHoursConfirmed = confirm(afterHoursMsg) ? '1' : '0';
        }

        var submitBtn = $('#submitBtn');
        var loading = $('#loading');
        var result = $('#result');
        submitBtn.hide();
        loading.show();
        result.html('');

        var paymentReceived = $('#payment_received').is(':checked') ? '1' : '0';
        var formData = $(this).serialize() + '&payment_received=' + paymentReceived +
            '&after_hours_confirmed=' + afterHoursConfirmed;

        $.ajax({
            type: 'POST',
            url: '<?= BASE_URL ?>/modules/Bookings/api/index.php?action=update',
            data: formData,
            dataType: 'json',
            success: function (response) {
                loading.hide();
                if (response.success) {
                    result.html('<div class="success-message">' + response.message + '</div>');
                    setTimeout(function () {
                        window.location.href = '<?= BASE_URL ?>/modules/Bookings/view.php?id=' + <?= (int) $booking['id'] ?>;
                    }, 1000);
                } else {
                    result.html('<div class="error-message">' + response.message + '</div>');
                    submitBtn.show();
                }
            },
            error: function () {
                loading.hide();
                submitBtn.show();
                result.html('<div class="error-message">❌ An unexpected error occurred.</div>');
            }
        });
    });

    function escapeHtml(str) {
        var div = document.createElement('div');
        div.appendChild(document.createTextNode(str || ''));
        return div.innerHTML;
    }

    // Live distance check under the destination (assets/js/booking-distance.js)
    AtBookingDistance.init({ url: '<?= BASE_URL ?>/modules/Bookings/api/index.php', note: '#distanceNote' });
});

$('#contact').on('change', function () {
    var selected = $(this).find('option:selected');
    var newAddress = selected.data('address') || '';

    // Reset pickup to client's address
    $('#pickup_location').val(newAddress);

    // If pickup was 'other', clear it back to default
    if ($('#pickup_location').val() === 'other') {
        $('#pickup_location').val('');
    }

    // Update phone
    $('#phone').val(selected.data('phone') || '');
});
</script>

<?php include ROOT_DIR . '/includes/footer.php'; ?>
