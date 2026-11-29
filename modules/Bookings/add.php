<?php
// modules/Bookings/add.php
$page_title = 'Add Booking';
$page_subtitle = 'Add Booking';
$show_breadcrumb = true;

// Bootstrap config (two levels up from modules/Bookings/)
require_once __DIR__ . '/../../config.php';
require_once ROOT_DIR . '/includes/auth.php';
require_once ROOT_DIR . '/includes/helpers.php';
require_once __DIR__ . '/helpers.php';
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
$airport_pickup_notice = (string) getSystemVariable($pdo, 'airport_pickup_notice');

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
$from_prebooking      = isset($_GET['from_prebooking']) ? (int) $_GET['from_prebooking'] : 0;

// Same-day round trip from Book Again: the cost passed in is the one-way fare and the page works out the
// discounted total. keep_cost=1 (Repeat of a same-day booking) passes the finished total, which is kept as it is.
$prefill_same_day   = isset($_GET['same_day_return']) && $_GET['same_day_return'] === '1';
$prefill_keep_cost  = isset($_GET['keep_cost']) && $_GET['keep_cost'] === '1';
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

<div class="form-container">
    <form id="bookingForm">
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
            <label for="cost">Cost <span class="required">*</span></label>
            <select id="cost" name="cost" required>
                <option value="">Select cost...</option>
                <?php foreach ($costs as $cost): ?>
                    <option value="<?= htmlspecialchars($cost['amount']) ?>">
                        R<?= htmlspecialchars(number_format($cost['amount'], 2)) ?>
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
            <small id="sameDayCostHint" class="at-help-text hidden"></small>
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

        <!-- Payment Received -->
        <div class="form-group">
            <label>
                <input type="checkbox" id="payment_received" name="payment_received" value="1">
                Payment Received
            </label>
        </div>

        <div class="form-group">
            <label for="flightNumber">Flight Number (if applicable)</label>
            <input type="text" id="flightNumber" name="flight_number">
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
        document.getElementById('date').min = new Date().toISOString().split('T')[0];

        // ⚠️ Overlap check — soft warning only, never blocks saving
        var overlapCheckTimer = null;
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
                    data: { action: 'check_overlap', trip_date: date, start_time: time, duration: duration },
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

        // Prefill from prebooking conversion
        var prefillTime  = <?= json_encode($prefill_start_time) ?>;
        var prefillPickup = <?= json_encode($prefill_pickup) ?>;
        var prefillDest  = <?= json_encode($prefill_destination) ?>;
        var prefillCost  = <?= json_encode($prefill_cost) ?>;

        // After-hours surcharge check
        var afterHoursStart  = <?= json_encode(substr((string) getSystemVariable($pdo, 'after_hours_start'), 0, 5)) ?>;
        var afterHoursEnd    = <?= json_encode(substr((string) getSystemVariable($pdo, 'after_hours_end'), 0, 5)) ?>;
        var afterHoursCharge = <?= json_encode((float) getSystemVariable($pdo, 'after_hours_charge')) ?>;

        // Same-day round trip: two one-way fares less the discount, rounded to the nearest R10
        var sameDayDiscountPct = <?= json_encode($sameDayDiscountPct) ?>;
        var prefillSameDay = <?= json_encode($prefill_same_day) ?>;
        var prefillKeepCost = <?= json_encode($prefill_keep_cost) ?>;
        var oneWayFare = null;       // the fare picked before the box was ticked, put back when it is unticked
        var roundTripWasAuto = false; // the Round trip box was ticked by this box, so unticking this one clears it

        function isAfterHours(time) {
            if (!time) return false;
            if (afterHoursStart <= afterHoursEnd) {
                return time >= afterHoursStart && time < afterHoursEnd;
            }
            return time >= afterHoursStart || time < afterHoursEnd;
        }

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

        // Toggle "Other" fields
        $('#pickup').on('change', function () {
            if ($(this).val() === 'other') {
                $('#otherPickupGroup').removeClass('hidden');
                $('#otherPickup').prop('required', true);
            } else {
                $('#otherPickupGroup').addClass('hidden');
                $('#otherPickup').prop('required', false);
            }
        });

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

        $('#cost').on('change', function () {
            if ($(this).val() === 'other') {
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

        // Allocate Driver panel: collapsed until opened, like Manage Driver on the booking view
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
                $('#bookingFeeDisplay').text('Booking fee: R' + fee.toFixed(2) + ' (' + (singleLeg ? 'half the cost' : 'cost') + ' × ' + pct + '%), stored when the booking is saved.');
            }
        }

        // Trigger initial state
        $('#pickup').trigger('change');
        $('#destination').trigger('change');
        $('#cost').trigger('change');
        updateDriverSections();
        updateBookingFee();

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
                hint.text('One-way fare R' + fare.toFixed(2) + ' × 2, less ' + sameDayDiscountPct + '%, to the nearest R10 = R' +
                    total.toFixed(2) + '. You can still change the cost.').removeClass('hidden');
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

        if (prefillSameDay) {
            if (prefillKeepCost) {
                $('#sameDayCostHint').text('Cost kept from the original booking.').removeClass('hidden');
            } else {
                applySameDay(true);
            }
        }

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
                $('<input type="hidden" id="durationAuto" name="duration">').appendTo('#bookingForm');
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

        // Form submit
        $('#bookingForm').on('submit', function (e) {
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
                url: '<?= BASE_URL ?>/modules/Bookings/api/index.php?action=add',
                data: formData,
                dataType: 'json',
                success: function (response) {
                    loading.hide();
                    submitBtn.show();
                    if (response.success && response.booking_id) {
                        $('#result').html('<div class="success-message">' + response.message + '</div>');
                        setTimeout(function () {
                            window.location.href = '<?= BASE_URL ?>/modules/Bookings/view.php?id=' + response.booking_id;
                        }, 500);
                    } else {
                        $('#result').html('<div class="error-message">' + (response.message || 'Failed to create booking.') + '</div>');
                    }
                },
                error: function (xhr) {
                    loading.hide();
                    submitBtn.show();
                    $('#result').html('<div class="error-message">❌ Error: ' + (xhr.responseText || 'Unknown error') + '</div>');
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
</script>

<?php include ROOT_DIR . '/includes/footer.php'; ?>
