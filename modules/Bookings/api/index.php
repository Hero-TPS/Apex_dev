<?php
// modules/Bookings/api/index.php
// Unified Bookings API router
header('Content-Type: application/json');
require_once __DIR__ . '/../../../config.php';
require_once ROOT_DIR . '/google-auth.php';
require_once ROOT_DIR . '/includes/helpers.php';
require_once __DIR__ . '/../helpers.php';
require_once ROOT_DIR . '/modules/WhatsApp/helpers.php';

require_once ROOT_DIR . '/includes/auth_api.php';

$action = $_REQUEST['action'] ?? null;
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if (!$action) {
    if ($method === 'GET')
        $action = 'get';
    elseif ($method === 'POST')
        $action = 'add';
    elseif ($method === 'PUT' || $method === 'PATCH')
        $action = 'update';
    elseif ($method === 'DELETE')
        $action = 'delete';
}

try {

    switch ($action) {
        case 'get':
            handleGetBookings();
            break;
        case 'add':
        case 'create':
            handleAddBooking();
            break;
        case 'update':
        case 'update_payment':
        case 'update_status':
            handleUpdateBooking();
            break;
        case 'update_paid':
            handleUpdatePaid();
            break;
        case 'delete':
            handleDeleteBooking();
            break;
        case 'update_gate_code':
            handleUpdateGateCode();
            break;
        case 'tomorrows_bookings':
            handleTomorrowsBookings();
            break;
        case 'mark_confirmed':
            handleMarkConfirmed();
            break;
        case 'log_whatsapp':
            handleLogWhatsApp();
            break;
        case 'get_whatsapp_log':
            handleGetWhatsAppLog();
            break;
        case 'weekly_bookings':
            handleWeeklyBookings();
            break;
        case 'monthly_bookings':
            handleMonthlyBookings();
            break;
        case 'weekly_bookings_by_month':
            handleWeeklyBookingsByMonth();
            break;
        case 'get_drivers':
            handleGetDrivers();
            break;
        case 'assign_driver':
            handleAssignDriver();
            break;
        case 'monthly_bookings_list':
            handleMonthlyBookingsList();
            break;
        case 'check_overlap':
            handleCheckOverlap();
            break;
        case 'check_distance':
            handleCheckDistance();
            break;
        case 'route_map':
            handleRouteMap();
            break;
        default:
            jsonResponse(['success' => false, 'message' => 'Unknown action: ' . ($action ?? 'none')], 400);
    }
} catch (Exception $e) {
    logCritical('BOOKING_API', 'Unhandled exception in action: ' . $action, [
        'error' => $e->getMessage(),
        'trace' => $e->getTraceAsString()
    ]);
    jsonResponse(['success' => false, 'message' => 'Server error occurred'], 500);
}

// ========== HANDLERS ==========

