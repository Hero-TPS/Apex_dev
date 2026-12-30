<?php
// modules/Bookings/add.php
$page_title = 'Add Booking';
$show_breadcrumb = true;

// Bootstrap config (two levels up from modules/Bookings/)
require_once __DIR__ . '/../../config.php';
require_once ROOT_DIR . '/includes/auth.php';
require_once ROOT_DIR . '/includes/helpers.php';
require_once __DIR__ . '/helpers.php';
require_once ROOT_DIR . '/modules/WhatsApp/helpers.php'; // airport pickup snippet for the notice hint
$breadcrumb = buildBreadcrumb([
    ['label' => 'Bookings', 'url' => BASE_URL . '/modules/Bookings/'],
    ['label' => 'Add Booking'],
]);
include ROOT_DIR . '/includes/header.php';

// Fetch data
$contacts = fetchData($pdo, 'contacts', 'name ASC');
$destinations = fetchData($pdo, 'destinations', 'name ASC');
$costs = fetchData($pdo, 'costs', 'amount ASC');
$durations = fetchColumn($pdo, 'durations', 'hours', 'hours ASC');
$timeOptions = generateTimeOptions();

// Fetch active drivers for allocation dropdown
$driversStmt = $pdo->query("SELECT id, name, phone FROM drivers WHERE active = 1 ORDER BY name ASC");
$drivers = $driversStmt->fetchAll(PDO::FETCH_ASSOC);

// Booking fee dropdown: options (0–30) and the default (the apex_booking_fee_pct system variable)
$feePctOptions = getBookingFeePctOptions();
$defaultFeePct = getDefaultBookingFeePct($pdo);

// Cape Town Airport pickup reminder — shown as a live hint only; never saved into description
$airport_pickup_notice = renderWhatsAppSnippet($pdo, 'airport_pickup_notice');

// Prefill contact if passed via URL
$prefill_contact_id = null;
$prefill_contact_name = '';
if (isset($_GET['contact_id']) && isset($_GET['contact_name'])) {
    $prefill_contact_id = (int) $_GET['contact_id'];
    $prefill_contact_name = urldecode($_GET['contact_name']);
}

// Prefill other fields from prebooking conversion
$prefill_trip_date    = isset($_GET['trip_date'])      ? htmlspecialchars(urldecode($_GET['trip_date']))      : '';
$prefill_start_time   = isset($_GET['start_time'])     ? htmlspecialchars(urldecode($_GET['start_time']))     : '';
$prefill_pickup       = isset($_GET['pickup'])         ? htmlspecialchars(urldecode($_GET['pickup']))         : '';
$prefill_destination  = isset($_GET['destination'])    ? htmlspecialchars(urldecode($_GET['destination']))    : '';
$prefill_swap         = isset($_GET['swap_locations']) && $_GET['swap_locations'] === '1';
$prefill_cost         = isset($_GET['cost'])           ? htmlspecialchars(urldecode($_GET['cost']))           : '';
$prefill_description  = isset($_GET['description'])    ? htmlspecialchars(urldecode($_GET['description']))    : '';
$prefill_passenger_name  = isset($_GET['passenger_name'])  ? htmlspecialchars(urldecode($_GET['passenger_name']))  : '';
$prefill_passenger_phone = isset($_GET['passenger_phone']) ? htmlspecialchars(urldecode($_GET['passenger_phone'])) : '';
$prefill_flight_number   = isset($_GET['flight_number'])   ? htmlspecialchars(urldecode($_GET['flight_number']))   : '';
$from_prebooking      = isset($_GET['from_prebooking']) ? (int) $_GET['from_prebooking'] : 0;

// Same-day round trip from Book Again: the cost passed in is the one-way fare and the page works out the
// discounted total (assets/js/same-day-fare.js). same_day_total carries an adjusted total, when the booking
// being repeated had one (or its one-way fare was never stored).
$prefill_same_day   = isset($_GET['same_day_return']) && $_GET['same_day_return'] === '1';
$prefill_same_day_total = ($prefill_same_day && isset($_GET['same_day_total']) && is_numeric(urldecode($_GET['same_day_total'])))
    ? number_format((float) urldecode($_GET['same_day_total']), 2, '.', '') : '';
