<?php
// modules/Bookings/view.php
// Show map: a tap-to-load route map, pickup (A) to destination (B), with the way back on round trips.

$page_title = 'Booking Details';
$show_breadcrumb = true;

require_once __DIR__ . '/../../config.php';
require_once ROOT_DIR . '/includes/logger.php';
require_once ROOT_DIR . '/includes/auth.php';
require_once ROOT_DIR . '/includes/helpers.php';
require_once __DIR__ . '/helpers.php';
require_once ROOT_DIR . '/modules/WhatsApp/helpers.php';
$breadcrumb = buildBreadcrumb([
    ['label' => 'Bookings', 'url' => BASE_URL . '/modules/Bookings/'],
    ['label' => 'Booking Details'],
]);

include ROOT_DIR . '/includes/header.php';

$booking = null;
$error_message = '';
$groupCandidates = [];

if (isset($_GET['id'])) {
    $bookingId = intval($_GET['id']);
    if ($bookingId > 0) {
        try {
            $booking = getBookingById($pdo, $bookingId);

            if ($booking) {
                $booking['pickup_location'] = $booking['was_swapped'] ? $booking['original_destination'] : $booking['original_pickup'];
                $booking['destination'] = $booking['was_swapped'] ? $booking['original_pickup'] : $booking['original_destination'];

                $showGpsButton = empty($booking['pickup_is_custom']);

                // The client's saved GPS pin belongs to their home address: the pickup side
                // normally, the destination side when swapped (same rule as buildWazeUrls()).
                // Not applicable when the pickup is a custom "other" address.
                $hasGps = !empty($booking['client_pickup_lat']) && !empty($booking['client_pickup_lng']);
                $gpsPinSide = ($hasGps && $showGpsButton)
                    ? ($booking['was_swapped'] ? 'destination' : 'pickup')
                    : null;

                // Waze URLs (GPS-aware and swap-aware) — shared with the driver WhatsApp message
                $wazeUrls = buildWazeUrls($booking);
                $wazePickupUrl = $wazeUrls['pickup'];
                $wazeDestUrl   = $wazeUrls['destination'];

                // Fetch drivers and booking fee for the Manage Driver section
                $driversStmt = $pdo->query("SELECT id, name, phone FROM drivers WHERE active = 1 ORDER BY name ASC");
                $drivers = $driversStmt->fetchAll(PDO::FETCH_ASSOC);

                // Booking fee dropdown: options (0–30) and this booking's current choice (default = apex_booking_fee_pct system variable)
                $feePctOptions = getBookingFeePctOptions();
                $selectedFeePct = getBookingFeePctForForm($booking, getDefaultBookingFeePct($pdo));

                // Same "against all bookings" overlap rule as add/edit/index/reports
                $bookingOverlaps = getBookingOverlapsForDates($pdo, [$booking['trip_date']])[$booking['id']] ?? [];

                // Other bookings made for this client in the same session, for the combined WhatsApp message
                $groupCandidates = getWhatsAppRecentClientBookings($pdo, $booking);
            } else {
                $error_message = "Booking not found.";
            }
        } catch (PDOException $e) {
            logError('BOOKINGS', 'BookingDetail error: ' . $e->getMessage());
            $error_message = "Failed to load booking.";
        }
    } else {
        $error_message = "Invalid booking ID.";
    }
} else {
    $error_message = "No booking ID provided.";
}
?>