function handleGetBookings()
{
    global $pdo;

    $response = [
        'success' => false,
        'message' => 'An error occurred while fetching bookings.',
        'bookings' => []
    ];

    try {
        $show = $_GET['show'] ?? 'upcoming';
        $bookings = [];

        if ($show === 'day') {
            // One day's bookings (completed ones too), for the day view on the Bookings index
            $day = DateTime::createFromFormat('!Y-m-d', $_GET['date'] ?? '', new DateTimeZone(TIME_ZONE));
            if (!$day) {
                jsonResponse(['success' => false, 'message' => 'Invalid date.']);
            }
            $sql = "
                SELECT 
                    b.*,
                    c.name AS client_name, c.phone AS client_phone,
                    c.pickup_lat AS client_pickup_lat, c.pickup_lng AS client_pickup_lng,
                    d.name AS driver_name, d.phone AS driver_phone
                FROM bookings b
                JOIN contacts c ON b.contact_id = c.id
                LEFT JOIN drivers d ON b.driver_id = d.id
                WHERE b.trip_date = ?
                ORDER BY b.start_time ASC
            ";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$day->format('Y-m-d')]);
            $bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } elseif ($show === 'all') {
            $sql = "
                SELECT 
                    b.*,
                    c.name AS client_name, c.phone AS client_phone,
                    c.pickup_lat AS client_pickup_lat, c.pickup_lng AS client_pickup_lng,
                    d.name AS driver_name, d.phone AS driver_phone
                FROM bookings b
                JOIN contacts c ON b.contact_id = c.id
                LEFT JOIN drivers d ON b.driver_id = d.id
                ORDER BY b.trip_date DESC, b.start_time DESC
                LIMIT 100
            ";
            $stmt = $pdo->query($sql);
            $recentBookings = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $bookings = array_reverse($recentBookings);
        } else {
            $today = (new DateTime('now', new DateTimeZone(TIME_ZONE)))->format('Y-m-d');
            $sql = "
                SELECT 
                    b.*,
                    c.name AS client_name, c.phone AS client_phone,
                    c.pickup_lat AS client_pickup_lat, c.pickup_lng AS client_pickup_lng,
                    d.name AS driver_name, d.phone AS driver_phone
                FROM bookings b
                JOIN contacts c ON b.contact_id = c.id
                LEFT JOIN drivers d ON b.driver_id = d.id
                WHERE b.trip_date >= ? AND b.status != 'completed'
                ORDER BY b.trip_date ASC, b.start_time ASC
                LIMIT 100
            ";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$today]);
            $bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        $now = new DateTime('now', new DateTimeZone(TIME_ZONE));
        $today_str = $now->format('Y-m-d');
        $ratePerKm = (float) getSystemVariable($pdo, 'rate_per_km');

        // Overlaps are checked against ALL bookings on the relevant dates,
        // not just the ones in this filtered list (e.g. a completed booking
        // can still overlap with an upcoming one).
        $overlapMap = getBookingOverlapsForDates($pdo, array_column($bookings, 'trip_date'));

        // WhatsApp dropdown messages: templates loaded once, filled in per booking below
        $waTemplates = getWhatsAppMenuTemplates($pdo);
        $waPassengerTemplates = getWhatsAppPassengerTemplates($pdo);

        foreach ($bookings as $row) {
            $pickup = $row['was_swapped'] ? $row['original_destination'] : $row['original_pickup'];
            $destination = $row['was_swapped'] ? $row['original_pickup'] : $row['original_destination'];
            $waPhone = formatPhoneNumberForWhatsApp($row['client_phone'] ?? '');

            $tripDate = new DateTime($row['trip_date']);
            $isToday = ($row['trip_date'] === $today_str);
            $isPast = ($tripDate < $now && !$isToday);
            $isOverdue = $isPast && ($row['status'] !== 'completed');

            $distanceKm = $row['distance_km'] !== null ? (float) $row['distance_km'] : null;
            $calculatedCost = ($distanceKm !== null && $ratePerKm > 0)
                ? $distanceKm * $ratePerKm
                : null;

            // Passenger only when someone other than the client is being collected
            // (same rule as "Picking Up" on modules/Bookings/view.php)
            $passengerName = trim((string) ($row['passenger_name'] ?? ''));
            if (strcasecmp($passengerName, trim((string) $row['client_name'])) === 0) {
                $passengerName = '';
            }

            $bookingForWa = $row + ['pickup_location' => $pickup, 'destination' => $destination];
            $waMessages = $waPhone !== ''
                ? getWhatsAppBookingMessages($pdo, $bookingForWa, $waTemplates)
                : [];
            // "To passenger" messages (own number and section heading), only for a separate passenger with a number
            if ($passengerName !== '' && trim((string) ($row['passenger_phone'] ?? '')) !== '') {
                $waMessages = array_merge($waMessages, getWhatsAppPassengerMessages($pdo, $bookingForWa, $waPassengerTemplates));
            }
            // A trip tomorrow: "Tomorrow reminder" to the client (top) and to the passenger
            $waMessages = addWhatsAppTomorrowReminders($pdo, $bookingForWa, $waMessages);

            $costSplit = splitBookingCost($row);
            $ownLeg = null;
            if (!empty($row['driver_id']) && getDriverLegFactor($row) < 1) {
                $ownLeg = normalizeDriverLeg($row['driver_leg']) === 'outbound' ? 'return' : 'outbound';
            }

            $response['bookings'][] = [
                'id' => (int) $row['id'],
                'contact_id' => (int) $row['contact_id'],
                'trip_date' => formatDate($row['trip_date']),
                'trip_date_raw' => $row['trip_date'],
                'start_time' => date('H:i', strtotime($row['start_time'])),
                'end_time' => $row['end_time'] ? date('H:i', strtotime($row['end_time'])) : null,
                'status' => $row['status'],
                'is_overdue' => $isOverdue,
                'is_today' => $isToday,
                'is_past' => $isPast,
                'pickup_location' => $pickup,
                'destination' => $destination,
                'flight_number' => trim((string) ($row['flight_number'] ?? '')),
                'flightradar_url' => trim((string) ($row['flight_number'] ?? '')) !== ''
                    ? buildFlightradarUrl($row['flight_number'])
                    : '',
                'gate_code' => trim((string) ($row['gate_code'] ?? '')),
                'cost' => formatMoney((float) $row['cost']),
                'cost_value' => (float) $row['cost'],
                // Apex's own part (profit on a driver's trip) and the driver's part
                'apex_value' => $costSplit['apex'],
                'driver_value' => $costSplit['driver'],
                'has_driver' => !empty($row['driver_id']),
                // Same-day round trip where the driver does one leg: the leg left for the user ('outbound' or 'return')
                'own_leg' => $ownLeg,
                'return_time' => !empty($row['return_pickup_time']) ? date('H:i', strtotime($row['return_pickup_time'])) : null,
                'payment_received' => (bool) $row['payment_received'],
                'payment_badge' => paymentMethodBadge($row['payment_method'] ?? ''),
                'payment_method' => normalizePaymentMethod($row['payment_method'] ?? ''),
                'distance' => $distanceKm !== null
                    ? formatNumber($distanceKm, 1) . ' km' . (!empty($row['is_round_trip']) ? ' (RT)' : '')
                    : null,
                'calculated_cost' => $calculatedCost !== null ? formatMoney($calculatedCost) : null,
                'client_name' => $row['client_name'],
                'client_phone' => $waPhone,
                'passenger_name' => $passengerName,
                'driver_name' => $row['driver_name'] ?? null,
                'overlaps' => $overlapMap[(int) $row['id']] ?? [],
                // Same messages as the WhatsApp dropdown on the booking page
                'wa_messages' => $waMessages,
            ];
        }

        $response['success'] = true;
        $response['message'] = count($bookings) > 0
            ? 'Bookings retrieved successfully.'
            : 'No bookings found.';

    } catch (PDOException $e) {
        logError('BOOKING', 'Database error fetching bookings', [
            'error' => $e->getMessage(),
            'show' => $show ?? 'upcoming'
        ]);
        $response['message'] = 'Database error: ' . $e->getMessage();
        $response['error_type'] = 'database';
    } catch (Exception $e) {
        logError('BOOKING', 'Error fetching bookings', [
            'error' => $e->getMessage(),
            'type' => get_class($e),
            'show' => $show ?? 'upcoming'
        ]);
        $response['message'] = 'Server error: ' . $e->getMessage();
        $response['error_type'] = 'general';
    }

    jsonResponse($response);
}

function handleAddBooking()
{
    global $pdo;

    try {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            throw new Exception('POST method required');
        }

        // Get values
        $contact_id = $_POST['contact_id'] ?? '';
        $trip_date = $_POST['trip_date'] ?? '';
        $start_time = $_POST['start_time'] ?? '';
        $duration = $_POST['duration'] ?? '';
        $original_pickup = $_POST['original_pickup'] ?? '';
        $original_destination = $_POST['original_destination'] ?? '';
        $cost = $_POST['cost'] ?? '';
        $payment_method = normalizePaymentMethod($_POST['payment_method'] ?? 'cash');
        $payment_received = isset($_POST['payment_received']) && $_POST['payment_received'] == '1' ? 1 : 0;
        $was_swapped = isset($_POST['swap_locations']) ? 1 : 0;

        // Capture flag before resolving 'other'
        $pickup_is_custom = ($original_pickup === 'other') ? 1 : 0;

        // Handle "Other" fields
        if ($original_pickup === 'other') {
            $original_pickup = $_POST['other_original_pickup'] ?? '';
        }
        if ($original_destination === 'other') {
            $original_destination = $_POST['other_original_destination'] ?? '';
        }
        if ($cost === 'other') {
            $cost = $_POST['other_cost'] ?? '';
        }

        $flight_number = $_POST['flight_number'] ?? '';
        $passenger_name = trim($_POST['passenger_name'] ?? '') ?: null;
        $passenger_phone = trim($_POST['passenger_phone'] ?? '') ?: null;
        $description = $_POST['description'] ?? '';
        $driver_id = intval($_POST['driver_id'] ?? 0) ?: null;
        $booking_fee_pct_input = parseBookingFeePct($_POST['booking_fee_pct'] ?? null, getDefaultBookingFeePct($pdo));
        $driver_notes = trim($_POST['driver_notes'] ?? '') ?: null;
        $language = normalizeWhatsAppLanguage($_POST['language'] ?? 'en');

        // After-hours surcharge — only applied if the popup was accepted
        // client-side AND the time is genuinely within the window (never
        // trust the client-side check alone).
        // On a same-day round trip, every pickup that is after hours (outbound and return) is charged.
        $is_same_day_return = isset($_POST['same_day_return']) ? 1 : 0;
        $return_pickup_time = resolveReturnPickupTime((bool) $is_same_day_return, $_POST['return_pickup_time'] ?? '', $start_time);

        // Same-day round trip: Cost is the one-way fare and the total is worked out from it (or the adjusted total)
        $sameDayCost = resolveSameDayCost($pdo, (bool) $is_same_day_return, $cost, $_POST['same_day_total'] ?? '');
        $cost = $sameDayCost['base'];
        $one_way_fare = $sameDayCost['one_way_fare'];

        $after_hours_confirmed = isset($_POST['after_hours_confirmed']) && $_POST['after_hours_confirmed'] === '1';
        $after_hours_charge = calculateAfterHoursCharge($pdo, $after_hours_confirmed, $start_time, $return_pickup_time);
        if ($after_hours_charge !== null) {
            $cost = (float) $cost + $after_hours_charge;
        }

        // Which part of a same-day round trip the driver does (a single leg is half of the cost)
        $driver_leg = ($is_same_day_return && $driver_id !== null) ? normalizeDriverLeg($_POST['driver_leg'] ?? '') : 'whole';
        $driverShare = getDriverLegFactor(['is_same_day_return' => $is_same_day_return, 'driver_leg' => $driver_leg]);

        // With a return time the duration follows from it (return time - start time + half an hour)
        $sameDayDuration = calculateSameDayDuration(fetchColumn($pdo, 'durations', 'hours', 'hours ASC'), $start_time, $return_pickup_time);
        if ($sameDayDuration !== null) {
            $duration = $sameDayDuration['hours'];
        }

        // Validate
        if (empty($contact_id))
            throw new Exception('Client not selected');
        if (empty($trip_date))
            throw new Exception('Trip date is required');
        if (empty($start_time))
            throw new Exception('Start time is required');
        if (empty($duration) || !is_numeric($duration))
            throw new Exception('Valid duration is required');
        if (empty($original_pickup))
            throw new Exception('Pickup location is required');
        if (empty($original_destination))
            throw new Exception('Destination is required');
        if (empty($cost))
            throw new Exception('Cost is required');

        // Calculate end_time
        $start = new DateTime($trip_date . ' ' . $start_time, new DateTimeZone(TIME_ZONE));
        $end = calculateBookingEnd($trip_date, $start_time, $duration);
        $end_time = $end->format('H:i:s');

        // Add new destination to list if requested
        if (isset($_POST['add_to_destinations'])) {
            $newDestination = trim($_POST['other_original_destination'] ?? '');
            if (!empty($newDestination)) {
                $check = $pdo->prepare("SELECT id FROM destinations WHERE name = ? LIMIT 1");
                $check->execute([$newDestination]);
                if (!$check->fetch()) {
                    $insertDest = $pdo->prepare("INSERT INTO destinations (name) VALUES (?)");
                    $insertDest->execute([$newDestination]);
                }
            }
        }

        // Booking fee from the chosen percentage (0% = no booking fee); nothing stored without a driver
        $feeFields = resolveBookingFeeFields($driver_id, (float) $cost * $driverShare, $booking_fee_pct_input);
        $booking_fee = $feeFields['fee'];
        $booking_fee_pct = $feeFields['pct'];
        $no_booking_fee = $feeFields['no_booking_fee'];

        // Calculate trip distance (null on failure — never guessed). The client's home address is measured from
        // their GPS pin / estate gate / saved Google place, and checked destinations from their saved location.
        // A same-day round trip is always a round trip for the distance
        $is_round_trip = (isset($_POST['round_trip']) || $is_same_day_return) ? 1 : 0;
        $distance_km = calculateResolvedLegDistance($pdo, fetchClientForLocation($pdo, (int) $contact_id), $original_pickup, $original_destination)['km'];
        if ($distance_km !== null && $is_round_trip) {
            $distance_km = round($distance_km * 2, 1);
        }

        // Same form sent again (Back + Save, old tab, double tap): point to the booking it already made
        $form_token = (string) ($_POST['form_token'] ?? '');
        $alreadySavedId = claimFormToken($form_token);
        if ($alreadySavedId !== null) {
            logInfo('BOOKING', 'Duplicate save of the add form blocked', ['booking_id' => $alreadySavedId]);
            jsonResponse([
                'success' => false,
                'duplicate' => true,
                'message' => 'This booking was already saved.',
                'booking_id' => $alreadySavedId
            ], 409);
        }

        // Insert booking
        $stmt = $pdo->prepare("
            INSERT INTO bookings (
                contact_id, trip_date, start_time, end_time,
                original_pickup, original_destination, was_swapped, cost, payment_method, payment_received,
                flight_number, description, driver_id, booking_fee, booking_fee_pct, no_booking_fee, driver_notes,
                pickup_is_custom, distance_km, is_round_trip, after_hours_charge,
                passenger_name, passenger_phone, language,
                is_same_day_return, return_pickup_time, driver_leg, one_way_fare
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        $stmt->execute([
            $contact_id,
            $trip_date,
            $start_time,
            $end_time,
            $original_pickup,
            $original_destination,
            $was_swapped,
            $cost,
            $payment_method,
            $payment_received,
            $flight_number,
            $description,
            $driver_id,
            $booking_fee,
            $booking_fee_pct,
            $no_booking_fee,
            $driver_notes,
            $pickup_is_custom,
            $distance_km,
            $is_round_trip,
            $after_hours_charge,
            $passenger_name,
            $passenger_phone,
            $language,
            $is_same_day_return,
            $return_pickup_time,
            $driver_leg,
            $one_way_fare
        ]);

        $booking_id = $pdo->lastInsertId();
        completeFormToken($form_token, (int) $booking_id);

        reactivateContactIfArchived($pdo, (int) $contact_id);
        syncClientLanguageFromBooking($pdo, (int) $contact_id, $language);

        // CREATE GOOGLE CALENDAR EVENT
        $googleEventId = null;
        $stmt = $pdo->prepare("
            SELECT b.*, c.name AS client_name, c.phone AS client_phone 
            FROM bookings b 
            JOIN contacts c ON b.contact_id = c.id 
            WHERE b.id = ?
        ");
        $stmt->execute([$booking_id]);
        $bookingData = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($bookingData) {
            // Apply swap for calendar event location
            $bookingData['pickup_location'] = $was_swapped ? $original_destination : $original_pickup;
            $bookingData['destination'] = $was_swapped ? $original_pickup : $original_destination;

            $googleEventId = createBookingInGoogleCalendar($bookingData, $start, $end);

            if ($googleEventId) {
                $updateStmt = $pdo->prepare("UPDATE bookings SET google_calendar_event_id = ? WHERE id = ?");
                $updateStmt->execute([$googleEventId, $booking_id]);
            } else {
                logWarning('BOOKING', 'Booking created but calendar event failed', [
                    'booking_id' => $booking_id
                ]);
            }
        }

        // Mark prebooking as converted if this booking originated from one
        $fromPrebooking = intval($_POST['from_prebooking'] ?? 0);
        if ($fromPrebooking > 0) {
            $markConverted = $pdo->prepare("UPDATE prebookings SET converted_booking_id = ? WHERE id = ? AND converted_booking_id IS NULL");
            $markConverted->execute([$booking_id, $fromPrebooking]);
        }

        jsonResponse([
            'success' => true,
            'message' => 'Booking created successfully',
            'booking_id' => $booking_id,
            'google_event_id' => $googleEventId
        ]);

    } catch (Exception $e) {
        logError('BOOKING', 'Failed to create booking', [
            'error' => $e->getMessage(),
            'contact_id' => $contact_id ?? null,
            'trip_date' => $trip_date ?? null
        ]);
        jsonResponse(['success' => false, 'message' => bookingFeePctMigrationHint($e) ?? sameDayReturnMigrationHint($e) ?? $e->getMessage()], 400);
    }
}

function handleCheckOverlap()
{
    global $pdo;

    $response = [
        'success' => false,
        'message' => '',
        'overlaps' => []
    ];

    try {
        $trip_date = $_REQUEST['trip_date'] ?? '';
        $start_time = $_REQUEST['start_time'] ?? '';
        $duration = $_REQUEST['duration'] ?? '';
        $exclude_id = intval($_REQUEST['exclude_id'] ?? 0) ?: null;

        if (empty($trip_date) || empty($start_time) || empty($duration) || !is_numeric($duration)) {
            throw new Exception('trip_date, start_time and duration are required');
        }

        // Same calculation used when saving a booking
        $start = new DateTime($trip_date . ' ' . $start_time, new DateTimeZone(TIME_ZONE));
        $end = calculateBookingEnd($trip_date, $start_time, $duration);

        $response['overlaps'] = getOverlapsForCandidateSlot(
            $pdo,
            $trip_date,
            $start->format('H:i:s'),
            $end->format('H:i:s'),
            $exclude_id
        );
        $response['success'] = true;

    } catch (Exception $e) {
        logError('BOOKING', 'Failed to check booking overlap', [
            'error' => $e->getMessage(),
            'trip_date' => $trip_date ?? null,
            'start_time' => $start_time ?? null
        ]);
        $response['message'] = $e->getMessage();
    }

    jsonResponse($response);
}

/**
 * Marks a booking as paid or not paid (bookings.payment_received) without touching anything else.
 * Used by: assets/js/booking-payment.js (Bookings index and booking page)
 * POST/GET: id, payment_received (1 or 0)
 */
function handleUpdatePaid()
{
    global $pdo;

    try {
        $booking_id = intval($_REQUEST['id'] ?? 0);
        $paid = (isset($_REQUEST['payment_received']) && $_REQUEST['payment_received'] == '1') ? 1 : 0;

        if ($booking_id <= 0) {
            jsonResponse(['success' => false, 'message' => 'Invalid booking ID.'], 400);
            return;
        }

        $exists = $pdo->prepare("SELECT id FROM bookings WHERE id = ?");
        $exists->execute([$booking_id]);
        if (!$exists->fetchColumn()) {
            jsonResponse(['success' => false, 'message' => 'Booking not found.'], 404);
            return;
        }

        $stmt = $pdo->prepare("UPDATE bookings SET payment_received = ?, updated_at = NOW() WHERE id = ?");
        $stmt->execute([$paid, $booking_id]);

        // The calendar event title shows 💰 when paid, so refresh it now
        syncBookingCalendarEvent($pdo, $booking_id);

        logInfo('BOOKING_API', 'Payment received flag changed', [
            'booking_id' => $booking_id,
            'payment_received' => $paid,
        ]);
        jsonResponse([
            'success' => true,
            'message' => $paid ? 'Marked as prepaid.' : 'Marked as not prepaid.',
            'payment_received' => (bool) $paid,
        ]);
    } catch (PDOException $e) {
        logError('BOOKING_API', 'Failed to update payment received', ['error' => $e->getMessage()]);
        jsonResponse(['success' => false, 'message' => 'Database error occurred.'], 500);
    }
}

function handleUpdateBooking()
{
    global $pdo;

    try {
        // Sub-action: update payment method
        if (isset($_REQUEST['action']) && $_REQUEST['action'] === 'update_payment') {
            $booking_id = intval($_REQUEST['id'] ?? 0);
            $payment_method = $_REQUEST['payment_method'] ?? 'cash';

            if ($booking_id <= 0 || !isset(PAYMENT_METHODS[$payment_method])) {
                throw new Exception('Invalid booking ID or payment method.');
            }

            $stmt = $pdo->prepare("UPDATE bookings SET payment_method = ?, updated_at = NOW() WHERE id = ?");
            $stmt->execute([$payment_method, $booking_id]);

            if ($stmt->rowCount() === 0) {
                throw new Exception('Booking not found.');
            }

            // The calendar event description lists the payment method, so refresh it now
            syncBookingCalendarEvent($pdo, $booking_id);

            jsonResponse(['success' => true, 'message' => 'Payment method updated.']);
        }

        // Sub-action: update status
        if (isset($_REQUEST['action']) && $_REQUEST['action'] === 'update_status') {
            $booking_id = intval($_REQUEST['id'] ?? 0);
            $status = $_REQUEST['status'] ?? '';

            if ($booking_id <= 0 || !in_array($status, ['confirmed', 'completed'])) {
                throw new Exception('Invalid booking ID or status.');
            }

            $stmt = $pdo->prepare("UPDATE bookings SET status = ?, updated_at = NOW() WHERE id = ?");
            $stmt->execute([$status, $booking_id]);

            if ($stmt->rowCount() === 0) {
                throw new Exception('Booking not found.');
            }

            jsonResponse([
                'success' => true,
                'message' => 'Status updated to "' . htmlspecialchars($status) . '".',
                'review'  => $status === 'completed' ? getReviewOfferForBooking($pdo, $booking_id) : null,
            ]);
        }

        // Full booking update
        if (isset($_REQUEST['booking_id'])) {
            $booking_id = intval($_REQUEST['booking_id'] ?? 0);
            $contact_id = intval($_REQUEST['contact_id'] ?? 0);
            $trip_date = trim($_REQUEST['trip_date'] ?? '');
            $start_time = trim($_REQUEST['start_time'] ?? '');
            $duration = floatval($_REQUEST['duration'] ?? 1);
            $pickup_location = trim($_REQUEST['original_pickup'] ?? '');
            $other_pickup_location = trim($_REQUEST['other_pickup_location'] ?? '');
            $destination = trim($_REQUEST['original_destination'] ?? '');
            $other_destination = trim($_REQUEST['other_destination'] ?? '');
            $cost = trim($_REQUEST['cost'] ?? '');
            $other_cost = trim($_REQUEST['other_cost'] ?? '');
            $flight_number = trim($_REQUEST['flight_number'] ?? '');
            $passenger_name = trim($_REQUEST['passenger_name'] ?? '') ?: null;
            $passenger_phone = trim($_REQUEST['passenger_phone'] ?? '') ?: null;
            $description_input = trim($_REQUEST['description'] ?? '');
            $payment_method = normalizePaymentMethod($_REQUEST['payment_method'] ?? 'cash');
            $payment_received = isset($_REQUEST['payment_received']) && $_REQUEST['payment_received'] == '1' ? 1 : 0;
            $swap_locations = isset($_REQUEST['swap_locations']);
            $driver_id = intval($_REQUEST['driver_id'] ?? 0) ?: null;
            $booking_fee_pct_input = parseBookingFeePct($_REQUEST['booking_fee_pct'] ?? null, getDefaultBookingFeePct($pdo));
            $driver_notes = trim($_REQUEST['driver_notes'] ?? '');
            $language = normalizeWhatsAppLanguage($_REQUEST['language'] ?? 'en');

            // Capture flag before resolving 'other'
            $pickup_is_custom = ($pickup_location === 'other') ? 1 : 0;

            // Handle "Other" fields
            if ($pickup_location === 'other') {
                $original_pickup = $other_pickup_location;
            } else {
                $original_pickup = $pickup_location;
            }

            if ($destination === 'other') {
                $original_destination = $other_destination;
            } else {
                $original_destination = $destination;
            }

            if (empty($original_pickup) || empty($original_destination)) {
                throw new Exception('Invalid booking data');
            }

            // Same-day round trip: Cost is the one-way fare and the total is worked out from it (or the adjusted total)
            $is_same_day_return = isset($_REQUEST['same_day_return']) ? 1 : 0;
            $sameDayCost = resolveSameDayCost(
                $pdo,
                (bool) $is_same_day_return,
                $cost === 'other' ? $other_cost : $cost,
                $_REQUEST['same_day_total'] ?? ''
            );
            $final_cost = $sameDayCost['base'];
            $one_way_fare = $sameDayCost['one_way_fare'];

            // After-hours surcharge — only applied if the popup was accepted
            // client-side AND the time is genuinely within the window (never
            // trust the client-side check alone).
            // On a same-day round trip, every pickup that is after hours (outbound and return) is charged.
            $return_pickup_time = resolveReturnPickupTime((bool) $is_same_day_return, $_REQUEST['return_pickup_time'] ?? '', $start_time);
            $after_hours_confirmed = isset($_REQUEST['after_hours_confirmed']) && $_REQUEST['after_hours_confirmed'] === '1';
            $after_hours_charge = calculateAfterHoursCharge($pdo, $after_hours_confirmed, $start_time, $return_pickup_time);
            if ($after_hours_charge !== null) {
                $final_cost += $after_hours_charge;
            }

            // Which part of a same-day round trip the driver does (a single leg is half of the cost)
            $driver_leg = ($is_same_day_return && $driver_id !== null) ? normalizeDriverLeg($_REQUEST['driver_leg'] ?? '') : 'whole';
            $driverShare = getDriverLegFactor(['is_same_day_return' => $is_same_day_return, 'driver_leg' => $driver_leg]);

            // With a return time the duration follows from it (return time - start time + half an hour)
            $sameDayDuration = calculateSameDayDuration(fetchColumn($pdo, 'durations', 'hours', 'hours ASC'), $start_time, $return_pickup_time);
            if ($sameDayDuration !== null) {
                $duration = $sameDayDuration['hours'];
            }

            // Recalculate the booking fee from the chosen percentage (0% = no booking fee)
            // Null out all driver fields when no driver is selected
            $feeFields = resolveBookingFeeFields($driver_id, $final_cost * $driverShare, $booking_fee_pct_input);
            $booking_fee = $feeFields['fee'];
            $booking_fee_pct = $feeFields['pct'];
            $no_booking_fee = $feeFields['no_booking_fee'];
            if ($driver_id === null) {
                $driver_notes = null;
            }

            $start_datetime = new DateTime($trip_date . ' ' . $start_time, new DateTimeZone(TIME_ZONE));
            $end_datetime = calculateBookingEnd($trip_date, $start_time, $duration);
            $end_time_formatted = $end_datetime->format('H:i:s');

            // Fetch current data for change detection
            $stmt_fetch = $pdo->prepare("
                SELECT contact_id, trip_date, start_time, end_time, original_pickup, original_destination, 
                       was_swapped, cost, flight_number, description, payment_method
                FROM bookings 
                WHERE id = ?
            ");
            $stmt_fetch->execute([$booking_id]);
            $current = $stmt_fetch->fetch(PDO::FETCH_ASSOC);

            if (!$current) {
                throw new Exception('Booking not found.');
            }

            $description_to_save = $description_input;

            // Recalculate trip distance in case pickup/destination changed (same location rules as adding a booking)
            // A same-day round trip is always a round trip for the distance
            $is_round_trip = (isset($_REQUEST['round_trip']) || $is_same_day_return) ? 1 : 0;
            $distance_km = calculateResolvedLegDistance($pdo, fetchClientForLocation($pdo, (int) $contact_id), $original_pickup, $original_destination)['km'];
            if ($distance_km !== null && $is_round_trip) {
                $distance_km = round($distance_km * 2, 1);
            }

            $sql = "UPDATE bookings SET 
                contact_id = ?, trip_date = ?, start_time = ?, end_time = ?,
                original_pickup = ?, original_destination = ?, was_swapped = ?,
                cost = ?, flight_number = ?, description = ?, payment_method = ?, payment_received = ?,
                driver_id = ?, booking_fee = ?, booking_fee_pct = ?, no_booking_fee = ?, driver_notes = ?,
                pickup_is_custom = ?, distance_km = ?, is_round_trip = ?, after_hours_charge = ?,
                passenger_name = ?, passenger_phone = ?, language = ?,
                is_same_day_return = ?, return_pickup_time = ?, driver_leg = ?, one_way_fare = ?,
                last_confirmed_at = NULL,
                updated_at = NOW()
            WHERE id = ?";

            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                $contact_id,
                $trip_date,
                $start_time,
                $end_time_formatted,
                $original_pickup,
                $original_destination,
                $swap_locations ? 1 : 0,
                $final_cost,
                $flight_number,
                $description_to_save,
                $payment_method,
                $payment_received,
                $driver_id,
                $booking_fee,
                $booking_fee_pct,
                $no_booking_fee,
                $driver_notes ?: null,
                $pickup_is_custom,
                $distance_km,
                $is_round_trip,
                $after_hours_charge,
                $passenger_name,
                $passenger_phone,
                $language,
                $is_same_day_return,
                $return_pickup_time,
                $driver_leg,
                $one_way_fare,
                $booking_id
            ]);

            reactivateContactIfArchived($pdo, $contact_id);
            syncClientLanguageFromBooking($pdo, $contact_id, $language);

            // Fetch updated booking (with driver info)
            $stmt = $pdo->prepare("
                SELECT b.*, c.name AS client_name, c.phone AS client_phone,
                       d.name AS driver_name, d.phone AS driver_phone
                FROM bookings b
                JOIN contacts c ON b.contact_id = c.id
                LEFT JOIN drivers d ON b.driver_id = d.id
                WHERE b.id = ?
            ");
            $stmt->execute([$booking_id]);
            $bookingDetails = $stmt->fetch();

            if (!$bookingDetails) {
                throw new Exception('Booking not found after update.');
            }

            $pickup = $bookingDetails['was_swapped'] ? $bookingDetails['original_destination'] : $bookingDetails['original_pickup'];
            $destination = $bookingDetails['was_swapped'] ? $bookingDetails['original_pickup'] : $bookingDetails['original_destination'];
            $bookingDetails['pickup_location'] = $pickup;
            $bookingDetails['destination'] = $destination;

            if (!empty($bookingDetails['google_calendar_event_id'])) {
                updateBookingInGoogleCalendar($bookingDetails, $start_datetime, $end_datetime);
            }

            $fullMessage = createWhatsAppMessage($pdo, $bookingDetails);

            jsonResponse([
                'success' => true,
                'message' => "Booking for '" . htmlspecialchars($bookingDetails['client_name'], ENT_QUOTES) . "' updated.",
                'whatsapp' => "https://wa.me/" . formatPhoneNumberForWhatsApp($bookingDetails['client_phone']) . "?text=" . urlencode($fullMessage),
                'fullMessage' => $fullMessage
            ]);

        } else {
            jsonResponse(['success' => false, 'message' => 'Invalid request. No booking ID received.'], 400);
        }

    } catch (Exception $e) {
        logError('BOOKING', 'Failed to update booking', [
            'error' => $e->getMessage(),
            'booking_id' => $booking_id ?? null
        ]);
        jsonResponse(['success' => false, 'message' => bookingFeePctMigrationHint($e) ?? sameDayReturnMigrationHint($e) ?? ($e instanceof InvalidArgumentException ? $e->getMessage() : 'Update failed.')], 400);
    }
}

function handleDeleteBooking()
{
    global $pdo;

    if ($_SERVER["REQUEST_METHOD"] !== "POST" || !isset($_POST['id'])) {
        jsonResponse(['success' => false, 'message' => 'Invalid request or missing booking ID.'], 400);
    }

    $bookingId = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
    if ($bookingId === false || $bookingId <= 0) {
        jsonResponse(['success' => false, 'message' => 'Invalid booking ID.'], 400);
    }

    try {
        $booking = getBookingById($pdo, $bookingId);
        if (!$booking) {
            jsonResponse(['success' => false, 'message' => "Booking not found or already deleted."], 404);
        }

        $deleted = deleteBookingFromDb($pdo, $bookingId);
        if (!$deleted) {
            jsonResponse(['success' => false, 'message' => "Booking could not be deleted."], 404);
        }

        $googleEventId = $booking['google_calendar_event_id'] ?? null;
        $calendarDeleted = false;
        if (!empty($googleEventId)) {
            $calendarDeleted = deleteBookingFromGoogleCalendar($googleEventId);
        }

        logInfo('BOOKING', 'Booking deleted', [
            'booking_id' => $bookingId,
            'had_calendar_event' => !empty($googleEventId),
            'calendar_deleted' => $calendarDeleted,
            'client' => $booking['client_name'] ?? null
        ]);

        $message = "Booking deleted from database.";
        if (!empty($googleEventId)) {
            $message .= $calendarDeleted
                ? " Google Calendar event also deleted."
                : " (Calendar event may have been removed manually)";
        }

        jsonResponse(['success' => true, 'message' => $message]);

    } catch (PDOException $e) {
        logError('BOOKING', 'Database error during deletion', [
            'error' => $e->getMessage(),
            'booking_id' => $bookingId
        ]);
        jsonResponse(['success' => false, 'message' => 'Database error occurred while deleting.'], 500);
    } catch (Exception $e) {
        logError('BOOKING', 'Unexpected error during deletion', [
            'error' => $e->getMessage(),
            'booking_id' => $bookingId
        ]);
        jsonResponse(['success' => false, 'message' => 'An unexpected error occurred.'], 500);
    }
}

function handleUpdateGateCode()
{
    global $pdo;

    $id = intval($_POST['id'] ?? 0);
    $gate_code = trim($_POST['gate_code'] ?? '');

    if ($id <= 0) {
        jsonResponse(['success' => false, 'message' => 'Invalid booking ID.'], 400);
    }

    try {
        $stmt = $pdo->prepare("UPDATE bookings SET gate_code = ? WHERE id = ?");
        $stmt->execute([$gate_code, $id]);

        jsonResponse(['success' => true, 'message' => 'Gate code saved.']);

    } catch (PDOException $e) {
        logError('BOOKING', 'Failed to save gate code', [
            'error' => $e->getMessage(),
            'booking_id' => $id
        ]);
        jsonResponse(['success' => false, 'message' => 'Failed to save gate code.'], 500);
    }
}

// ========== REPORTS HANDLERS ==========

function handleWeeklyBookings()
{
    global $pdo;

    try {
        $sql = "
            SELECT 
                YEAR(trip_date) as year,
                WEEK(trip_date, 1) as week_number,
                MIN(trip_date) as week_start,
                MAX(trip_date) as week_end,
                COUNT(*) as booking_count,
                SUM(cost) as total_income
            FROM bookings
            WHERE trip_date >= DATE_SUB(CURDATE(), INTERVAL 12 WEEK)
            GROUP BY YEAR(trip_date), WEEK(trip_date, 1)
            ORDER BY year DESC, week_number DESC
        ";

        $stmt = $pdo->query($sql);
        $weeks = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $formatted = array_map(function ($week) {
            $start = new DateTime($week['week_start']);
            $end = new DateTime($week['week_end']);
            return [
                'week_label' => $start->format('d/m/Y') . ' - ' . formatDate($end),
                'booking_count' => (int) $week['booking_count'],
                'total_income' => (float) $week['total_income']
            ];
        }, $weeks);

        jsonResponse(['success' => true, 'data' => $formatted]);

    } catch (PDOException $e) {
        logError('BOOKING_REPORT', 'Weekly report generation failed', [
            'error' => $e->getMessage()
        ]);
        jsonResponse(['success' => false, 'message' => 'Database error occurred.'], 500);
    }
}

function handleMonthlyBookings()
{
    global $pdo;

    try {
        $currentYear = date('Y');

        $sql = "
            SELECT 
                MONTH(trip_date) as month_number,
                MONTHNAME(trip_date) as month_name,
                COUNT(*) as booking_count,
                SUM(cost) as total_income
            FROM bookings
            WHERE YEAR(trip_date) = ?
            GROUP BY MONTH(trip_date), MONTHNAME(trip_date)
            ORDER BY month_number ASC
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([$currentYear]);
        $months = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $formatted = array_map(function ($month) {
            return [
                'month_label' => $month['month_name'],
                'booking_count' => (int) $month['booking_count'],
                'total_income' => (float) $month['total_income']
            ];
        }, $months);

        jsonResponse(['success' => true, 'data' => $formatted]);

    } catch (PDOException $e) {
        logError('BOOKING_REPORT', 'Monthly report generation failed', [
            'error' => $e->getMessage()
        ]);
        jsonResponse(['success' => false, 'message' => 'Database error occurred.'], 500);
    }
}

function handleWeeklyBookingsByMonth()
{
    global $pdo;

    $year  = $_GET['year']  ?? null;
    $month = $_GET['month'] ?? null;

    if (!$year || !$month || !checkdate((int) $month, 1, (int) $year)) {
        jsonResponse(['success' => false, 'message' => 'Invalid date'], 400);
        return;
    }

    try {
        $tz       = new DateTimeZone(TIME_ZONE);
        $firstDay = new DateTime(sprintf('%04d-%02d-01', (int) $year, (int) $month), $tz);
        if ($firstDay->format('N') !== '1') {
            $firstDay->modify('next monday');
        }
        $lastDay = new DateTime(sprintf('%04d-%02d-01', (int) $year, (int) $month), $tz);
        $lastDay->modify('last day of this month');

        $today   = new DateTime('now', $tz);
        $data    = [];
        $current = clone $firstDay;
        while ($current <= $lastDay) {
            $monday = clone $current;
            $monday->setTime(0, 0, 0);
            $sunday = clone $monday;
            $sunday->modify('+6 days');

            $startStr = $monday->format('Y-m-d');
            $endStr   = $sunday->format('Y-m-d');

            $stmt = $pdo->prepare(
                "SELECT COALESCE(SUM(
                    CASE WHEN driver_id IS NOT NULL THEN COALESCE(booking_fee, 0) ELSE cost END
                 ), 0) AS total_income, COUNT(*) AS booking_count
                 FROM bookings WHERE trip_date BETWEEN ? AND ?"
            );
            $stmt->execute([$startStr, $endStr]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            $data[] = [
                'week_label'    => $monday->format('d/m/Y') . ' – ' . formatDate($sunday),
                'booking_count' => (int)   $row['booking_count'],
                'total_income'  => (float) $row['total_income'],
                'in_progress'   => ($sunday > $today),
            ];

            $current->modify('+1 week');
        }

        jsonResponse(['success' => true, 'data' => $data]);

    } catch (PDOException $e) {
        logError('BOOKING_REPORT', 'Weekly-by-month report failed', ['error' => $e->getMessage()]);
        jsonResponse(['success' => false, 'message' => 'Database error occurred.'], 500);
    }
}

// ========== FEATURE 1: TOMORROW'S BOOKINGS ==========

/**
 * Ensure the whatsapp-related schema additions exist.
 * Safe to call on every request; uses IF NOT EXISTS guards.
 */
function ensureWhatsAppSchema(PDO $pdo): void
{
    try {
        $pdo->exec("ALTER TABLE bookings ADD COLUMN IF NOT EXISTS last_confirmed_at DATETIME NULL DEFAULT NULL");
    } catch (PDOException $e) {
        // Column already exists or DB does not support IF NOT EXISTS — ignore
    }
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS whatsapp_log (
                id INT AUTO_INCREMENT PRIMARY KEY,
                booking_id INT NULL,
                contact_id INT NULL,
                message_type VARCHAR(50) NOT NULL DEFAULT 'custom',
                message_content TEXT NOT NULL,
                sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                sent_by VARCHAR(100) NOT NULL DEFAULT 'system',
                FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE SET NULL,
                FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE SET NULL,
                INDEX idx_booking_id (booking_id),
                INDEX idx_contact_id (contact_id),
                INDEX idx_sent_at (sent_at)
            )
        ");
    } catch (PDOException $e) {
        // Table already exists — ignore
    }
}

/**
 * The review request to offer in a popup after a booking is marked done, or null. The booking is
 * already saved as done by then, so a problem here is only logged.
 * Used by: handleUpdateBooking() (update_status)
 */
function getReviewOfferForBooking(PDO $pdo, int $bookingId): ?array
{
    try {
        ensureWhatsAppSchema($pdo);
        $booking = getBookingById($pdo, $bookingId);
        if (!$booking) {
            return null;
        }
        $booking['pickup_location'] = $booking['was_swapped'] ? $booking['original_destination'] : $booking['original_pickup'];
        $booking['destination'] = $booking['was_swapped'] ? $booking['original_pickup'] : $booking['original_destination'];
        return getWhatsAppReviewOffer($pdo, $booking);
    } catch (Throwable $e) {
        logError('BOOKING_API', 'Failed to build the review request', ['booking_id' => $bookingId, 'error' => $e->getMessage()]);
        return null;
    }
}

// The full booking row (and driver) is loaded because the evening message template can use any
// booking placeholder, e.g. {payment_received}, {flight_number}, {driver_name}.
function handleTomorrowsBookings()
{
    global $pdo;

    ensureWhatsAppSchema($pdo);

    try {
        $sql = "
            SELECT b.*, c.name AS client_name, c.phone AS client_phone,
                   d.name AS driver_name, d.phone AS driver_phone
            FROM bookings b
            JOIN contacts c ON b.contact_id = c.id
            LEFT JOIN drivers d ON b.driver_id = d.id
            WHERE b.trip_date = DATE_ADD(CURDATE(), INTERVAL 1 DAY)
              AND b.status != 'completed'
            ORDER BY b.start_time ASC
        ";
        $stmt = $pdo->query($sql);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $today = (new DateTime('now', new DateTimeZone(TIME_ZONE)))->format('Y-m-d');

        $bookings = [];
        foreach ($rows as $row) {
            $row['pickup_location'] = $row['was_swapped'] ? $row['original_destination'] : $row['original_pickup'];
            $row['destination'] = $row['was_swapped'] ? $row['original_pickup'] : $row['original_destination'];

            $message = createEveningConfirmationMessage($pdo, $row);
            $row['whatsapp_url'] = buildWhatsAppUrl($row['client_phone'], $message);
            $row['message_content'] = $message;
            $row['payment_badge'] = paymentMethodBadge($row['payment_method'] ?? '');
            $flight = trim((string) ($row['flight_number'] ?? ''));
            $row['flightradar_url'] = $flight !== '' && strcasecmp($flight, 'TBC') !== 0 ? buildFlightradarUrl($flight) : '';
            $row['already_confirmed'] = (
                !empty($row['last_confirmed_at']) &&
                substr($row['last_confirmed_at'], 0, 10) === $today
            );
            $bookings[] = $row;
        }

        jsonResponse(['success' => true, 'bookings' => $bookings]);

    } catch (PDOException $e) {
        logError('BOOKING_API', 'Failed to fetch tomorrow\'s bookings', ['error' => $e->getMessage()]);
        jsonResponse(['success' => false, 'message' => 'Database error occurred.'], 500);
    }
}

function handleMarkConfirmed()
{
    global $pdo;

    $id = intval($_POST['id'] ?? 0);
    $message = trim($_POST['message_content'] ?? '');

    if ($id <= 0) {
        jsonResponse(['success' => false, 'message' => 'Invalid booking ID.'], 400);
    }

    try {
        $stmt = $pdo->prepare("UPDATE bookings SET last_confirmed_at = NOW() WHERE id = ?");
        $stmt->execute([$id]);

        if ($stmt->rowCount() === 0) {
            jsonResponse(['success' => false, 'message' => 'Booking not found or could not be updated.'], 404);
            return;
        }

        // Fetch contact_id for the log entry
        $contactStmt = $pdo->prepare("SELECT contact_id FROM bookings WHERE id = ?");
        $contactStmt->execute([$id]);
        $contactId = $contactStmt->fetchColumn() ?: null;

        // Log the confirmation
        if ($message !== '') {
            $logStmt = $pdo->prepare("
                INSERT INTO whatsapp_log (booking_id, contact_id, message_type, message_content, sent_by)
                VALUES (?, ?, 'evening_confirmation', ?, 'user')
            ");
            $logStmt->execute([$id, $contactId, $message]);
        }

        logInfo('BOOKING_API', 'Booking marked as confirmed', ['booking_id' => $id]);
        jsonResponse(['success' => true]);

    } catch (PDOException $e) {
        logError('BOOKING_API', 'Failed to mark booking confirmed', [
            'error' => $e->getMessage(),
            'booking_id' => $id
        ]);
        jsonResponse(['success' => false, 'message' => 'Database error occurred.'], 500);
    }
}

// ========== FEATURE 3: WHATSAPP LOG ==========

function handleLogWhatsApp()
{
    global $pdo;

    $bookingId = !empty($_POST['booking_id']) ? intval($_POST['booking_id']) : null;
    $contactId = !empty($_POST['contact_id']) ? intval($_POST['contact_id']) : null;
    $messageType = trim($_POST['message_type'] ?? 'custom');
    $messageContent = trim($_POST['message_content'] ?? '');
    $sentBy = trim($_POST['sent_by'] ?? 'user');

    if ($messageContent === '') {
        jsonResponse(['success' => false, 'message' => 'Message content is required.'], 400);
    }

    ensureWhatsAppSchema($pdo);

    try {
        $stmt = $pdo->prepare("
            INSERT INTO whatsapp_log (booking_id, contact_id, message_type, message_content, sent_by)
            VALUES (?, ?, ?, ?, ?)
        ");
        $stmt->execute([$bookingId, $contactId, $messageType, $messageContent, $sentBy]);

        jsonResponse(['success' => true]);

    } catch (PDOException $e) {
        logError('BOOKING_API', 'Failed to log WhatsApp message', ['error' => $e->getMessage()]);
        jsonResponse(['success' => false, 'message' => 'Database error occurred.'], 500);
    }
}

function handleGetWhatsAppLog()
{
    global $pdo;

    $bookingId = !empty($_GET['booking_id']) ? intval($_GET['booking_id']) : null;
    $contactId = !empty($_GET['contact_id']) ? intval($_GET['contact_id']) : null;

    if (!$bookingId && !$contactId) {
        jsonResponse(['success' => false, 'message' => 'booking_id or contact_id required.'], 400);
    }

    ensureWhatsAppSchema($pdo);

    try {
        if ($bookingId) {
            $stmt = $pdo->prepare("
                SELECT * FROM whatsapp_log
                WHERE booking_id = ?
                ORDER BY sent_at DESC
                LIMIT 50
            ");
            $stmt->execute([$bookingId]);
        } else {
            $stmt = $pdo->prepare("
                SELECT * FROM whatsapp_log
                WHERE contact_id = ?
                ORDER BY sent_at DESC
                LIMIT 50
            ");
            $stmt->execute([$contactId]);
        }

        $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);
        jsonResponse(['success' => true, 'logs' => $logs]);

    } catch (PDOException $e) {
        logError('BOOKING_API', 'Failed to fetch WhatsApp log', ['error' => $e->getMessage()]);
        jsonResponse(['success' => false, 'message' => 'Database error occurred.'], 500);
    }
}

// ========== DRIVERS ==========

function handleGetDrivers()
{
    global $pdo;

    try {
        $stmt = $pdo->query("SELECT id, name, phone FROM drivers WHERE active = 1 ORDER BY name ASC");
        $drivers = $stmt->fetchAll(PDO::FETCH_ASSOC);
        jsonResponse(['success' => true, 'drivers' => $drivers]);
    } catch (PDOException $e) {
        logError('BOOKING_API', 'Failed to fetch drivers', ['error' => $e->getMessage()]);
        jsonResponse(['success' => false, 'message' => 'Database error occurred.'], 500);
    }
}

function handleAssignDriver()
{
    global $pdo;

    $bookingId   = intval($_POST['booking_id'] ?? 0);
    $driverIdRaw = trim($_POST['driver_id'] ?? '');
    $driverIdInt  = intval($driverIdRaw);
    $driver_id    = ($driverIdRaw !== '' && $driverIdInt > 0) ? $driverIdInt : null;
    $driver_notes   = trim($_POST['driver_notes'] ?? '') ?: null;

    if ($bookingId <= 0) {
        jsonResponse(['success' => false, 'message' => 'Invalid booking ID.'], 400);
        return;
    }

    try {
        // The fee is worked out here from the booking's stored cost and the chosen percentage
        $costStmt = $pdo->prepare("SELECT cost, is_same_day_return FROM bookings WHERE id = ?");
        $costStmt->execute([$bookingId]);
        $costRow = $costStmt->fetch(PDO::FETCH_ASSOC);
        if (!$costRow) {
            jsonResponse(['success' => false, 'message' => 'Booking not found.'], 404);
            return;
        }
        $storedCost = $costRow['cost'];

        // A driver doing one leg of a same-day round trip is paid on half of the cost
        $driver_leg = (!empty($costRow['is_same_day_return']) && $driver_id !== null) ? normalizeDriverLeg($_POST['driver_leg'] ?? '') : 'whole';
        $driverShare = getDriverLegFactor(['is_same_day_return' => $costRow['is_same_day_return'], 'driver_leg' => $driver_leg]);

        $pctInput = parseBookingFeePct($_POST['booking_fee_pct'] ?? null, getDefaultBookingFeePct($pdo));
        $feeFields = resolveBookingFeeFields($driver_id, (float) $storedCost * $driverShare, $pctInput);
        $booking_fee = $feeFields['fee'];
        $booking_fee_pct = $feeFields['pct'];
        $no_booking_fee = $feeFields['no_booking_fee'];

        $stmt = $pdo->prepare(
            "UPDATE bookings SET driver_id = ?, booking_fee = ?, booking_fee_pct = ?, no_booking_fee = ?, driver_notes = ?, driver_leg = ?, updated_at = NOW() WHERE id = ?"
        );
        $stmt->execute([$driver_id, $booking_fee, $booking_fee_pct, $no_booking_fee, $driver_notes, $driver_leg, $bookingId]);

        logInfo('BOOKING_API', 'Driver assigned to booking', [
            'booking_id'     => $bookingId,
            'driver_id'      => $driver_id,
            'fee'            => $booking_fee,
            'fee_pct'        => $booking_fee_pct,
            'no_booking_fee' => $no_booking_fee,
            'driver_leg'     => $driver_leg,
        ]);

        // Sync the Google Calendar event so the 👤 icon (and driver info in
        // the event description) reflects this immediately, instead of
        // waiting for the booking's next edit-save to regenerate the title.
        syncBookingCalendarEvent($pdo, $bookingId);

        jsonResponse(['success' => true, 'message' => $driver_id ? 'Driver assigned.' : 'Driver removed.']);

    } catch (PDOException $e) {
        logError('BOOKING_API', 'Failed to assign driver', [
            'error'      => $e->getMessage(),
            'booking_id' => $bookingId,
        ]);
        jsonResponse(['success' => false, 'message' => bookingFeePctMigrationHint($e) ?? sameDayReturnMigrationHint($e) ?? 'Database error occurred.'], 500);
    }
}

// ========== REPORTS: MONTHLY BOOKINGS LIST ==========

function handleMonthlyBookingsList()
{
    global $pdo;

    $year  = $_GET['year']  ?? null;
    $month = $_GET['month'] ?? null;

    if (!$year || !$month || !checkdate((int) $month, 1, (int) $year)) {
        jsonResponse(['success' => false, 'message' => 'Invalid date'], 400);
        return;
    }

    try {
        $startDate = (new DateTime(sprintf('%04d-%02d-01', (int) $year, (int) $month)))->format('Y-m-d');
        $endDate   = (new DateTime(sprintf('%04d-%02d-01', (int) $year, (int) $month)))
            ->modify('last day of this month')->format('Y-m-d');

        $stmt = $pdo->prepare("
            SELECT b.id, b.trip_date, b.start_time, b.original_pickup, b.original_destination,
                   b.was_swapped, b.cost, b.booking_fee, b.payment_method, b.payment_received,
                   c.name AS client_name,
                   d.name AS driver_name
            FROM bookings b
            JOIN contacts c ON b.contact_id = c.id
            LEFT JOIN drivers d ON b.driver_id = d.id
            WHERE b.trip_date BETWEEN ? AND ?
            ORDER BY b.trip_date ASC, b.start_time ASC
        ");
        $stmt->execute([$startDate, $endDate]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Same "against all bookings" overlap rule as everywhere else.
        $overlapMap = getBookingOverlapsForDates($pdo, array_column($rows, 'trip_date'));

        $bookings = [];
        foreach ($rows as $row) {
            $pickup      = $row['was_swapped'] ? $row['original_destination'] : $row['original_pickup'];
            $destination = $row['was_swapped'] ? $row['original_pickup']      : $row['original_destination'];
            $bookings[] = [
                'id'          => (int) $row['id'],
                'trip_date'   => formatDate($row['trip_date']),
                'start_time'  => date('H:i', strtotime($row['start_time'])),
                'client_name' => $row['client_name'],
                'pickup'      => $pickup,
                'destination' => $destination,
                'cost'        => (float) $row['cost'],
                'booking_fee' => $row['booking_fee'] !== null ? (float) $row['booking_fee'] : null,
                'payment_badge'    => paymentMethodBadge($row['payment_method'] ?? ''),
                'payment_received' => (bool) $row['payment_received'],
                'driver_name' => $row['driver_name'] ?? null,
                'overlaps'    => $overlapMap[(int) $row['id']] ?? [],
            ];
        }

        jsonResponse(['success' => true, 'bookings' => $bookings]);

    } catch (PDOException $e) {
        logError('BOOKING_REPORT', 'Monthly bookings list failed', ['error' => $e->getMessage()]);
        jsonResponse(['success' => false, 'message' => 'Database error occurred.'], 500);
    }
}

/**
 * Live distance check for the booking forms (assets/js/booking-distance.js): how far is it from pickup to
 * destination, and did Google understand both addresses? Returns ready-made inline text plus the raw numbers.
 * GET: origin, destination, round_trip (1 = also show the there-and-back total), contact_id (the client, so their
 * home address is measured from their GPS pin / estate gate / saved Google place)
 */
function handleCheckDistance()
{
    global $pdo;

    $origin    = trim($_GET['origin'] ?? '');
    $dest      = trim($_GET['destination'] ?? '');
    $roundTrip = ($_GET['round_trip'] ?? '') === '1';
    if ($origin === '' || $dest === '') {
        jsonResponse(['success' => true, 'level' => 'info', 'message' => '', 'km' => null]);
    }

    $limit  = getDistanceWarningKm($pdo);
    $result = calculateResolvedLegDistance($pdo, fetchClientForLocation($pdo, intval($_GET['contact_id'] ?? 0)), $origin, $dest);
    $text   = distanceCheckMessage($result, $origin, $dest, $limit, 'one way', $roundTrip);

    jsonResponse([
        'success' => true,
        'level'   => $text['level'],
        'message' => $text['message'],
        'km'      => $result['km'],
        'limit'   => $limit,
    ]);
}

/**
 * Show map on the booking view: the driving route from the pickup to the destination as shown on the booking
 * (swap-aware), with each end placed by the same rules as the saved distance (GPS pin, estate gate, saved
 * Google place, typed text). A round trip or same-day round trip also gets the way back.
 * Only asked for when the map button is tapped. GET: id
 */
function handleRouteMap()
{
    global $pdo;

    $booking = getBookingById($pdo, intval($_GET['id'] ?? 0));
    if (!$booking) {
        jsonResponse(['success' => false, 'message' => 'Booking not found.'], 404);
    }

    $from   = $booking['was_swapped'] ? $booking['original_destination'] : $booking['original_pickup'];
    $to     = $booking['was_swapped'] ? $booking['original_pickup'] : $booking['original_destination'];
    $client = fetchClientForLocation($pdo, (int) $booking['contact_id']);
    $a = resolveTripPoint($pdo, (string) $from, $client);
    $b = resolveTripPoint($pdo, (string) $to, $client);

    $there = requestRoute($a, $b);
    if (!$there) {
        jsonResponse(['success' => false, 'message' => 'Google could not find a driving route for this booking.']);
    }
    $back = (!empty($booking['is_round_trip']) || !empty($booking['is_same_day_return'])) ? requestRoute($b, $a) : null;

    jsonResponse([
        'success' => true,
        'message' => '',
        'there'   => $there,
        'back'    => $back,
    ]);
}