$prefill_round_trip = $prefill_same_day || (isset($_GET['round_trip']) && $_GET['round_trip'] === '1');
$sameDayDiscountPct = (float) getSystemVariable($pdo, 'round_trip_discount_pct');

// Driver allocation carried over from a tentative booking (driver, booking fee %, driver notes)
$prefill_driver_id = isset($_GET['driver_id']) ? (int) $_GET['driver_id'] : 0;
if ($prefill_driver_id > 0 && !in_array($prefill_driver_id, array_map('intval', array_column($drivers, 'id')), true)) {
    $prefill_driver_id = 0;
}
$prefill_fee_pct = ($prefill_driver_id > 0 && isset($_GET['booking_fee_pct']) && is_numeric($_GET['booking_fee_pct']))
    ? snapBookingFeePct((float) $_GET['booking_fee_pct'])
    : $defaultFeePct;
$prefill_driver_notes = ($prefill_driver_id > 0 && isset($_GET['driver_notes'])) ? htmlspecialchars((string) $_GET['driver_notes']) : '';

// Payment method passed in by Book Again; anything that isn't a known method is ignored
$prefill_payment_method = isset($_GET['payment_method']) ? urldecode($_GET['payment_method']) : '';
if (!isset(PAYMENT_METHODS[$prefill_payment_method])) {
    $prefill_payment_method = '';
}

// Pickup person section opens by itself when Book Again / prebooking passes one in
$pickupPersonOpen = ($prefill_passenger_name !== '' || $prefill_passenger_phone !== '');
?>

