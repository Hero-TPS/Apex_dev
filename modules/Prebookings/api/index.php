<?php
// modules/Prebookings/api/index.php

require_once __DIR__ . '/../../../config.php';
require_once ROOT_DIR . '/includes/auth_api.php';
require_once ROOT_DIR . '/includes/helpers.php';
require_once ROOT_DIR . '/google-auth.php';
require_once ROOT_DIR . '/modules/Bookings/helpers.php';
require_once ROOT_DIR . '/modules/WhatsApp/helpers.php';

$action = $_REQUEST['action'] ?? '';

try {
    switch ($action) {
        case 'list':
            handleList();
            break;
        case 'add':
            handleAdd();
            break;
        case 'update':
            handleUpdate();
            break;
        case 'delete':
            handleDelete();
            break;
        case 'convert':
            handleConvert();
            break;
        default:
            jsonResponse(['success' => false, 'message' => 'Unknown action'], 400);
    }
} catch (Exception $e) {
    logCritical('PREBOOKING_API', 'Unhandled exception', [
        'error'  => $e->getMessage(),
        'action' => $action,
    ]);
    jsonResponse(['success' => false, 'message' => 'Server error occurred'], 500);
}

// ========== HANDLERS ==========

function handleList()
{
    global $pdo;

    try {
        $show = $_GET['show'] ?? 'upcoming';
        $tz   = new DateTimeZone(TIME_ZONE);
        $today = (new DateTime('now', $tz))->format('Y-m-d');

        if ($show === 'day') {
            // One day's tentative bookings, for the day view on the Bookings index
            $day = DateTime::createFromFormat('!Y-m-d', $_GET['date'] ?? '', $tz);
            if (!$day) {
                jsonResponse(['success' => false, 'message' => 'Invalid date.']);
            }
            $stmt = $pdo->prepare("
                SELECT p.*, c.name AS client_name, c.phone AS client_phone, c.language AS client_language, d.name AS driver_name
                FROM prebookings p
                JOIN contacts c ON p.contact_id = c.id
                LEFT JOIN drivers d ON p.driver_id = d.id
                WHERE p.converted_booking_id IS NULL
                  AND p.trip_date = ?
                ORDER BY p.start_time ASC
            ");
            $stmt->execute([$day->format('Y-m-d')]);
        } elseif ($show === 'all') {
            $stmt = $pdo->query("
                SELECT p.*, c.name AS client_name, c.phone AS client_phone, c.language AS client_language, d.name AS driver_name
                FROM prebookings p
                JOIN contacts c ON p.contact_id = c.id
                LEFT JOIN drivers d ON p.driver_id = d.id
                WHERE p.converted_booking_id IS NULL
                ORDER BY p.trip_date ASC, p.start_time ASC
                LIMIT 200
            ");
        } else {
            $stmt = $pdo->prepare("
                SELECT p.*, c.name AS client_name, c.phone AS client_phone, c.language AS client_language, d.name AS driver_name
                FROM prebookings p
                JOIN contacts c ON p.contact_id = c.id
                LEFT JOIN drivers d ON p.driver_id = d.id
                WHERE p.converted_booking_id IS NULL
                  AND p.trip_date >= ?
                ORDER BY p.trip_date ASC, p.start_time ASC
                LIMIT 100
            ");
            $stmt->execute([$today]);
        }

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $prebookings = [];
        $todayObj = new DateTime('today', $tz);

        foreach ($rows as $row) {
            $dateObj  = new DateTime($row['trip_date'], $tz);
            $isPast   = $dateObj < $todayObj;
            $effPickup = !empty($row['was_swapped'])
                ? ($row['original_destination'] ?? '')
                : ($row['original_pickup'] ?? '');
            $effDest   = !empty($row['was_swapped'])
                ? ($row['original_pickup'] ?? '')
                : ($row['original_destination'] ?? '');

            // Flight number only when a real one is set (blank or "TBC" shows nothing)
            $flight = trim((string) ($row['flight_number'] ?? ''));
            if (strcasecmp($flight, 'TBC') === 0) $flight = '';

            $prebookings[] = [
                'id'            => (int) $row['id'],
                'contact_id'    => (int) $row['contact_id'],
                'trip_date'     => $dateObj->format('d/m/y'),
                'trip_date_raw' => $row['trip_date'],
                'start_time'    => $row['start_time'] ? substr($row['start_time'], 0, 5) : '',
                'client_name'   => $row['client_name'],
                'client_phone'  => formatPhoneNumberForWhatsApp($row['client_phone'] ?? ''),
                'pickup_location' => $effPickup,
                'destination'   => $effDest,
                'cost'          => $row['cost'] ? 'R' . number_format((float) $row['cost'], 2) : '',
                'description'   => $row['description'] ?? '',
                'flight_number'   => $flight,
                'flightradar_url' => $flight !== '' ? buildFlightradarUrl($flight) : '',
                'driver_name'   => $row['driver_name'] ?? '',
                'is_past'       => $isPast,
                'whatsapp_url'  => buildWhatsAppUrl($row['client_phone'] ?? '', createPrebookingWhatsAppMessage($pdo, [
                    'client_name'          => $row['client_name'],
                    'trip_date'            => $row['trip_date'],
                    'start_time'           => $row['start_time'] ?? '',
                    'original_pickup'      => $row['original_pickup'] ?? '',
                    'original_destination' => $row['original_destination'] ?? '',
                    'was_swapped'          => $row['was_swapped'] ?? 0,
                    'cost'                 => $row['cost'] ?? '',
                    'description'          => $row['description'] ?? '',
                    'passenger_name'       => $row['passenger_name'] ?? '',
                    'passenger_phone'      => $row['passenger_phone'] ?? '',
                    'language'             => $row['client_language'] ?? 'en',
                ])),
            ];
        }

        jsonResponse(['success' => true, 'prebookings' => $prebookings]);

    } catch (PDOException $e) {
        logError('PREBOOKING', 'Failed to list prebookings', ['error' => $e->getMessage()]);
        jsonResponse(['success' => false, 'message' => 'Database error.'], 500);
    }
}

/**
 * Driver allocation fields posted by the add / edit forms.
 * No driver means no booking fee percentage and no driver notes (same as a normal booking).
 * Returns [driver_id|null, booking_fee_pct|null, driver_notes|null]. A driver that does not
 * exist or is inactive is ignored.
 */
function readPrebookingDriverFields(PDO $pdo): array
{
    $driverId = intval($_POST['driver_id'] ?? 0);
    if ($driverId > 0) {
        $stmt = $pdo->prepare("SELECT id FROM drivers WHERE id = ? AND active = 1");
        $stmt->execute([$driverId]);
        if ($stmt->fetchColumn() === false) {
            $driverId = 0;
        }
    }
    if ($driverId <= 0) {
        return [null, null, null];
    }
    $feePct = parseBookingFeePct($_POST['booking_fee_pct'] ?? null, getDefaultBookingFeePct($pdo));
    $notes  = trim((string) ($_POST['driver_notes'] ?? ''));
    return [$driverId, $feePct, $notes !== '' ? $notes : null];
}

function handleAdd()
{
    global $pdo;

    $contactId    = intval($_POST['contact_id'] ?? 0);
    $tripDate     = trim($_POST['trip_date'] ?? '');
    $startTime    = trim($_POST['start_time'] ?? '');
    $originalPickup = trim($_POST['original_pickup'] ?? '');
    $originalDest = trim($_POST['original_destination'] ?? '');
    $cost         = trim($_POST['cost'] ?? '');
    $description  = trim($_POST['description'] ?? '');
    $passengerName  = trim($_POST['passenger_name'] ?? '') ?: null;
    $passengerPhone = trim($_POST['passenger_phone'] ?? '') ?: null;
    $flightNumber   = trim($_POST['flight_number'] ?? '') ?: null;

    if ($contactId <= 0) {
        jsonResponse(['success' => false, 'message' => 'Please select a client.'], 400);
    }
    if (!$tripDate || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $tripDate)) {
        jsonResponse(['success' => false, 'message' => 'A valid date is required.'], 400);
    }

    $startTimeVal = ($startTime && preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $startTime)) ? $startTime : null;
    $pickupVal    = $originalPickup !== '' ? $originalPickup : null;
    $destVal      = $originalDest !== '' ? $originalDest : null;
    $costVal      = ($cost !== '' && is_numeric($cost) && (float)$cost > 0) ? (float)$cost : null;
    $descVal      = $description !== '' ? $description : null;
    $wasSwapped   = isset($_POST['swap_locations']) && $_POST['swap_locations'] === '1' ? 1 : 0;

    try {
        $stmt = $pdo->prepare("SELECT name, phone FROM contacts WHERE id = ? LIMIT 1");
        $stmt->execute([$contactId]);
        $contact = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$contact) {
            jsonResponse(['success' => false, 'message' => 'Client not found.'], 404);
        }

        [$driverId, $feePct, $driverNotes] = readPrebookingDriverFields($pdo);

        // Same form sent again (Back + Save, old tab, double tap): nothing new is saved
        $formToken = (string) ($_POST['form_token'] ?? '');
        $alreadySavedId = claimFormToken($formToken);
        if ($alreadySavedId !== null) {
            logInfo('PREBOOKING', 'Duplicate save of the add form blocked', ['prebooking_id' => $alreadySavedId]);
            jsonResponse([
                'success'       => false,
                'duplicate'     => true,
                'message'       => 'This prebooking was already saved.',
                'prebooking_id' => $alreadySavedId,
            ], 409);
        }

        $ins = $pdo->prepare("
            INSERT INTO prebookings (contact_id, trip_date, start_time, original_pickup, original_destination, was_swapped, cost, description, passenger_name, passenger_phone, flight_number, driver_id, booking_fee_pct, driver_notes)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $ins->execute([$contactId, $tripDate, $startTimeVal, $pickupVal, $destVal, $wasSwapped, $costVal, $descVal, $passengerName, $passengerPhone, $flightNumber, $driverId, $feePct, $driverNotes]);
        $prebookingId = (int) $pdo->lastInsertId();
        completeFormToken($formToken, $prebookingId);

        reactivateContactIfArchived($pdo, $contactId);

        $calData = [
            'id'                   => $prebookingId,
            'client_name'          => $contact['name'],
            'client_phone'         => $contact['phone'] ?? '',
            'trip_date'            => $tripDate,
            'start_time'           => $startTimeVal,
            'original_pickup'      => $pickupVal,
            'original_destination' => $destVal,
            'was_swapped'          => $wasSwapped,
            'cost'                 => $costVal,
            'description'          => $descVal,
        ];
        $eventId = createPrebookingInGoogleCalendar($calData);
        if ($eventId) {
            $upd = $pdo->prepare("UPDATE prebookings SET google_calendar_event_id = ? WHERE id = ?");
            $upd->execute([$eventId, $prebookingId]);
        }

        logInfo('PREBOOKING', 'Prebooking created', [
            'prebooking_id'  => $prebookingId,
            'contact_id'     => $contactId,
            'trip_date'      => $tripDate,
            'calendar_event' => $eventId ?? 'none',
        ]);

        jsonResponse(['success' => true, 'message' => 'Prebooking saved.', 'prebooking_id' => $prebookingId]);

    } catch (PDOException $e) {
        logError('PREBOOKING', 'Failed to create prebooking', ['error' => $e->getMessage()]);
        jsonResponse(['success' => false, 'message' => 'Failed to save prebooking. If a column is missing, run Services → Database Updates.'], 500);
    }
}

function handleUpdate()
{
    global $pdo;

    $id           = intval($_POST['id'] ?? 0);
    $tripDate     = trim($_POST['trip_date'] ?? '');
    $startTime    = trim($_POST['start_time'] ?? '');
    $originalPickup = trim($_POST['original_pickup'] ?? '');
    $originalDest = trim($_POST['original_destination'] ?? '');
    $cost         = trim($_POST['cost'] ?? '');
    $description  = trim($_POST['description'] ?? '');
    $passengerName  = trim($_POST['passenger_name'] ?? '') ?: null;
    $passengerPhone = trim($_POST['passenger_phone'] ?? '') ?: null;
    $flightNumber   = trim($_POST['flight_number'] ?? '') ?: null;

    if ($id <= 0) {
        jsonResponse(['success' => false, 'message' => 'Invalid prebooking ID.'], 400);
    }
    if (!$tripDate || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $tripDate)) {
        jsonResponse(['success' => false, 'message' => 'A valid date is required.'], 400);
    }

    $startTimeVal = ($startTime && preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $startTime)) ? $startTime : null;
    $pickupVal    = $originalPickup !== '' ? $originalPickup : null;
    $destVal      = $originalDest !== '' ? $originalDest : null;
    $costVal      = ($cost !== '' && is_numeric($cost) && (float)$cost > 0) ? (float)$cost : null;
    $descVal      = $description !== '' ? $description : null;
    $wasSwapped   = isset($_POST['swap_locations']) && $_POST['swap_locations'] === '1' ? 1 : 0;

    try {
        // Fetch existing record for calendar event ID and client info
        $stmt = $pdo->prepare("
            SELECT p.google_calendar_event_id, c.name AS client_name, c.phone AS client_phone
            FROM prebookings p
            JOIN contacts c ON p.contact_id = c.id
            WHERE p.id = ? AND p.converted_booking_id IS NULL
            LIMIT 1
        ");
        $stmt->execute([$id]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$existing) {
            jsonResponse(['success' => false, 'message' => 'Prebooking not found.'], 404);
        }

        // Update the database record
        [$driverId, $feePct, $driverNotes] = readPrebookingDriverFields($pdo);

        $upd = $pdo->prepare("
            UPDATE prebookings
            SET trip_date = ?, start_time = ?, original_pickup = ?, original_destination = ?, was_swapped = ?, cost = ?, description = ?, passenger_name = ?, passenger_phone = ?, flight_number = ?,
                driver_id = ?, booking_fee_pct = ?, driver_notes = ?
            WHERE id = ?
        ");
        $upd->execute([$tripDate, $startTimeVal, $pickupVal, $destVal, $wasSwapped, $costVal, $descVal, $passengerName, $passengerPhone, $flightNumber, $driverId, $feePct, $driverNotes, $id]);

        // Update Google Calendar event if one exists
        $calData = [
            'id'                   => $id,
            'client_name'          => $existing['client_name'],
            'client_phone'         => $existing['client_phone'] ?? '',
            'trip_date'            => $tripDate,
            'start_time'           => $startTimeVal,
            'original_pickup'      => $pickupVal,
            'original_destination' => $destVal,
            'was_swapped'          => $wasSwapped,
            'cost'                 => $costVal,
            'description'          => $descVal,
        ];

        if (!empty($existing['google_calendar_event_id'])) {
            // Delete old event and create a fresh one (simpler than PATCH for all-day ↔ timed transitions)
            deletePrebookingFromGoogleCalendar($existing['google_calendar_event_id']);
            $newEventId = createPrebookingInGoogleCalendar($calData);
            $updCal = $pdo->prepare("UPDATE prebookings SET google_calendar_event_id = ? WHERE id = ?");
            $updCal->execute([$newEventId ?: null, $id]);
        } else {
            // No existing event — create one now
            $newEventId = createPrebookingInGoogleCalendar($calData);
            if ($newEventId) {
                $updCal = $pdo->prepare("UPDATE prebookings SET google_calendar_event_id = ? WHERE id = ?");
                $updCal->execute([$newEventId, $id]);
            }
        }

        logInfo('PREBOOKING', 'Prebooking updated', [
            'prebooking_id'  => $id,
            'trip_date'      => $tripDate,
            'calendar_event' => $newEventId ?? 'none',
        ]);

        jsonResponse(['success' => true, 'message' => 'Prebooking updated.']);

    } catch (PDOException $e) {
        logError('PREBOOKING', 'Failed to update prebooking', ['error' => $e->getMessage(), 'id' => $id]);
        jsonResponse(['success' => false, 'message' => 'Failed to update prebooking. If a column is missing, run Services → Database Updates.'], 500);
    }
}

function handleDelete()
{
    global $pdo;

    $id = intval($_POST['id'] ?? 0);
    if ($id <= 0) {
        jsonResponse(['success' => false, 'message' => 'Invalid prebooking ID.'], 400);
    }

    try {
        $stmt = $pdo->prepare("SELECT google_calendar_event_id FROM prebookings WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            jsonResponse(['success' => false, 'message' => 'Prebooking not found.'], 404);
        }

        if (!empty($row['google_calendar_event_id'])) {
            deletePrebookingFromGoogleCalendar($row['google_calendar_event_id']);
        }

        $del = $pdo->prepare("DELETE FROM prebookings WHERE id = ?");
        $del->execute([$id]);

        logInfo('PREBOOKING', 'Prebooking deleted', ['prebooking_id' => $id]);
        jsonResponse(['success' => true, 'message' => 'Prebooking deleted.']);

    } catch (PDOException $e) {
        logError('PREBOOKING', 'Failed to delete prebooking', ['error' => $e->getMessage(), 'id' => $id]);
        jsonResponse(['success' => false, 'message' => 'Failed to delete prebooking.'], 500);
    }
}

function handleConvert()
{
    global $pdo;

    $id = intval($_POST['id'] ?? 0);
    if ($id <= 0) {
        jsonResponse(['success' => false, 'message' => 'Invalid prebooking ID.'], 400);
    }

    try {
        $stmt = $pdo->prepare("
            SELECT p.*, c.name AS client_name, c.phone AS client_phone
            FROM prebookings p
            JOIN contacts c ON p.contact_id = c.id
            WHERE p.id = ? AND p.converted_booking_id IS NULL
            LIMIT 1
        ");
        $stmt->execute([$id]);
        $pre = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$pre) {
            jsonResponse(['success' => false, 'message' => 'Prebooking not found or already converted.'], 404);
        }

        if (!empty($pre['google_calendar_event_id'])) {
            deletePrebookingFromGoogleCalendar($pre['google_calendar_event_id']);
            $upd = $pdo->prepare("UPDATE prebookings SET google_calendar_event_id = NULL WHERE id = ?");
            $upd->execute([$id]);
        }

        $params = http_build_query(array_filter([
            'contact_id'      => $pre['contact_id'],
            'contact_name'    => $pre['client_name'],
            'trip_date'       => $pre['trip_date'],
            'start_time'      => $pre['start_time'] ?? '',
            'pickup'          => $pre['original_pickup'] ?? '',
            'destination'     => $pre['original_destination'] ?? '',
            'swap_locations'  => !empty($pre['was_swapped']) ? '1' : '',
            'cost'            => $pre['cost'] ?? '',
            'description'     => $pre['description'] ?? '',
            'passenger_name'  => $pre['passenger_name'] ?? '',
            'passenger_phone' => $pre['passenger_phone'] ?? '',
            'flight_number'   => $pre['flight_number'] ?? '',
            'driver_id'       => $pre['driver_id'] ?? '',
            'booking_fee_pct' => $pre['booking_fee_pct'] ?? '',
            'driver_notes'    => $pre['driver_notes'] ?? '',
            'from_prebooking' => $id,
        ], fn($v) => $v !== '' && $v !== null));

        $redirectUrl = BASE_URL . '/modules/Bookings/add.php?' . $params;

        logInfo('PREBOOKING', 'Prebooking conversion started', ['prebooking_id' => $id]);
        jsonResponse(['success' => true, 'redirect_url' => $redirectUrl]);

    } catch (PDOException $e) {
        logError('PREBOOKING', 'Failed to convert prebooking', ['error' => $e->getMessage(), 'id' => $id]);
        jsonResponse(['success' => false, 'message' => 'Failed to convert prebooking.'], 500);
    }
}