<?php if ($booking): ?>
    <?php
    $now = new DateTime('now', new DateTimeZone(TIME_ZONE));
    $tripDate = new DateTime($booking['trip_date']);
    $today = $now->format('Y-m-d');
    $isToday = ($booking['trip_date'] === $today);
    $isPast = ($tripDate < $now && !$isToday);

    $showStatusButton = false;
    $statusButtonText = '';

    if ($booking['status'] === 'completed') {
        if ($isToday) {
            $showStatusButton = true;
            $statusButtonText = 'Undo Done';
        }
    } else {
        if ($isToday || $isPast) {
            $showStatusButton = true;
            $statusButtonText = 'Mark as Done';
        }
    }
    ?>

    <?php if (!empty($bookingOverlaps)): ?>
        <div class="at-overlap-warning at-overlap-top">
            ⚠️ This booking overlaps with:
            <?php foreach ($bookingOverlaps as $o): ?>
                <div class="at-overlap-item">
                    <?= htmlspecialchars($o['start_time']) ?>–<?= htmlspecialchars($o['end_time']) ?>
                    — <?= htmlspecialchars($o['client_name']) ?>
                    (<?= $o['driver_name'] ? 'Driver: ' . htmlspecialchars($o['driver_name']) : 'No driver assigned' ?>)
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div class="booking-detail-grid">
        <div class="detail-item">
            <strong>Client:</strong> <?= htmlspecialchars($booking['client_name']) ?>
            <?php if (($booking['client_language'] ?? 'en') === 'af'): ?>
                <span class="at-wa-badge">🇿🇦 Afrikaans</span>
            <?php endif; ?>
        </div>
        <div class="detail-item">
            <strong>Phone:</strong> <?= htmlspecialchars($booking['client_phone']) ?>
        </div>
        <?php
        $passengerName = trim($booking['passenger_name'] ?? '');
        $showPassenger = $passengerName !== '' && strcasecmp($passengerName, trim($booking['client_name'] ?? '')) !== 0;
        ?>
        <?php if ($showPassenger): ?>
        <div class="detail-item full-width">
            <strong>Picking Up:</strong> <?= htmlspecialchars($passengerName) ?><?php if (!empty($booking['passenger_phone'])): ?>
                — <?= htmlspecialchars($booking['passenger_phone']) ?>
            <?php endif; ?>
        </div>
        <?php endif; ?>
        <div class="detail-item">
            <strong>Date:</strong> <?= formatDate($booking['trip_date']) ?>
        </div>
        <div class="detail-item">
            <strong>Time:</strong> <?= date('H:i', strtotime($booking['start_time'])) ?>
        </div>
        <?php if (!empty($booking['is_same_day_return'])): ?>
        <div class="detail-item">
            <strong>Return Pickup:</strong>
            ↩️ <?= !empty($booking['return_pickup_time'])
                ? e(date('H:i', strtotime($booking['return_pickup_time']))) . ' from ' . e($booking['destination'])
                : 'time to be confirmed' ?>
        </div>
        <?php endif; ?>
        <div class="detail-item full-width">
            <strong>Pickup:</strong> <?= htmlspecialchars($booking['pickup_location']) ?>
            <?php if ($gpsPinSide === 'pickup'): ?><span title="GPS marked">📍</span><?php endif; ?>
            <a href="<?= htmlspecialchars($wazePickupUrl) ?>" target="_blank"
                class="map-link">Waze</a>
        </div>
        <div class="detail-item full-width">
            <strong>Destination:</strong> <?= htmlspecialchars($booking['destination']) ?>
            <?php if ($gpsPinSide === 'destination'): ?><span title="GPS marked">📍</span><?php endif; ?>
            <a href="<?= htmlspecialchars($wazeDestUrl) ?>" target="_blank"
                class="map-link">Waze</a>
        </div>
        <!-- Route map: loaded only when tapped (assets/js/trip-map.js, Bookings API route_map) -->
        <div class="detail-item full-width">
            <button type="button" id="at-booking-map-btn" class="page-action-btn toggle">🗺️ Show map</button>
            <div id="at-booking-map" class="at-trip-map" hidden></div>
            <div id="at-booking-map-info" class="at-addr-note"></div>
        </div>
        <div class="detail-item">
            <strong>Cost:</strong> <?= formatMoney((float) $booking['cost']) ?>
        </div>
        <?php
            $viewRatePerKm = (float) getSystemVariable($pdo, 'rate_per_km');
            $viewCalculatedCost = ($booking['distance_km'] !== null && $viewRatePerKm > 0)
                ? (float) $booking['distance_km'] * $viewRatePerKm
                : null;
        ?>
        <div class="detail-item">
            <strong>Payment Method:</strong>
            <?php $viewPaymentMethod = normalizePaymentMethod($booking['payment_method'] ?? ''); ?>
            <select class="at-payment-method-select" data-id="<?= (int) $booking['id'] ?>" data-previous="<?= e($viewPaymentMethod) ?>" aria-label="Payment method">
                <?php foreach (array_keys(PAYMENT_METHODS) as $method): ?>
                    <option value="<?= e($method) ?>"<?= $method === $viewPaymentMethod ? ' selected' : '' ?>><?= e(paymentMethodBadge($method)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="detail-item">
            <strong>Prepaid:</strong>
            <label class="at-paid-toggle" title="Tick when the client has prepaid">
                <input type="checkbox" class="at-paid-check" data-id="<?= (int) $booking['id'] ?>"<?= !empty($booking['payment_received']) ? ' checked' : '' ?>>
                <span>Client has prepaid</span>
            </label>
        </div>
        <div id="payment-result" class="full-width"></div>
        <div class="detail-item">
            <strong>Flight:</strong>
            <?php
            if (!empty($booking['flight_number'])):
                $flightradar_link = buildFlightradarUrl($booking['flight_number']);
                ?>
                <?= htmlspecialchars($booking['flight_number']) ?>
                <a href="<?= $flightradar_link ?>" target="_blank" class="map-link">Track Flight</a>
            <?php endif; ?>
        </div>
        <div class="detail-item full-width">
            <strong>Notes:</strong> <?= nl2br(htmlspecialchars(appendAfterHoursNotice($pdo, $booking['after_hours_charge'] ?? null, appendAirportPickupNotice($pdo, $booking['pickup_location'], $booking['description'])) ?: 'None')) ?>
        </div>
        <?php if (!empty($booking['driver_name'])): ?>
        <div class="detail-item">
            <strong>Driver:</strong> 🚗 <?= htmlspecialchars($booking['driver_name']) ?>
        </div>
        <?php endif; ?>

        <!-- Gate Code -->
        <div class="detail-item full-width">
            <strong>Gate Code:</strong>
            <div class="gate-code-row">
                <textarea id="gate_code" name="gate_code" rows="2"
                    class="gate-code-textarea"><?= htmlspecialchars($booking['gate_code'] ?? '') ?></textarea>
                <button id="saveGateCodeBtn" class="page-action-btn save">
                    💾 Save
                </button>
            </div>
            <div id="gate-code-result"></div>
            <?php if ($showGpsButton && !$hasGps): ?>
            <!-- Client's home pickup with no GPS pin: warn while a gate code is filled in -->
            <div id="gate-code-pin-warning" class="at-gate-pin-warning"<?= trim((string) ($booking['gate_code'] ?? '')) === '' ? ' hidden' : '' ?>>
                ⚠️ No GPS pin for this address. Tap <strong>Mark Pickup GPS</strong> below when you're at the gate.
            </div>
            <?php endif; ?>
        </div>

        <?php if ($showGpsButton): ?>
        <!-- Pickup GPS -->
        <div class="detail-item full-width">
            <strong>Pickup GPS:</strong>
            <div class="gate-code-row at-gps-pin-row">
                <button id="markGpsBtn" class="page-action-btn <?= $hasGps ? 'toggle' : 'save' ?>">
                    📍 <?= $hasGps ? 'Update Pickup GPS' : 'Mark Pickup GPS' ?>
                </button>
                <?php if ($hasGps): ?>
                <button type="button" id="deleteGpsBtn" class="page-action-btn delete">🗑️ Delete pin</button>
                <?php endif; ?>
            </div>
            <?php if ($hasGps): ?>
            <div class="at-pin-delete-confirm" id="deleteGpsConfirm" hidden>
                Delete this client's GPS pin? Waze and distances will use the address as typed again.
                <div class="at-pin-delete-actions">
                    <button type="button" class="page-action-btn delete" id="deleteGpsYes">Yes, delete</button>
                    <button type="button" class="page-action-btn back" id="deleteGpsNo">Cancel</button>
                </div>
            </div>
            <?php endif; ?>
            <div id="gps-result"></div>
        </div>
        <?php endif; ?>
    </div>

    <!-- Action Buttons -->
    <div class="invoice-actions">
        <?php if ($showStatusButton): ?>
            <button id="toggleStatusBtn" class="page-action-btn <?= $booking['status'] === 'completed' ? 'save' : 'toggle' ?>"
                data-status="<?= htmlspecialchars($booking['status']) ?>">
                <?= $booking['status'] === 'completed' ? 'Undo Done' : 'Mark Done' ?>
            </button>
        <?php endif; ?>
        <?php
        // WhatsApp dropdown: every message set up under WhatsApp Messages, filled in for this booking.
        // The passenger messages (sent to the passenger's number) follow under their own heading,
        // only when the booking has a separate passenger with a usable number. A trip tomorrow also
        // gets a "Tomorrow reminder" to the client and to the passenger.
        echo renderWhatsAppMenu(
            formatPhoneNumberForWhatsApp($booking['client_phone']),
            addWhatsAppTomorrowReminders($pdo, $booking, array_merge(getWhatsAppBookingMessages($pdo, $booking), getWhatsAppPassengerMessages($pdo, $booking))),
            (int) $booking['id'],
            (int) $booking['contact_id']
        );
        // Combined message: needs at least two bookings made around the same time and a phone number on file
        $showGroupButton = count($groupCandidates) >= 2 && trim((string) ($booking['client_phone'] ?? '')) !== '';
        ?>
        <?php if ($showGroupButton): ?>
            <button type="button" id="groupWaBtn" class="page-action-btn whatsapp">💬 Combined message (<?= count($groupCandidates) ?>)</button>
        <?php endif; ?>
        <a href="<?= BASE_URL ?>/modules/Bookings/edit.php?id=<?= (int) $booking['id'] ?>" class="page-action-btn edit">✏️
            Edit Booking</a>
    </div>

    <!-- More Actions (collapsible) -->
    <div class="menu-section">
        <h3 class="menu-toggle" data-target="more-actions-section">⚙️ More Actions</h3>
        <div id="more-actions-section" class="section-content--padded">
            <div class="more-actions-row">
                <a href="<?= BASE_URL ?>/modules/Clients/bookings.php?id=<?= (int) $booking['contact_id'] ?>"
                    class="page-action-btn view-details-btn">📅 All Client Bookings</a>
                <a href="javascript:void(0)" id="bookAgainBtn" class="page-action-btn rebook">➕ Book Again</a>
                <a href="<?= BASE_URL ?>/modules/Bookings/invoice.php?id=<?= (int) $booking['id'] ?>" target="_blank"
                    class="page-action-btn invoice">📄 View Invoice</a>
                <a href="javascript:void(0)" id="deleteBookingBtn" class="page-action-btn delete">🗑️ Delete Booking</a>
            </div>
        </div>
    </div>

    <?php
    // Book Again URLs. Values are double-encoded on purpose: add.php runs urldecode()
    // on values PHP has already decoded, which would turn a "+27..." phone into " 27...".
    // Cost is the base fare (after-hours surcharge excluded), same as edit.php, so the
    // surcharge prompt on add.php doesn't charge it twice. The payment method is copied on
    // all choices; "Prepaid" never is (a new trip hasn't been paid yet).
    // Flight number, time and passenger details are copied only when ticked in the modal (passenger is ticked
    // by default); date, notes and driver never are. Repeat keeps the round-trip flag. For a
    // same-day round trip the cost passed is the stored one-way fare, and the add page works the total out again;
    // an adjusted total (or the saved total, when the fare was never stored) goes along as same_day_total.
    // The Same day round trip choice starts from the one-way fare, so it is not offered for a booking that
    // already is one.
    $bookAgainUrl = function (array $params): string {
        $parts = [];
        foreach ($params as $key => $value) {
            if ($value === '' || $value === null) {
                continue;
            }
            $parts[] = rawurlencode($key) . '=' . rawurlencode(rawurlencode((string) $value));
        }
        return BASE_URL . '/modules/Bookings/add.php?' . implode('&', $parts);
    };
    // Query string pieces for the carry-over ticks: double-encoded for the booking form (see above),
    // encoded once for the prebooking form, which doesn't urldecode() again
    $bookAgainQuery = function (array $params, bool $double): string {
        $out = '';
        foreach ($params as $key => $value) {
            if ($value === '' || $value === null) {
                continue;
            }
            $encoded = rawurlencode((string) $value);
            $out .= '&' . rawurlencode($key) . '=' . ($double ? rawurlencode($encoded) : $encoded);
        }
        return $out;
    };

    $bookAgainBaseCost = round((float) $booking['cost'] - (float) ($booking['after_hours_charge'] ?? 0), 2);
    $bookAgainIsSameDay = !empty($booking['is_same_day_return']);
    $bookAgainFare = ($bookAgainIsSameDay && isset($booking['one_way_fare']) && (float) $booking['one_way_fare'] > 0)
        ? round((float) $booking['one_way_fare'], 2) : null;
    // The one-way cost to start from: the stored fare on a same-day round trip (none if not known), else the cost
    $bookAgainOneWay = $bookAgainIsSameDay ? $bookAgainFare : ($bookAgainBaseCost > 0 ? $bookAgainBaseCost : null);
    // An adjusted same-day total to carry over: when the saved total isn't what the fare calculates to today
    $bookAgainSameDayTotal = '';
    if ($bookAgainIsSameDay) {
        $calc = $bookAgainFare !== null
            ? calculateSameDayReturnCost($bookAgainFare, (float) getSystemVariable($pdo, 'round_trip_discount_pct'))
            : null;
        if ($calc === null || abs($calc - $bookAgainBaseCost) > 0.009) {
            $bookAgainSameDayTotal = number_format($bookAgainBaseCost, 2, '.', '');
        }
    }
    $bookAgainClient = [
        'contact_id'   => (int) $booking['contact_id'],
        'contact_name' => $booking['client_name'],
    ];
    $bookAgainPayment = [
        'payment_method' => $booking['payment_method'] ?? '',
    ];
    $bookAgainTrip = [
        'pickup'          => $booking['original_pickup'] ?? '',
        'destination'     => $booking['original_destination'] ?? '',
        'cost'            => $bookAgainOneWay !== null ? number_format($bookAgainOneWay, 2, '.', '') : '',
    ];

    // Carry-over ticks, shown only for what this booking has
    $bookAgainPassengerName  = trim($booking['passenger_name'] ?? '');
    $bookAgainPassengerPhone = trim($booking['passenger_phone'] ?? '');
    $bookAgainCarry = [];
    if (trim($booking['flight_number'] ?? '') !== '') {
        $bookAgainCarry[] = ['icon' => '✈️', 'label' => 'Flight details', 'detail' => trim($booking['flight_number']),
            'checked' => false, 'params' => ['flight_number' => trim($booking['flight_number'])]];
    }
    if (!empty($booking['start_time'])) {
        $bookAgainTime = date('H:i', strtotime($booking['start_time']));
        $bookAgainCarry[] = ['icon' => '🕒', 'label' => 'Time', 'detail' => $bookAgainTime,
            'checked' => false, 'params' => ['start_time' => $bookAgainTime]];
    }
    if ($bookAgainPassengerName !== '' || $bookAgainPassengerPhone !== '') {
        $bookAgainCarry[] = ['icon' => '👤', 'label' => 'Passenger details',
            'detail' => trim($bookAgainPassengerName . ', ' . $bookAgainPassengerPhone, ', '),
            'checked' => true, 'params' => ['passenger_name' => $bookAgainPassengerName, 'passenger_phone' => $bookAgainPassengerPhone]];
    }

    $bookAgainNewUrl    = $bookAgainUrl($bookAgainClient + $bookAgainPayment);
    $bookAgainRepeatUrl = $bookAgainUrl($bookAgainClient + $bookAgainPayment + $bookAgainTrip + [
        'swap_locations'  => !empty($booking['was_swapped']) ? '1' : '',
        'round_trip'      => !empty($booking['is_round_trip']) ? '1' : '',
        'same_day_return' => $bookAgainIsSameDay ? '1' : '',
        'same_day_total'  => $bookAgainSameDayTotal,
    ]);
    $bookAgainSameDayUrl = $bookAgainUrl($bookAgainClient + $bookAgainPayment + $bookAgainTrip + [
        'swap_locations'  => !empty($booking['was_swapped']) ? '1' : '',
        'same_day_return' => '1',
    ]);
    $bookAgainDiscountPct = (float) getSystemVariable($pdo, 'round_trip_discount_pct');
    $bookAgainReturnUrl = $bookAgainUrl($bookAgainClient + $bookAgainPayment + $bookAgainTrip + [
        'swap_locations' => !empty($booking['was_swapped']) ? '' : '1',
    ]);
    // Prebooking: same client, route and cost as a tentative booking (prebookings have no payment method)
    $bookAgainPrebookingUrl = BASE_URL . '/modules/Prebookings/add.php?' . ltrim($bookAgainQuery($bookAgainClient + $bookAgainTrip + [
        'swap_locations' => !empty($booking['was_swapped']) ? '1' : '',
    ], false), '&');
    ?>

    <!-- Book Again Modal -->
    <div id="bookAgainModal" class="modal-overlay">
        <div class="modal-content">
            <h3>Book Again</h3>
            <p>What kind of booking is this?</p>
            <?php if ($bookAgainCarry): ?>
            <div class="at-bookagain-carry">
                <strong>Also carry over:</strong>
                <?php foreach ($bookAgainCarry as $carry): ?>
                <label>
                    <input type="checkbox" class="at-bookagain-carry-check"
                        data-booking="<?= e($bookAgainQuery($carry['params'], true)) ?>"
                        data-prebooking="<?= e($bookAgainQuery($carry['params'], false)) ?>"<?= $carry['checked'] ? ' checked' : '' ?>>
                    <?= e($carry['icon'] . ' ' . $carry['label']) ?> <small>(<?= e($carry['detail']) ?>)</small>
                </label>
                <?php endforeach; ?>
                <small class="at-bookagain-carry-note">Used by every choice except New booking</small>
            </div>
            <?php endif; ?>
            <div class="at-bookagain-choices">
                <a href="<?= htmlspecialchars($bookAgainNewUrl) ?>" class="page-action-btn rebook">
                    🆕 New booking
                    <span class="at-bookagain-hint">Same client and payment method, everything else blank</span>
                </a>
                <a href="<?= htmlspecialchars($bookAgainRepeatUrl) ?>" class="page-action-btn rebook at-bookagain-carry-link" data-kind="booking">
                    🔁 Repeat this trip
                    <span class="at-bookagain-hint">Same route, cost and payment method, plus what's ticked</span>
                </a>
                <?php if (!$bookAgainIsSameDay): ?>
                <a href="<?= htmlspecialchars($bookAgainReturnUrl) ?>" class="page-action-btn rebook at-bookagain-carry-link" data-kind="booking">
                    ↩️ Return trip
                    <span class="at-bookagain-hint">Same as repeat, with pickup and destination swapped</span>
                </a>
                <a href="<?= htmlspecialchars($bookAgainSameDayUrl) ?>" class="page-action-btn rebook at-bookagain-carry-link" data-kind="booking">
                    🔁 Same day round trip
                    <span class="at-bookagain-hint">One booking, there and back the same day: two fares less <?= e((string) $bookAgainDiscountPct) ?>%, with a return pickup time</span>
                </a>
                <?php endif; ?>
                <a href="<?= htmlspecialchars($bookAgainPrebookingUrl) ?>" class="page-action-btn rebook at-bookagain-carry-link" data-kind="prebooking">
                    📋 Prebooking
                    <span class="at-bookagain-hint">Same route and cost as a tentative booking, plus what's ticked</span>
                </a>
            </div>
            <div class="modal-buttons">
                <button type="button" id="cancelBookAgainBtn" class="modal-btn cancel-btn">Cancel</button>
            </div>
        </div>
    </div>

    <?php if ($showGroupButton): ?>
    <!-- Combined WhatsApp message modal -->
    <div id="groupWaModal" class="modal-overlay">
        <div class="modal-content">
            <h3>Combined WhatsApp message</h3>
            <p>Bookings made for <?= e($booking['client_name']) ?> around the same time. Untick any that should not be in the message.</p>
            <div class="at-group-wa-list">
                <?php foreach ($groupCandidates as $candidate): ?>
                    <?php $isThis = (int) $candidate['id'] === (int) $booking['id']; ?>
                    <label class="at-group-wa-item">
                        <input type="checkbox" class="at-group-wa-check at-group-wa-row" value="<?= (int) $candidate['id'] ?>" checked<?= $isThis ? ' disabled' : '' ?>>
                        <span>
                            <?= e(formatDate($candidate['trip_date'])) ?> <?= e(date('H:i', strtotime($candidate['start_time']))) ?>
                            – <?= e($candidate['pickup_location'] . ' → ' . $candidate['destination']) ?>
                            <?= $isThis ? '<em>(this booking)</em>' : '' ?>
                        </span>
                    </label>
                <?php endforeach; ?>
            </div>
            <div id="groupWaNotice"></div>
            <div class="modal-buttons">
                <button type="button" id="groupWaSendBtn" class="modal-btn confirm-btn">💬 Send combined message</button>
                <button type="button" id="cancelGroupWaBtn" class="modal-btn cancel-btn">Cancel</button>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Delete Confirmation Modal -->
    <div id="deleteConfirmationModal" class="modal-overlay">
        <div class="modal-content">
            <h3>Are you sure?</h3>
            <p>This will permanently delete the booking and its Google Calendar event. This action cannot be undone.</p>
            <div class="modal-buttons">
                <button id="confirmDeleteBtn" class="modal-btn confirm-btn">Yes, Delete</button>
                <button id="cancelDeleteBtn" class="modal-btn cancel-btn">Cancel</button>
            </div>
        </div>
    </div>

    <div id="notification-area"></div>
    <!-- Manage Driver -->
    <div class="menu-section">
        <h3 class="menu-toggle" data-target="manage-driver-section">🚗 Manage Driver<?php if (!empty($booking['driver_name'])): ?>
            <span class="driver-allocated-badge"><?= htmlspecialchars($booking['driver_name']) ?></span>
        <?php endif; ?></h3>
        <div id="manage-driver-section" class="section-body hidden">
            <div id="manage-driver-content">
                <div class="manage-driver-fields">
                    <div>
                        <label for="driver-select" class="manage-driver-label">Driver</label>
                        <select id="driver-select">
                            <option value="">— No driver —</option>
                            <?php foreach ($drivers as $driver): ?>
                                <option value="<?= htmlspecialchars($driver['id']) ?>"
                                    <?= ((int)$booking['driver_id'] === (int)$driver['id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($driver['name']) ?>
                                    <?= $driver['phone'] ? ' (' . htmlspecialchars($driver['phone']) . ')' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div id="bookingFeePctGroup"<?= empty($booking['driver_id']) ? ' class="hidden"' : '' ?>>
                        <label for="booking-fee-pct-select" class="manage-driver-label">Booking Fee</label>
                        <select id="booking-fee-pct-select">
                            <?php foreach ($feePctOptions as $opt): ?>
                                <option value="<?= $opt ?>" <?= ($opt === $selectedFeePct) ? 'selected' : '' ?>>
                                    <?= $opt === 0 ? '0% — No booking fee' : $opt . '%' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <?php if (!empty($booking['is_same_day_return'])): ?>
                <div class="form-group<?= empty($booking['driver_id']) ? ' hidden' : '' ?>" id="driverLegGroup">
                    <label for="driver-leg-select" class="manage-driver-label">Driver does</label>
                    <?php $selectedLeg = normalizeDriverLeg($booking['driver_leg'] ?? ''); ?>
                    <select id="driver-leg-select">
                        <option value="whole"<?= $selectedLeg === 'whole' ? ' selected' : '' ?>>Whole trip</option>
                        <option value="outbound"<?= $selectedLeg === 'outbound' ? ' selected' : '' ?>>Outbound only (half the cost)</option>
                        <option value="return"<?= $selectedLeg === 'return' ? ' selected' : '' ?>>Return only (half the cost)</option>
                    </select>
                </div>
                <?php endif; ?>
                <div class="form-group<?= empty($booking['driver_id']) ? ' hidden' : '' ?>" id="bookingFeeNote">
                    <small id="bookingFeeDisplay"></small>
                </div>
                <?php if (!empty($booking['driver_name'])): ?>
                <?php
                // Same logic as the driver WhatsApp message (calculateDriverSettlement in includes/helpers.php)
                $driverSettlement = calculateDriverSettlement($booking);
                ?>
                <div class="form-group">
                    <strong>Driver Due:</strong>
                    <?php if ($driverSettlement['direction'] === 'driver_pays_apex'): ?>
                        💵 Driver pays Apex <?= formatMoney($driverSettlement['amount']) ?>
                    <?php elseif ($driverSettlement['direction'] === 'apex_pays_driver'): ?>
                        📲 Apex pays driver <?= formatMoney($driverSettlement['amount']) ?>
                        <?php if ($driverSettlement['no_booking_fee']): ?>
                            (no booking fee)
                        <?php else: ?>
                            (after <?= formatMoney((float) $driverSettlement['fee']) ?> fee)
                        <?php endif; ?>
                    <?php elseif ($driverSettlement['no_booking_fee']): ?>
                        ✅ Nothing due (cash, no booking fee)
                    <?php else: ?>
                        —
                    <?php endif; ?>
                </div>
                <?php endif; ?>
                <div class="form-group">
                    <label for="driver-notes-input" class="manage-driver-label">Driver Notes</label>
                    <textarea id="driver-notes-input" rows="3"
                        placeholder="Instructions for the driver..."><?= htmlspecialchars($booking['driver_notes'] ?? '') ?></textarea>
                </div>
                <div class="manage-driver-actions">
                    <button id="assign-driver-btn" class="page-action-btn save"><?= !empty($booking['driver_id']) ? '🔄 Update Driver' : '✅ Assign Driver' ?></button>
                    <button id="remove-driver-btn" class="page-action-btn delete">❌ Remove Driver</button>
                    <?php if (!empty($booking['driver_name']) && !empty($booking['driver_phone'])): ?>
                    <?php
                        $driverMsg = createDriverBookingMessage($pdo, $booking);
                        $driverPhone = formatPhoneNumberForWhatsApp($booking['driver_phone']);
                    ?>
                    <a href="https://wa.me/<?= $driverPhone ?>?text=<?= urlencode($driverMsg) ?>"
                        target="_blank" class="page-action-btn whatsapp"
                        onclick="logWhatsAppSend(<?= (int) $booking['id'] ?>, <?= (int) $booking['contact_id'] ?>, <?= htmlspecialchars(json_encode($driverMsg), ENT_QUOTES) ?>, 'driver_notification')">🚗
                        Message Driver</a>
                    <?php endif; ?>
                </div>
                <div id="manage-driver-result"></div>
            </div>
        </div>
    </div>

    <!-- More Info -->
    <div class="menu-section">
        <h3 class="menu-toggle" data-target="more-info-section">ℹ️ More Info</h3>
        <div id="more-info-section" class="section-content--padded">
            <div class="booking-detail-grid">
                <div class="detail-item">
                    <strong>Distance:</strong>
                    <?= $booking['distance_km'] !== null ? formatNumber((float) $booking['distance_km'], 1) . ' km' : '—' ?>
                    <?= !empty($booking['is_round_trip']) ? ' (round trip)' : '' ?>
                </div>
                <?php if ($viewCalculatedCost !== null): ?>
                <div class="detail-item">
                    <strong>Calculated Cost (@ <?= formatMoney($viewRatePerKm) ?>/km):</strong>
                    <?= formatMoney($viewCalculatedCost) ?>
                </div>
                <?php endif; ?>
                <div class="detail-item" id="status-display">
                    <strong>Status:</strong>
                    <?= $booking['status'] === 'completed' ? '✅ Completed' : '⏳ Confirmed' ?>
                </div>
                <div class="detail-item">
                    <strong>Created:</strong>
                    <?php
                    $createdDate = new DateTime($booking['date_created'], new DateTimeZone(TIME_ZONE));
                    echo formatDateTime($createdDate);
                    ?>
                </div>
                <?php if (!empty($booking['updated_at'])): ?>
                    <div class="detail-item">
                        <strong>Last Updated:</strong>
                        <?php
                        $updatedDate = new DateTime($booking['updated_at'], new DateTimeZone(TIME_ZONE));
                        echo formatDateTime($updatedDate);
                        ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Message History -->
    <div class="menu-section">
        <h3 class="menu-toggle" data-target="msg-history-section">📨 Message History</h3>
        <div id="msg-history-section" class="section-content">
            <div id="msg-history-loading">Loading...</div>
            <div id="msg-history-list"></div>
        </div>
    </div>

    <script src="<?= assetUrl('/assets/js/address-check.js') ?>"></script>
    <script src="<?= assetUrl('/assets/js/trip-map.js') ?>"></script>
    <script src="<?= assetUrl('/assets/js/booking-payment.js') ?>"></script>
    <script>
        $(document).ready(function () {
            var bookingId = <?= (int) $booking['id'] ?>;

            // Show map: nothing is asked of Google until the button is tapped; the route is kept for the page view
            (function () {
                var $btn = $('#at-booking-map-btn'), $map = $('#at-booking-map'), $info = $('#at-booking-map-info');
                var tripMap = null, loaded = false, open = false;
                function line(r) {
                    return r && r.km !== null ? r.km.toFixed(1) + ' km' + (r.minutes !== null ? ' · ~' + r.minutes + ' min' : '') : '';
                }
                $btn.on('click', function () {
                    if (open) {
                        open = false;
                        $map.prop('hidden', true);
                        $info.text('');
                        $btn.text('🗺️ Show map');
                        return;
                    }
                    open = true;
                    $btn.text('🗺️ Hide map');
                    if (loaded) {
                        $map.prop('hidden', false);
                        return;
                    }
                    AtAddress.init('<?= e(GOOGLE_MAPS_BROWSER_KEY) ?>');
                    tripMap = tripMap || AtTripMap.create($map[0]);
                    AtAddress.showNote($info, 'info', 'Loading the route…');
                    $.ajax({
                        type: 'GET',
                        url: '<?= BASE_URL ?>/modules/Bookings/api/index.php',
                        data: { action: 'route_map', id: bookingId },
                        dataType: 'json',
                        global: false,
                        timeout: 30000,
                        success: function (res) {
                            if (!res || !res.success) {
                                AtAddress.showNote($info, 'warn', (res && res.message) || 'The route could not be loaded.');
                                return;
                            }
                            loaded = true;
                            tripMap.setLegs([res.there.polyline], { back: res.back ? res.back.polyline : null });
                            if (!open) { $map.prop('hidden', true); }
                            var text = '📏 ' + line(res.there);
                            if (res.back) { text += ' · back ' + line(res.back); }
                            AtAddress.showNote($info, 'ok', text);
                        },
                        error: function (xhr, textStatus) {
                            AtAddress.showNote($info, 'warn', 'The route could not be loaded (' + (textStatus === 'timeout' ? 'no answer from the server in 30 s' : textStatus + ' ' + xhr.status) + '). Please try again.');
                            if (window.logJsError) {
                                window.logJsError('WARNING', 'Booking route map failed', { status: xhr.status, text_status: textStatus, response: (xhr.responseText || '').slice(0, 300), booking_id: bookingId });
                            }
                        }
                    });
                });
            })();
            var hasDriver = <?= !empty($booking['driver_id']) ? 'true' : 'false' ?>;
            var modal = $('#deleteConfirmationModal');

            $('#deleteBookingBtn').on('click', function () {
                modal.show();
            });

            $('#cancelDeleteBtn').on('click', function () {
                modal.hide();
            });

            $('#confirmDeleteBtn').on('click', function () {
                var btn = $(this);
                btn.text('Deleting...').prop('disabled', true);

                $.ajax({
                    type: 'POST',
                    url: '<?= BASE_URL ?>/modules/Bookings/api/index.php',
                    data: { action: 'delete', id: bookingId },
                    dataType: 'json',
                    success: function (response) {
                        if (response.success) {
                            $('#notification-area').html('<div class="success-message">' + response.message + '</div>');
                            setTimeout(function () {
                                window.location.href = '<?= BASE_URL ?>/modules/Bookings/';
                            }, 2000);
                        } else {
                            $('#notification-area').html('<div class="error-message">' + response.message + '</div>');
                        }
                    },
                    error: function () {
                        $('#notification-area').html('<div class="error-message">❌ Delete request failed.</div>');
                    },
                    complete: function () {
                        btn.text('Yes, Delete').prop('disabled', false);
                        modal.hide();
                    }
                });
            });

            // Status toggle
            $('#toggleStatusBtn').on('click', function () {
                var currentStatus = $(this).data('status');
                var newStatus = (currentStatus === 'completed') ? 'confirmed' : 'completed';
                var button = $(this);

                $.ajax({
                    url: '<?= BASE_URL ?>/modules/Bookings/api/index.php',
                    type: 'POST',
                    data: {
                        action: 'update_status',
                        id: <?= (int) $booking['id'] ?>,
                        status: newStatus
                    },
                    dataType: 'json',
                    success: function (res) {
                        if (res.success) {
                            if (newStatus === 'completed') {
                                button.text('Undo Done').data('status', 'completed').removeClass('toggle').addClass('save');
                                $('#status-display').html('<strong>Status:</strong> ✅ Completed');
                            } else {
                                button.text('Mark Done').data('status', 'confirmed').removeClass('save').addClass('toggle');
                                $('#status-display').html('<strong>Status:</strong> ⏳ Confirmed');
                            }
                            window.atOfferReview(res.review);
                        }
                    }
                });
            });

            // Gate code without a GPS pin: show the warning as soon as a code is typed
            $('#gate_code').on('input', function () {
                $('#gate-code-pin-warning').prop('hidden', $.trim($(this).val()) === '');
            });

            // Gate code save
            $('#saveGateCodeBtn').on('click', function () {
                var btn = $(this);
                var resultArea = $('#gate-code-result');
                btn.prop('disabled', true).text('Saving...');

                $.ajax({
                    url: '<?= BASE_URL ?>/modules/Bookings/api/index.php',
                    type: 'POST',
                    data: {
                        action: 'update_gate_code',
                        id: bookingId,
                        gate_code: $('#gate_code').val()
                    },
                    dataType: 'json',
                    success: function (res) {
                        if (res.success) {
                            resultArea.html('<span class="success-message result-sm">✓ Saved</span>');
                        } else {
                            resultArea.html('<span class="error-message result-sm">✗ ' + res.message + '</span>');
                        }
                        setTimeout(function () { resultArea.html(''); }, 3000);
                    },
                    error: function () {
                        resultArea.html('<span class="error-message result-sm">✗ Failed to save</span>');
                    },
                    complete: function () {
                        btn.prop('disabled', false).text('💾 Save');
                    }
                });
            });

            // Delete the client's GPS pin (asks on the page first)
            $('#deleteGpsBtn').on('click', function () {
                $('#deleteGpsConfirm').prop('hidden', false);
            });
            $('#deleteGpsNo').on('click', function () {
                $('#deleteGpsConfirm').prop('hidden', true);
            });
            $('#deleteGpsYes').on('click', function () {
                var btn = $(this);
                var resultArea = $('#gps-result');
                btn.prop('disabled', true).text('Deleting…');
                $.ajax({
                    url: '<?= BASE_URL ?>/modules/Clients/api/index.php',
                    type: 'POST',
                    data: { action: 'clear_pickup_gps', id: <?= (int) $booking['contact_id'] ?> },
                    dataType: 'json',
                    success: function (res) {
                        if (res.success) {
                            resultArea.html('<span class="success-message result-sm">✓ Pin deleted</span>');
                            setTimeout(function () { location.reload(); }, 1000);
                        } else {
                            resultArea.html('<span class="error-message result-sm">✗ ' + escapeHtml(res.message) + '</span>');
                            btn.prop('disabled', false).text('Yes, delete');
                        }
                    },
                    error: function () {
                        resultArea.html('<span class="error-message result-sm">✗ Failed to delete the pin.</span>');
                        btn.prop('disabled', false).text('Yes, delete');
                    }
                });
            });

            // Mark / Update Pickup GPS
            $('#markGpsBtn').on('click', function () {
                var btn = $(this);
                var resultArea = $('#gps-result');

                if (!navigator.geolocation) {
                    resultArea.html('<span class="error-message result-sm">✗ Geolocation not supported by this browser.</span>');
                    return;
                }

                btn.prop('disabled', true).text('Getting GPS…');
                resultArea.html('');

                navigator.geolocation.getCurrentPosition(
                    function (position) {
                        var lat = position.coords.latitude;
                        var lng = position.coords.longitude;

                        $.ajax({
                            url: '<?= BASE_URL ?>/modules/Clients/api/index.php',
                            type: 'POST',
                            data: {
                                action: 'save_pickup_gps',
                                id: <?= (int) $booking['contact_id'] ?>,
                                lat: lat,
                                lng: lng
                            },
                            dataType: 'json',
                            success: function (res) {
                                if (res.success) {
                                    resultArea.html('<span class="success-message result-sm">✓ GPS saved</span>');
                                    setTimeout(function () { location.reload(); }, 1000);
                                } else {
                                    resultArea.html('<span class="error-message result-sm">✗ ' + escapeHtml(res.message) + '</span>');
                                }
                                setTimeout(function () { resultArea.html(''); }, 3000);
                            },
                            error: function () {
                                resultArea.html('<span class="error-message result-sm">✗ Failed to save GPS.</span>');
                            },
                            complete: function () {
                                btn.prop('disabled', false);
                            }
                        });
                    },
                    function (error) {
                        var msg = 'Could not get location.';
                        if (error.code === error.PERMISSION_DENIED) {
                            msg = 'Location permission denied.';
                        } else if (error.code === error.POSITION_UNAVAILABLE) {
                            msg = 'Location unavailable.';
                        } else if (error.code === error.TIMEOUT) {
                            msg = 'Location request timed out.';
                        }
                        resultArea.html('<span class="error-message result-sm">✗ ' + msg + '</span>');
                        btn.prop('disabled', false).text(btn.hasClass('toggle') ? '📍 Update Pickup GPS' : '📍 Mark Pickup GPS');
                    },
                    { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 }
                );
            });

            // Payment method and Prepaid, as on the Bookings index. The page loads again after a save, because the
            // WhatsApp messages and the driver settlement on it use both.
            atBookingPayments($('.booking-detail-grid'), $('#payment-result'), function () {
                setTimeout(function () { location.reload(); }, 1000);
            });

            // Book Again modal (flex so the overlay keeps its centring)
            var bookAgainModal = $('#bookAgainModal');
            $('#bookAgainBtn').on('click', function () {
                bookAgainModal.css('display', 'flex');
            });
            // Opened from "Book Again" on the Bookings index: show the choices straight away, and closing
            // them goes back to the index instead of leaving the booking page open
            var bookAgainFromIndex = new URLSearchParams(window.location.search).get('book_again') === '1';
            function closeBookAgain() {
                bookAgainModal.hide();
                if (bookAgainFromIndex) {
                    if (history.length > 1) {
                        history.back();
                    } else {
                        window.location.href = '<?= BASE_URL ?>/modules/Bookings/index.php';
                    }
                }
            }
            if (bookAgainFromIndex) {
                bookAgainModal.css('display', 'flex');
            }
            $('#cancelBookAgainBtn').on('click', closeBookAgain);
            // Choices that use the carry-over ticks: add the ticked values to the link when it is tapped
            $('.at-bookagain-carry-link').on('click', function (e) {
                e.preventDefault();
                var kind = $(this).data('kind');
                var extra = '';
                $('.at-bookagain-carry-check:checked').each(function () {
                    extra += $(this).attr('data-' + kind);
                });
                window.location.href = this.href + extra;
            });
            bookAgainModal.on('click', function (e) {
                if (e.target === this) {
                    closeBookAgain();
                }
            });
            $(document).on('keydown', function (e) {
                if (e.key === 'Escape' && bookAgainModal.is(':visible')) {
                    closeBookAgain();
                }
            });

            // Combined WhatsApp message modal: the bookings made around the same time are pre-ticked
            var groupModal = $('#groupWaModal');
            var groupSendBtn = $('#groupWaSendBtn');
            var groupRows = groupModal.find('.at-group-wa-row');

            function updateGroupSendButton() {
                groupSendBtn.prop('disabled', groupRows.filter(':checked').length < 2);
            }

            $('#groupWaBtn').on('click', function () {
                updateGroupSendButton();
                groupModal.css('display', 'flex');
            });
            $('#cancelGroupWaBtn').on('click', function () {
                groupModal.hide();
            });
            groupModal.on('click', function (e) {
                if (e.target === this) {
                    groupModal.hide();
                }
            });
            $(document).on('keydown', function (e) {
                if (e.key === 'Escape') {
                    groupModal.hide();
                }
            });
            groupRows.on('change', updateGroupSendButton);

            // Preview first (assets/js/whatsapp-preview.js): nothing is logged until Send to WhatsApp
            groupSendBtn.on('click', function () {
                var ids = groupRows.filter(':checked').map(function () { return this.value; }).get();
                if (ids.length < 2) {
                    return;
                }
                groupSendBtn.prop('disabled', true);
                $('#groupWaNotice').empty();
                $.ajax({
                    type: 'POST',
                    url: '<?= BASE_URL ?>/modules/Clients/api/index.php',
                    data: { action: 'group_message', contact_id: <?= (int) $booking['contact_id'] ?>, booking_ids: ids, preview: 1 },
                    dataType: 'json',
                    success: function (res) {
                        if (res.success) {
                            window.atWaPreview({ text: res.text, url: res.url, title: '💬 Combined message', onSend: function () { sendGroupNow(ids); } });
                        } else {
                            $('#groupWaNotice').html($('<div>').addClass('error-message').text(res.message || 'Could not build the message.'));
                        }
                    },
                    error: function (xhr) {
                        var msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : 'Could not build the message. Please try again.';
                        $('#groupWaNotice').html($('<div>').addClass('error-message').text(msg));
                    },
                    complete: updateGroupSendButton
                });
            });

            function sendGroupNow(ids) {
                // Open the tab straight from the click so the browser does not block it; it is pointed at WhatsApp once the message is ready.
                var waTab = window.open('', '_blank');
                groupSendBtn.prop('disabled', true);
                $('#groupWaNotice').empty();

                $.ajax({
                    type: 'POST',
                    url: '<?= BASE_URL ?>/modules/Clients/api/index.php',
                    data: { action: 'group_message', contact_id: <?= (int) $booking['contact_id'] ?>, booking_ids: ids },
                    dataType: 'json',
                    success: function (res) {
                        if (res.success && res.url) {
                            if (waTab) {
                                waTab.location.href = res.url;
                            } else {
                                window.location.href = res.url;
                            }
                            groupModal.hide();
                        } else {
                            if (waTab) { waTab.close(); }
                            $('#groupWaNotice').html($('<div>').addClass('error-message').text(res.message || 'Could not build the message.'));
                        }
                    },
                    error: function (xhr) {
                        if (waTab) { waTab.close(); }
                        var msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : 'Could not build the message. Please try again.';
                        $('#groupWaNotice').html($('<div>').addClass('error-message').text(msg));
                    },
                    complete: updateGroupSendButton
                });
            }

            // More Actions section toggle
            $('.menu-toggle[data-target="more-actions-section"]').on('click', function () {
                var section = $('#more-actions-section');
                section.slideToggle(200);
            });

            // More Info section toggle
            $('.menu-toggle[data-target="more-info-section"]').on('click', function () {
                $('#more-info-section').slideToggle(200);
            });

            // Manage Driver section toggle
            $('.menu-toggle[data-target="manage-driver-section"]').on('click', function () {
                $('#manage-driver-section').slideToggle(200);
            });

            var bookingCost = <?= (float) $booking['cost'] ?>;

            // Fee preview: cost × the chosen percentage (0% = no booking fee, full amount to driver).
            // The server works out the stored fee itself when the driver is saved.
            function updateBookingFeeNote() {
                var driverSelected = $('#driver-select').val() !== '';
                $('#bookingFeePctGroup').toggleClass('hidden', !driverSelected);
                $('#bookingFeeNote').toggleClass('hidden', !driverSelected);
                $('#driverLegGroup').toggleClass('hidden', !driverSelected);
                var pct = parseInt($('#booking-fee-pct-select').val(), 10) || 0;
                var singleLeg = $('#driver-leg-select').length > 0 && $('#driver-leg-select').val() !== 'whole';
                var feeBase = singleLeg ? bookingCost / 2 : bookingCost;
                if (pct === 0) {
                    $('#bookingFeeDisplay').text('No booking fee — the full amount goes to the driver.');
                } else {
                    var fee = Math.round(feeBase * pct / 100 * 100) / 100;
                    $('#bookingFeeDisplay').text('Booking fee: ' + formatMoney(fee) + ' (' + (singleLeg ? 'half the cost' : 'cost') + ' × ' + pct + '%), saved when you update the driver.');
                }
            }

            $('#driver-select, #booking-fee-pct-select, #driver-leg-select').on('change', updateBookingFeeNote);
            updateBookingFeeNote();

            function doRemoveDriver() {
                var resultArea = $('#manage-driver-result');
                $.ajax({
                    type: 'POST',
                    url: '<?= BASE_URL ?>/modules/Bookings/api/index.php',
                    data: { action: 'assign_driver', booking_id: bookingId, driver_id: '', driver_notes: '' },
                    dataType: 'json',
                    success: function (res) {
                        if (res.success) {
                            resultArea.html('<span class="success-message result-xs">✓ Driver removed.</span>');
                            setTimeout(function () { location.reload(); }, 1200);
                        } else {
                            resultArea.html('<span class="error-message result-xs">✗ ' + escapeHtml(res.message) + '</span>');
                        }
                    },
                    error: function () {
                        resultArea.html('<span class="error-message result-xs">✗ Request failed.</span>');
                    }
                });
            }

            $('#assign-driver-btn').on('click', async function () {
                var driverId = $('#driver-select').val();
                var feePct = $('#booking-fee-pct-select').val();
                var driverNotes = $('#driver-notes-input').val();
                var resultArea = $('#manage-driver-result');

                if (!driverId) {
                    if (!await askConfirm('No driver selected — this will remove the currently assigned driver. Continue?', 'Remove driver', 'delete')) {
                        return;
                    }
                    doRemoveDriver();
                    return;
                }

                $.ajax({
                    type: 'POST',
                    url: '<?= BASE_URL ?>/modules/Bookings/api/index.php',
                    data: { action: 'assign_driver', booking_id: bookingId, driver_id: driverId, booking_fee_pct: feePct, driver_leg: $('#driver-leg-select').val() || 'whole', driver_notes: driverNotes },
                    dataType: 'json',
                    success: function (res) {
                        if (res.success) {
                            var msg = hasDriver ? '✓ Driver updated.' : '✓ Driver assigned.';
                            resultArea.html('<span class="success-message result-xs">' + msg + '</span>');
                            setTimeout(function () { location.reload(); }, 1200);
                        } else {
                            resultArea.html('<span class="error-message result-xs">✗ ' + escapeHtml(res.message) + '</span>');
                        }
                    },
                    error: function () {
                        resultArea.html('<span class="error-message result-xs">✗ Request failed.</span>');
                    }
                });
            });

            $('#remove-driver-btn').on('click', async function () {
                if (!await askConfirm('Remove the currently assigned driver from this booking?', 'Remove driver', 'delete')) {
                    return;
                }
                doRemoveDriver();
            });

            // Message history section toggle
            $('.menu-toggle[data-target="msg-history-section"]').on('click', function () {
                var section = $('#msg-history-section');
                if (section.is(':hidden')) {
                    section.slideDown(200);
                    loadMessageHistory();
                } else {
                    section.slideUp(200);
                }
            });

            function loadMessageHistory() {
                $('#msg-history-loading').show().text('Loading...');
                $('#msg-history-list').empty();
                $.ajax({
                    type: 'GET',
                    url: '<?= BASE_URL ?>/modules/Bookings/api/index.php',
                    data: { action: 'get_whatsapp_log', booking_id: bookingId },
                    dataType: 'json',
                    success: function (res) {
                        $('#msg-history-loading').hide();
                        if (!res.success || res.logs.length === 0) {
                            $('#msg-history-list').html('<p class="msg-history-empty">No messages logged yet.</p>');
                            return;
                        }
                        var html = '';
                        $.each(res.logs, function (i, log) {
                            var preview = log.message_content.substring(0, 80) + (log.message_content.length > 80 ? '…' : '');
                            html += '<div class="msg-history-entry">' +
                                '<span class="msg-history-time">' + escapeHtml(formatDateTime(log.sent_at)) + '</span> ' +
                                '<span class="msg-history-type">' + escapeHtml(log.message_type) + '</span>' +
                                '<div class="msg-history-preview">' + escapeHtml(preview) + '</div>' +
                                (log.message_content.length > 80
                                    ? '<a href="#" class="view-full-msg msg-history-expand" data-full="' + escapeHtml(log.message_content) + '">View Full ▼</a>'
                                    : '') +
                                '</div>';
                        });
                        $('#msg-history-list').html(html);
                    },
                    error: function () {
                        $('#msg-history-loading').hide();
                        $('#msg-history-list').html('<p class="msg-history-error">Failed to load message history.</p>');
                    }
                });
            }

            // View full message toggle
            $('#msg-history-list').on('click', '.view-full-msg', function (e) {
                e.preventDefault();
                var fullText = $(this).data('full');
                var previewEl = $(this).prev('.msg-preview');
                if ($(this).text().indexOf('▼') > -1) {
                    previewEl.text(fullText);
                    $(this).text('Show Less ▲');
                } else {
                    var preview = fullText.substring(0, 80) + (fullText.length > 80 ? '…' : '');
                    previewEl.text(preview);
                    $(this).text('View Full ▼');
                }
            });
        });

        function logWhatsAppSend(bookingId, contactId, messageContent, messageType) {
            $.ajax({
                type: 'POST',
                url: '<?= BASE_URL ?>/modules/Bookings/api/index.php',
                data: {
                    action: 'log_whatsapp',
                    booking_id: bookingId,
                    contact_id: contactId,
                    message_type: messageType || 'confirmation',
                    message_content: messageContent,
                    sent_by: 'user'
                },
                dataType: 'json'
            });
        }
    </script>

<?php else: ?>
    <div class="error-message"><?= htmlspecialchars($error_message) ?></div>
<?php endif; ?>

<?php include ROOT_DIR . '/includes/footer.php'; ?>