<div class="at-section">
    <form id="bookingForm">
        <!-- One-time code: the server refuses a second save of this same form -->
        <input type="hidden" name="form_token" value="<?= e(issueFormToken()) ?>">
        <?php if ($from_prebooking > 0): ?>
            <input type="hidden" name="from_prebooking" value="<?= $from_prebooking ?>">
        <?php endif; ?>
        <div class="form-group">
            <label for="contactSearch">Select Contact <span class="required">*</span></label>
            <input type="text" id="contactSearch" placeholder="Search client..."
                value="<?= $prefill_contact_name ? htmlspecialchars($prefill_contact_name) : '' ?>" required>
            <div id="contactSuggestions" class="suggestions-box"></div>
            <input type="hidden" id="contact_id" name="contact_id" value="<?= $prefill_contact_id ?? '' ?>" required>
            <input type="hidden" id="contact_name" name="contact_name"
                value="<?= htmlspecialchars($prefill_contact_name) ?>">
        </div>

        <div class="form-group">
            <label for="phone">Phone Number <span class="required">*</span></label>
            <input type="tel" id="phone" name="phone" required>
        </div>

        <div class="form-row">
            <div class="form-group">
                <label for="date">Trip Date <span class="required">*</span></label>
                <input type="date" id="date" name="trip_date" required
                    value="<?= $prefill_trip_date ?>">
            </div>
            <div class="form-group">
                <label for="startTime">Start Time <span class="required">*</span></label>
                <select id="startTime" name="start_time" required>
                    <?php foreach ($timeOptions as $time): ?>
                        <option value="<?= htmlspecialchars($time) ?>" <?= ($time == '12:00') ? 'selected' : '' ?>>
                            <?= htmlspecialchars($time) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="form-group">
            <label for="duration">Duration (hours) <span class="required">*</span></label>
            <select id="duration" name="duration" required>
                <?php foreach ($durations as $dur): ?>
                    <option value="<?= htmlspecialchars($dur) ?>" <?= ($dur == '1.0' || $dur == '1') ? 'selected' : '' ?>>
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

        <!-- Pickup -->
        <div class="form-group">
            <label for="pickup">Pickup Location <span class="required">*</span></label>
            <select id="pickup" name="original_pickup" required>
                <option value="">Choose pickup location...</option>
                <option value="other">Other</option>
            </select>
        </div>

        <div class="form-group hidden" id="otherPickupGroup">
            <label for="otherPickup">Specify Other Pickup Location <span class="required">*</span></label>
            <input type="text" id="otherPickup" name="other_original_pickup" placeholder="Enter pickup address">
        </div>

        <!-- Destination -->
        <div class="form-group">
            <label for="destination">Destination <span class="required">*</span></label>
            <select id="destination" name="original_destination" required>
                <option value="">Choose destination...</option>
                <?php foreach ($destinations as $destination): ?>
                    <option value="<?= htmlspecialchars($destination['name']) ?>">
                        <?= htmlspecialchars($destination['name']) ?>
                    </option>
                <?php endforeach; ?>
                <option value="other">Other (specify below)</option>
            </select>
        </div>

        <div class="form-group hidden" id="otherDestinationGroup">
            <label for="otherDestination">Specify Other Destination <span class="required">*</span></label>
            <input type="text" id="otherDestination" name="other_original_destination"
                placeholder="Enter destination address">
        </div>
        <div class="at-bk-distance-note" id="distanceNote"></div>

        <div class="form-group hidden" id="addToDestinationGroup">
            <label>
                <input type="checkbox" id="addToDestinations" name="add_to_destinations">
                🔄 Add new destination to list
            </label>
        </div>

        <div class="form-group">
            <label>
                <input type="checkbox" id="swapLocations" name="swap_locations" <?php if ($prefill_swap) echo 'checked'; ?>>
                🔄 Swap pickup and destination locations
            </label>
        </div>

        <div class="form-group">
            <label>
                <input type="checkbox" id="roundTrip" name="round_trip" <?php if ($prefill_round_trip) echo 'checked'; ?>>
                🔁 Round trip (double the calculated distance)
            </label>
        </div>

        <!-- Cost -->
        <div class="form-group">
            <label for="cost"><span id="costLabelText"><?= $prefill_same_day ? 'One-way fare' : 'Cost' ?></span> <span class="required">*</span></label>
            <select id="cost" name="cost" required>
                <option value="">Select cost...</option>
                <?php foreach ($costs as $cost): ?>
                    <option value="<?= htmlspecialchars($cost['amount']) ?>">
                        <?= htmlspecialchars(formatMoney($cost['amount'])) ?>
                    </option>
                <?php endforeach; ?>
                <option value="other">Other (specify below)</option>
            </select>
        </div>

        <div class="form-group hidden" id="otherCostGroup">
            <label for="otherCost">Specify Other Cost <span class="required">*</span></label>
            <input type="number" id="otherCost" name="other_cost" step="0.01" min="0">
        </div>
        <div class="form-group">
            <label>
                <input type="checkbox" id="sameDayReturn" name="same_day_return" value="1" <?php if ($prefill_same_day) echo 'checked'; ?>>
                ↩️ Same-day round trip (there, wait, and back the same day at a discount)
            </label>
        </div>
        <div class="form-group<?= $prefill_same_day ? '' : ' hidden' ?>" id="sameDayTotalGroup">
            <div id="sameDayTotalLine" class="at-sd-total"></div>
            <label for="sameDayAdjust">Adjust total (optional)</label>
            <input type="number" id="sameDayAdjust" name="same_day_total" step="0.01" min="0"
                   value="<?= e($prefill_same_day_total) ?>" placeholder="Empty = use the calculated total">
        </div>

        <div class="form-group<?= $prefill_same_day ? '' : ' hidden' ?>" id="returnTimeGroup">
            <label for="returnTime">Return Pickup Time (optional)</label>
            <select id="returnTime" name="return_pickup_time">
                <option value="">To be confirmed</option>
                <?php foreach ($timeOptions as $time): ?>
                    <option value="<?= htmlspecialchars($time) ?>"><?= htmlspecialchars($time) ?></option>
                <?php endforeach; ?>
            </select>
            <small class="at-help-text">Picked up from the destination on the trip date. Leave as "To be confirmed" until the client decides.</small>
        </div>


        <!-- Payment Method -->
        <div class="form-group">
            <label for="payment_method">Payment Method</label>
            <select id="payment_method" name="payment_method">
                <?php foreach (PAYMENT_METHODS as $methodKey => $methodLabel): ?>
                    <option value="<?= $methodKey ?>"<?= $methodKey === $prefill_payment_method ? ' selected' : '' ?>><?= htmlspecialchars($methodLabel) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <!-- Prepaid (paid before the trip) -->
        <div class="form-group">
            <label>
                <input type="checkbox" id="payment_received" name="payment_received" value="1">
                Prepaid
            </label>
        </div>

        <div class="form-group">
            <label for="flightNumber">Flight Number (if applicable)</label>
            <input type="text" id="flightNumber" name="flight_number" value="<?= $prefill_flight_number ?>">
        </div>

        <div class="form-group">
            <label class="at-wa-check-label">
                <input type="checkbox" id="language" name="language" value="af">
                Afrikaans (WhatsApp messages for this booking are sent in Afrikaans; the client is also set to Afrikaans)
            </label>
        </div>

        <div class="form-group">
            <label for="description">Additional Notes</label>
            <textarea id="description" name="description" placeholder="Any special instructions..."><?= $prefill_description ?></textarea>
            <small id="airportNoticeHint" class="at-help-text hidden">✈️ Airport pickup detected — this will be added to the notes automatically: "<?= htmlspecialchars($airport_pickup_notice) ?>"</small>
        </div>

        <!-- Passenger details (same collapsible panel as Allocate Driver; collapsed unless prefilled — rarely used) -->
        <div class="menu-section">
            <h3 class="menu-toggle" data-target="passenger-section">👤 Passenger Details</h3>
            <div id="passenger-section" class="section-body<?= $pickupPersonOpen ? '' : ' hidden' ?>">
                <div class="form-row">
                    <div class="form-group">
                        <label for="passengerName" class="manage-driver-label">Passenger Name</label>
                        <input type="text" id="passengerName" name="passenger_name"
                            value="<?= $prefill_passenger_name ?>">
                    </div>
                    <div class="form-group">
                        <label for="passengerPhone" class="manage-driver-label">Passenger Phone</label>
                        <input type="tel" id="passengerPhone" name="passenger_phone"
                            value="<?= $prefill_passenger_phone ?>">
                    </div>
                </div>
            </div>
        </div>

        <!-- Driver Allocation (same panel as Manage Driver on the booking view) -->
        <div class="menu-section">
            <h3 class="menu-toggle" data-target="manage-driver-section">🚗 Allocate Driver<span class="driver-allocated-badge hidden" id="driverBadge"></span></h3>
            <div id="manage-driver-section" class="section-body<?= $prefill_driver_id > 0 ? '' : ' hidden' ?>">
                <div class="manage-driver-fields">
                    <div>
                        <label for="driver-select" class="manage-driver-label">Driver</label>
                        <select id="driver-select" name="driver_id">
                            <option value="">— No driver —</option>
                            <?php foreach ($drivers as $driver): ?>
                                <option value="<?= htmlspecialchars($driver['id']) ?>"<?= (int) $driver['id'] === $prefill_driver_id ? ' selected' : '' ?>>
                                    <?= htmlspecialchars($driver['name']) ?>
                                    <?= $driver['phone'] ? ' (' . htmlspecialchars($driver['phone']) . ')' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div id="bookingFeePctGroup" class="hidden">
                        <label for="booking-fee-pct-select" class="manage-driver-label">Booking Fee</label>
                        <select id="booking-fee-pct-select" name="booking_fee_pct">
                            <?php foreach ($feePctOptions as $opt): ?>
                                <option value="<?= $opt ?>" <?= ($opt === $prefill_fee_pct) ? 'selected' : '' ?>>
                                    <?= $opt === 0 ? '0% — No booking fee' : $opt . '%' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="form-group hidden" id="driverLegGroup">
                    <label for="driver-leg-select" class="manage-driver-label">Driver does</label>
                    <select id="driver-leg-select" name="driver_leg">
                        <option value="whole" selected>Whole trip</option>
                        <option value="outbound">Outbound only (half the cost)</option>
                        <option value="return">Return only (half the cost)</option>
                    </select>
                </div>
                <div class="form-group hidden" id="bookingFeeNote">
                    <small id="bookingFeeDisplay"></small>
                </div>
                <div class="form-group hidden" id="driverNotesGroup">
                    <label for="driver-notes-input" class="manage-driver-label">Driver Notes</label>
                    <textarea id="driver-notes-input" name="driver_notes" rows="3"
                        placeholder="Instructions for the driver..."><?= $prefill_driver_notes ?></textarea>
                </div>
            </div>
        </div>

        <button type="submit" class="btn" id="submitBtn">🚗 Create Booking</button>
    </form>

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
        document.getElementById('date').min = new Date().toISOString().split('T')[0];

        // Everything Add and Edit do the same way: assets/js/booking-form.js
        AtBookingForm.init({
            apiUrl: '<?= BASE_URL ?>/modules/Bookings/api/index.php',
            form: '#bookingForm',
            feeNote: 'stored when the booking is saved.',
            discountPct: <?= json_encode($sameDayDiscountPct) ?>,
            afterHours: {
                start: <?= json_encode(substr((string) getSystemVariable($pdo, 'after_hours_start'), 0, 5)) ?>,
                end: <?= json_encode(substr((string) getSystemVariable($pdo, 'after_hours_end'), 0, 5)) ?>,
                charge: <?= json_encode((float) getSystemVariable($pdo, 'after_hours_charge')) ?>
            }
        });

        // Prefill from prebooking conversion
        var prefillTime  = <?= json_encode($prefill_start_time) ?>;
        var prefillPickup = <?= json_encode($prefill_pickup) ?>;
        var prefillDest  = <?= json_encode($prefill_destination) ?>;
        var prefillCost  = <?= json_encode($prefill_cost) ?>;

        if (prefillTime) {
            $('#startTime').val(prefillTime.substr(0, 5));
        }
        const contactSearch = $('#contactSearch');
        const suggestionsBox = $('#contactSuggestions');
        const contactIdInput = $('#contact_id');
        const contactNameInput = $('#contact_name');

        let clients = <?= json_encode($contacts ?: []) ?>;
        let selected = -1;

        const prefillId = <?= $prefill_contact_id ?: 'null' ?>;
        if (prefillId !== null) {
            const client = clients.find(c => c.id === prefillId);
            if (client) {
                contactSearch.val(client.name);
                contactIdInput.val(client.id);
                contactNameInput.val(client.name);
                $('#phone').val(client.phone || '');
                $('#language').prop('checked', client.language === 'af');

                const pickupSelect = $('#pickup');
                pickupSelect.empty();
                if (client.address) {
                    pickupSelect.append(`<option value="${escapeHtml(client.address)}" selected>${escapeHtml(client.address)}</option>`);
                } else {
                    pickupSelect.append('<option value="" selected>Choose pickup location...</option>');
                }
                pickupSelect.append('<option value="other">Other</option>');
            }
        }

        contactSearch.on('input focus', function () {
            const query = $(this).val().trim().toLowerCase();
            if (query.length === 0) {
                suggestionsBox.hide();
                return;
            }
            const filtered = clients.filter(c =>
                (c.name && c.name.toLowerCase().includes(query)) ||
                (c.phone && c.phone.toLowerCase().includes(query))
            );
            suggestionsBox.empty();
            if (filtered.length > 0) {
                selected = -1;
                filtered.forEach(client => {
                    const archivedNote = client.is_archived == 1
                        ? '<br><small class="archived-note">📦 archived — booking them will reactivate this client</small>'
                        : '';
                    const item = $(`<div class="suggestion-item">${escapeHtml(client.name)}<br><small>${escapeHtml(client.phone || '')}</small><br><small>${escapeHtml(client.address || '')}</small>${archivedNote}</div>`);
                    item.data('client', client);
                    item.on('click', function () {
                        selectClient($(this).data('client'));
                    });
                    suggestionsBox.append(item);
                });
                suggestionsBox.show();
            } else {
                suggestionsBox.html('<div class="suggestion-item">No clients found</div>').show();
            }
        });

        contactSearch.on('keydown', function (e) {
            const items = suggestionsBox.find('.suggestion-item');
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                selected = Math.min(selected + 1, items.length - 1);
                highlight(items);
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                selected = Math.max(selected - 1, -1);
                highlight(items);
            } else if (e.key === 'Enter' && selected >= 0) {
                e.preventDefault();
                selectClient(items.eq(selected).data('client'));
            }
        });

        function highlight(items) {
            items.removeClass('active');
            if (selected >= 0) {
                items.eq(selected).addClass('active');
            }
        }

        function selectClient(client) {
            contactSearch.val(client.name);
            contactIdInput.val(client.id);
            contactNameInput.val(client.name);
            $('#phone').val(client.phone || '');
            $('#language').prop('checked', client.language === 'af');

            const pickupSelect = $('#pickup');
            pickupSelect.empty();
            if (client.address) {
                pickupSelect.append(`<option value="${escapeHtml(client.address)}" selected>${escapeHtml(client.address)}</option>`);
            } else {
                pickupSelect.append('<option value="" selected>Choose pickup location...</option>');
            }
            pickupSelect.append('<option value="other">Other</option>');
            pickupSelect.trigger('change');

            suggestionsBox.hide();
        }

        $(document).on('click', function (e) {
            if (!$(e.target).closest('#contactSearch, #contactSuggestions').length) {
                suggestionsBox.hide();
            }
        });

        $(document).on('keydown', function (e) {
            if (e.key === 'Escape') {
                suggestionsBox.hide();
            }
        });

        // Apply prebooking prefill for destination and cost after destinations list is populated
        if (prefillPickup) {
            var pickupSel = $('#pickup');
            if (pickupSel.find('option[value="' + prefillPickup + '"]').length) {
                pickupSel.val(prefillPickup).trigger('change');
            } else {
                pickupSel.val('other').trigger('change');
                $('#otherPickup').val(prefillPickup);
            }
        }
        if (prefillDest) {
            var destSelect = $('#destination');
            if (destSelect.find('option[value="' + prefillDest + '"]').length) {
                destSelect.val(prefillDest).trigger('change');
            } else {
                destSelect.val('other').trigger('change');
                $('#otherDestination').val(prefillDest);
            }
        }
        if (prefillCost) {
            var costSelect = $('#cost');
            if (costSelect.find('option[value="' + prefillCost + '"]').length) {
                costSelect.val(prefillCost).trigger('change');
            } else {
                costSelect.val('other').trigger('change');
                $('#otherCost').val(prefillCost);
            }
        }

        AtBookingForm.start();

        // Form submit
        $('#bookingForm').on('submit', async function (e) {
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
                url: '<?= BASE_URL ?>/modules/Bookings/api/index.php?action=add',
                data: formData,
                dataType: 'json',
                success: function (response) {
                    loading.hide();
                    submitBtn.show();
                    if (response.success && response.booking_id) {
                        $('#result').html('<div class="success-message">' + response.message + '</div>');
                        // replace(): the filled-in form leaves the history, so Back does not return to it
                        setTimeout(function () {
                            window.location.replace('<?= BASE_URL ?>/modules/Bookings/view.php?id=' + response.booking_id);
                        }, 500);
                    } else {
                        $('#result').html('<div class="error-message">' + (response.message || 'Failed to create booking.') + '</div>');
                    }
                },
                error: function (xhr) {
                    loading.hide();
                    var dup = xhr.responseJSON;
                    if (dup && dup.duplicate && dup.booking_id) {
                        // This form was already saved: no second booking, only a link to the first one
                        $('#result').html('<div class="error-message">⚠️ ' + escapeHtml(dup.message) +
                            ' <a href="<?= BASE_URL ?>/modules/Bookings/view.php?id=' + parseInt(dup.booking_id, 10) +
                            '"><strong>Open booking #' + parseInt(dup.booking_id, 10) + '</strong></a></div>');
                        return;
                    }
                    submitBtn.show();
                    $('#result').html('<div class="error-message">❌ Error: ' + (xhr.responseText || 'Unknown error') + '</div>');
                }
            });
        });

        // Live distance check under the destination (assets/js/booking-distance.js)
        AtBookingDistance.init({ url: '<?= BASE_URL ?>/modules/Bookings/api/index.php', note: '#distanceNote' });
    });
</script>

<?php include ROOT_DIR . '/includes/footer.php'; ?>
