<?php
// modules/Bookings/edit.php
//booking edit
// Shared includes
require_once __DIR__ . '/../../config.php';
require_once ROOT_DIR . '/includes/logger.php';
require_once ROOT_DIR . '/includes/auth.php';
require_once ROOT_DIR . '/includes/helpers.php';
require_once __DIR__ . '/helpers.php';
require_once ROOT_DIR . '/modules/WhatsApp/helpers.php'; // airport pickup snippet for the notice hint

$page_title = 'Edit Booking';
$show_breadcrumb = true;
$breadcrumb = buildBreadcrumb([
    ['label' => 'Bookings', 'url' => BASE_URL . '/modules/Bookings/'],
    ['label' => 'Edit Booking'],
]);
include ROOT_DIR . '/includes/header.php';

// After saving: back to the page the Edit link was on, else this booking's view.
$returnUrl = returnUrl(BASE_URL . '/modules/Bookings/view.php?id=' . (int) ($_GET['id'] ?? 0));

$booking = null;
$error_message = '';

if (isset($_GET['id'])) {
    $bookingId = intval($_GET['id']);
    if ($bookingId > 0) {
        try {
            $booking = getBookingById($pdo, $bookingId);

            if ($booking) {
                $booking['duration'] = calculateBookingDurationHours((string) $booking['start_time'], (string) $booking['end_time']);

                // 'cost' is the combined total actually charged (base fare +
                // after-hours surcharge, if any) — used as-is everywhere else
                // (Reports, Financials, WhatsApp message). For the edit form's
                // cost field specifically, we need the base fare on its own:
                // if we fed the combined total back into the field, a repeat
                // save with the after-hours prompt confirmed would add the
                // surcharge a second time on top of the last saved total.
                $booking['base_cost'] = round((float) $booking['cost'] - (float) ($booking['after_hours_charge'] ?? 0), 2);

                // Same-day round trip: the Cost field holds the one-way fare (bookings.one_way_fare) and the total
                // is worked out from it (assets/js/same-day-fare.js). The saved total goes into "Adjust total" when
                // it isn't what the calculation gives today (set by hand, or the discount has changed since), and
                // for older bookings whose fare was never stored, so saving never changes the total by itself.
                $sdFare = (!empty($booking['is_same_day_return']) && isset($booking['one_way_fare']) && (float) $booking['one_way_fare'] > 0)
                    ? round((float) $booking['one_way_fare'], 2) : null;
                $sdAdjust = '';
                if (!empty($booking['is_same_day_return'])) {
                    $sdCalc = $sdFare !== null
                        ? calculateSameDayReturnCost($sdFare, (float) getSystemVariable($pdo, 'round_trip_discount_pct'))
                        : null;
                    if ($sdCalc === null || abs($sdCalc - $booking['base_cost']) > 0.009) {
                        $sdAdjust = number_format($booking['base_cost'], 2, '.', '');
                    }
                }
                // What the Cost field shows: the one-way fare on a same-day round trip ('' = not known), else the fare
                $booking['cost_field'] = !empty($booking['is_same_day_return']) ? ($sdFare ?? '') : $booking['base_cost'];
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
            $airport_pickup_notice = renderWhatsAppSnippet($pdo, 'airport_pickup_notice');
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
            <?php // A booking marked as a return trip (Rate Check, or before the box was removed) keeps its there-and-back distance ?>
            <?php if (!empty($booking['is_round_trip']) && empty($booking['is_same_day_return'])): ?>
                <input type="hidden" id="roundTrip" name="round_trip" value="1">
            <?php endif; ?>
            <div class="form-group">
                <label for="cost"><span id="costLabelText"><?= !empty($booking['is_same_day_return']) ? 'One-way fare' : 'Cost' ?></span> <span class="required">*</span></label>
                <select id="cost" name="cost" required>
                    <?php
                    // Compared/selected against the base fare (surcharge excluded), or the one-way fare on a
                    // same-day round trip — see $booking['cost_field'] above — not the combined total.
                    $costField = $booking['cost_field'];
                    $isStandardCost = $costField === '' || in_array($costField, $costs);
                    if ($costField === ''): ?>
                        <option value="" selected>One-way fare not known: select it</option>
                    <?php endif;
                    foreach ($costs as $c):
                        ?>
                        <option value="<?php echo htmlspecialchars($c); ?>" <?php if ($costField !== '' && $c == $costField) echo 'selected'; ?>>
                            <?php echo htmlspecialchars(formatMoney($c)); ?>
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
            </div>
            <div class="form-group<?= $isSameDayReturn ? '' : ' hidden' ?>" id="sameDayTotalGroup">
                <div id="sameDayTotalLine" class="at-sd-total"></div>
                <label for="sameDayAdjust">Adjust total (optional)</label>
                <input type="number" id="sameDayAdjust" name="same_day_total" step="0.01" min="0"
                       value="<?= e($sdAdjust) ?>" placeholder="Empty = use the calculated total">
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

            <!-- Prepaid (paid before the trip) -->
            <div class="form-group">
                <label>
                    <input type="checkbox" id="payment_received" name="payment_received" value="1"
                           <?= !empty($booking['payment_received']) ? 'checked' : '' ?>>
                    Prepaid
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

<!-- Same-day round trip warning (return time, or no fare/total) -->
<div id="returnTimeModal" class="modal-overlay">
    <div class="modal-content">
        <h3>⚠️ Check the same-day round trip</h3>
        <p id="returnTimeModalText"></p>
        <div class="modal-buttons">
            <button type="button" id="returnTimeModalOk" class="modal-btn confirm-btn">OK</button>
        </div>
    </div>
</div>

<script src="<?= assetUrl('/assets/js/booking-distance.js') ?>"></script>
<script src="<?= assetUrl('/assets/js/same-day-fare.js') ?>"></script>
<script src="<?= assetUrl('/assets/js/booking-form.js') ?>"></script>
<script>
$(document).ready(function () {
    // Everything Add and Edit do the same way: assets/js/booking-form.js
    AtBookingForm.init({
        apiUrl: '<?= BASE_URL ?>/modules/Bookings/api/index.php',
        form: '#editBookingForm',
        excludeId: <?= (int) $booking['id'] ?>,
        feeNote: 'recalculated when saved.',
        clearDriverNotes: true,
        discountPct: <?= json_encode((float) getSystemVariable($pdo, 'round_trip_discount_pct')) ?>,
        afterHours: {
            start: <?= json_encode(substr((string) getSystemVariable($pdo, 'after_hours_start'), 0, 5)) ?>,
            end: <?= json_encode(substr((string) getSystemVariable($pdo, 'after_hours_end'), 0, 5)) ?>,
            charge: <?= json_encode((float) getSystemVariable($pdo, 'after_hours_charge')) ?>
        }
    });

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

    // An own destination or cost goes in the Other field (cost: base fare, surcharge excluded, see PHP above)
    if ($('#destination').val() === 'other') {
        $('#otherDestination').val(initialDestinationValue);
    }
    if ($('#cost').val() === 'other') {
        $('#otherCost').val(<?= json_encode($booking['cost_field']) ?>);
    }

    AtBookingForm.start();

    $('#editBookingForm').on('submit', async function (e) {
        e.preventDefault();

        if (AtBookingForm.hasReturnProblem()) return;
        var afterHoursConfirmed = await AtBookingForm.askAfterHours();
        if (afterHoursConfirmed === null) return; // closed without choosing: back to the form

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
                        window.location.href = <?= json_encode($returnUrl) ?>;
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
