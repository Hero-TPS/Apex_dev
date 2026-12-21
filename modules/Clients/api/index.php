<?php
// modules/Clients/api/index.php

require_once __DIR__ . '/../../../config.php';
require_once ROOT_DIR . '/google-auth.php'; // getGoogleAccessToken() for the calendar updates (Assign driver, archiving)
require_once ROOT_DIR . '/includes/helpers.php';
require_once ROOT_DIR . '/modules/Bookings/helpers.php'; // for deleteBookingFromGoogleCalendar() when archiving cancels future bookings
require_once ROOT_DIR . '/modules/WhatsApp/helpers.php'; // client-level WhatsApp messages for the clients list menu

header('Content-Type: application/json');
require_once ROOT_DIR . '/includes/auth_api.php';

$action = $_REQUEST['action'] ?? 'get';

try {
    switch ($action) {
        case 'get':
            handleGetClients();
            break;
        case 'get_csv':
            handleGetClientsCsv();
            break;
        case 'get_single':
            handleGetSingleClient();
            break;
        case 'add':
            handleAddClient();
            break;
        case 'update':
            handleUpdateClient();
            break;
        case 'delete':
            handleDeleteClient();
            break;
        case 'check_address':
            handleCheckAddress();
            break;
        case 'save_pickup_gps':
            handleSavePickupGps();
            break;
        case 'clear_pickup_gps':
            handleClearPickupGps();
            break;
        case 'update_wa_status':
            handleUpdateWaStatus();
            break;
        case 'toggle_archive':
            handleToggleArchive();
            break;
        case 'group_message':
            handleGroupMessage();
            break;
        case 'assign_driver_group':
            handleAssignDriverGroup();
            break;
        case 'link':
            handleLinkClient();
            break;
        case 'unlink':
            handleUnlinkClient();
            break;
        case 'link_search':
            handleLinkSearch();
            break;
        default:
            jsonResponse(['success' => false, 'message' => 'Unknown action'], 400);
    }
} catch (Exception $e) {
    logCritical('CLIENT_API', 'Unhandled exception', [
        'error' => $e->getMessage(),
        'action' => $action
    ]);
    jsonResponse(['success' => false, 'message' => 'Server error occurred'], 500);
}

// ========== HANDLERS ==========

function handleGetClients()
{
    global $pdo;

    // Support new `filter` param (all | with_bookings | without_bookings | archived)
    // Fall back to legacy `only_with_bookings` for backward-compat.
    $allowedFilters = ['all', 'with_bookings', 'without_bookings', 'archived'];
    $filter = $_GET['filter'] ?? null;
    if ($filter === null) {
        $onlyWithBookings = isset($_GET['only_with_bookings']) && $_GET['only_with_bookings'] == 1;
        $filter = $onlyWithBookings ? 'with_bookings' : 'all';
    } elseif (!in_array($filter, $allowedFilters, true)) {
        $filter = 'all';
    }

    try {
        $sql = buildClientsQuery($filter);
        $stmt = $pdo->query($sql);
        $contacts = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Purely a display concern for the "Last Booking" column — MAX(trip_date)
        // is the most recent booking chronologically, which can be an upcoming
        // one rather than a past one. Flagged here so the UI can label it
        // "Upcoming" instead of implying it already happened. Independent of
        // handleToggleArchive()'s own "upcoming" check, which decides what gets
        // deleted on archive — this doesn't touch that.
        $today = (new DateTime('now', new DateTimeZone(TIME_ZONE)))->format('Y-m-d');

        // Messages that only need the client (bank details, pickup message, ...) for the WhatsApp menu
        $waTemplates = getWhatsAppClientMenuTemplates($pdo);

        foreach ($contacts as &$contact) {
            $contact['whatsapp_phone'] = formatPhoneNumberForWhatsApp($contact['phone'] ?? '');
            $contact['wa_messages'] = $contact['whatsapp_phone'] !== ''
                ? getWhatsAppClientMessages($pdo, $waTemplates, $contact['name'] ?? '', $contact['phone'] ?? '', normalizeWhatsAppLanguage($contact['language'] ?? 'en'))
                : [];
            if (!empty($contact['last_booking_date'])) {
                $contact['last_booking_is_future'] = $contact['last_booking_date'] >= $today;
                $contact['last_booking_date'] = date('d M Y', strtotime($contact['last_booking_date']));
            } else {
                $contact['last_booking_is_future'] = false;
            }
        }
        unset($contact);

        jsonResponse([
            'success' => true,
            'contacts' => $contacts
        ]);

    } catch (PDOException $e) {
        logError('CLIENT', 'Failed to fetch clients', [
            'error' => $e->getMessage(),
            'filter' => $filter
        ]);
        jsonResponse(['success' => false, 'message' => 'Database error'], 500);
    }
}

function handleGetClientsCsv()
{
    global $pdo;

    $allowedFilters = ['all', 'with_bookings', 'without_bookings', 'archived'];
    $filter = $_GET['filter'] ?? 'all';
    if (!in_array($filter, $allowedFilters, true)) {
        $filter = 'all';
    }
    $labelMap = [
        'all'              => 'All Clients',
        'with_bookings'    => 'Clients With Bookings',
        'without_bookings' => 'Clients Without Bookings',
        'archived'         => 'Archived Clients',
    ];
    $label = $labelMap[$filter] ?? 'Clients';
    $filename = str_replace(' ', '_', $label) . '_' . date('Y-m-d') . '.csv';

    try {
        $sql = buildClientsQuery($filter);
        $stmt = $pdo->query($sql);
        $contacts = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Send CSV headers (override JSON header set earlier)
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Pragma: no-cache');
        header('Expires: 0');

        $out = fopen('php://output', 'w');
        // BOM for Excel UTF-8 compatibility
        fputs($out, "\xEF\xBB\xBF");
        // Column headers — include WA Status for the without_bookings export
        $headers = ['Name', 'Phone', 'Email', 'Address', 'Additional Info', 'Bookings', 'Last Booking'];
        if ($filter === 'without_bookings') {
            $headers[] = 'WA Status';
        }
        fputcsv($out, $headers);

        $today = (new DateTime('now', new DateTimeZone(TIME_ZONE)))->format('Y-m-d');

        foreach ($contacts as $c) {
            $lastBooking = '';
            if (!empty($c['last_booking_date'])) {
                $lastBooking = date('d M Y', strtotime($c['last_booking_date']));
                if ($c['last_booking_date'] >= $today) {
                    $lastBooking = 'Upcoming: ' . $lastBooking;
                }
            }
            $row = [
                $c['name']            ?? '',
                $c['phone']           ?? '',
                $c['email']           ?? '',
                $c['address']         ?? '',
                $c['additional_info'] ?? '',
                $c['booking_count']   ?? 0,
                $lastBooking,
            ];
            if ($filter === 'without_bookings') {
                $row[] = $c['wa_status'] ?? '';
            }
            fputcsv($out, $row);
        }
        fclose($out);
        exit;

    } catch (PDOException $e) {
        logError('CLIENT', 'Failed to export clients CSV', [
            'error'  => $e->getMessage(),
            'filter' => $filter
        ]);
        // Restore JSON header for error response
        header('Content-Type: application/json');
        jsonResponse(['success' => false, 'message' => 'Database error'], 500);
    }
}

function buildClientsQuery($filter)
{
    switch ($filter) {
        case 'with_bookings':
            return "
                SELECT
                    c.*,
                    COUNT(DISTINCT b.id) AS booking_count,
                    MAX(b.trip_date) AS last_booking_date
                FROM contacts c
                INNER JOIN bookings b ON c.id = b.contact_id
                WHERE c.is_archived = 0
                GROUP BY c.id
                ORDER BY c.name ASC
            ";
        case 'without_bookings':
            return "
                SELECT
                    c.*,
                    0 AS booking_count,
                    NULL AS last_booking_date
                FROM contacts c
                WHERE c.is_archived = 0
                  AND NOT EXISTS (SELECT 1 FROM bookings b WHERE b.contact_id = c.id)
                ORDER BY c.name ASC
            ";
        case 'archived':
            return "
                SELECT
                    c.*,
                    (SELECT COUNT(*) FROM bookings b WHERE b.contact_id = c.id) AS booking_count,
                    (SELECT MAX(b.trip_date) FROM bookings b WHERE b.contact_id = c.id) AS last_booking_date
                FROM contacts c
                WHERE c.is_archived = 1
                ORDER BY c.name ASC
            ";
        default: // 'all' — active (non-archived) clients only
            return "
                SELECT
                    c.*,
                    (SELECT COUNT(*) FROM bookings b WHERE b.contact_id = c.id) AS booking_count,
                    (SELECT MAX(b.trip_date) FROM bookings b WHERE b.contact_id = c.id) AS last_booking_date
                FROM contacts c
                WHERE c.is_archived = 0
                ORDER BY c.name ASC
            ";
    }
}

function handleGetSingleClient()
{
    global $pdo;
    
    $id = intval($_GET['id'] ?? 0);
    
    if ($id <= 0) {
        jsonResponse(['success' => false, 'message' => 'Invalid client ID'], 400);
    }
    
    try {
        $stmt = $pdo->prepare("
            SELECT 
                c.*,
                (SELECT COUNT(*) FROM bookings b WHERE b.contact_id = c.id) AS booking_count
            FROM contacts c
            WHERE c.id = ?
        ");
        $stmt->execute([$id]);
        $client = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$client) {
            jsonResponse(['success' => false, 'message' => 'Client not found'], 404);
        }
        
        jsonResponse([
            'success' => true,
            'client' => $client
        ]);
        
    } catch (PDOException $e) {
        logError('CLIENT', 'Failed to fetch single client', [
            'error' => $e->getMessage(),
            'client_id' => $id
        ]);
        jsonResponse(['success' => false, 'message' => 'Database error'], 500);
    }
}

function handleAddClient()
{
    global $pdo;
    
    try {
        $name = trim($_POST['name'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $address = trim($_POST['address'] ?? '');
        $additional_info = trim($_POST['additionalInfo'] ?? '');
        $language = normalizeWhatsAppLanguage($_POST['language'] ?? 'en');
        
        // Validate
        if (empty($name)) {
            jsonResponse(['success' => false, 'message' => 'Client name is required'], 400);
        }

        // Normalise phone before storing. A number typed with a leading + is international: it
        // keeps its + (digits only after it), so later WhatsApp links treat it as international
        // instead of as a South African number.
        if ($phone !== '') {
            $isInternational = $phone[0] === '+';
            $normalised = formatPhoneNumberForWhatsApp($phone);
            if ($isInternational && $normalised !== '') {
                $phone = '+' . $normalised;
            } else {
                $phone = $normalised !== '' ? $normalised : preg_replace('/\D/', '', $phone);
            }
        }

        // Insert client
        $stmt = $pdo->prepare("
            INSERT INTO contacts (name, phone, email, address, additional_info, language, date_added)
            VALUES (?, ?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([$name, $phone, $email, $address, $additional_info, $language]);
        
        $clientId = $pdo->lastInsertId();
        saveClientAddressCheck($pdo, (int) $clientId, $address);
        
        logInfo('CLIENT', 'Client created', [
            'client_id' => $clientId,
            'name' => $name
        ]);

        // Added as a friend / family member from another client's page: link the two
        $linkTo = intval($_POST['link_to'] ?? 0);
        if ($linkTo > 0 && contactLinksReady($pdo)) {
            try {
                saveContactLink($pdo, $linkTo, (int) $clientId, (string) ($_POST['relationship'] ?? ''));
            } catch (PDOException $e) {
                // The client itself is saved; only the link failed
                logError('CLIENT', 'Failed to link new client', ['error' => $e->getMessage(), 'client_id' => $clientId, 'link_to' => $linkTo]);
            }
        }
        
        jsonResponse([
            'success' => true,
            'message' => 'Client added successfully',
            'contact_id' => $clientId,
            'client' => [
                'id' => $clientId,
                'name' => $name,
                'phone' => $phone,
                'email' => $email,
                'address' => $address
            ]
        ]);
        
    } catch (PDOException $e) {
        logError('CLIENT', 'Failed to create client', [
            'error' => $e->getMessage()
        ]);
        jsonResponse(['success' => false, 'message' => 'Failed to add client'], 500);
    }
}

/**
 * Keeps the Google check result with the address it was made for. The form sends address_place_id (set when a
 * Google suggestion was picked) and address_verified (1 when the address was checked); an address that was typed
 * or changed after a check arrives with both empty, so a changed address never keeps an old check.
 * Does nothing until the address-checking migration has been run.
 */
function saveClientAddressCheck(PDO $pdo, int $clientId, string $address): void
{
    if (!addressColumnsReady($pdo)) {
        return;
    }
    $placeId  = ($address !== '') ? cleanGooglePlaceId($_POST['address_place_id'] ?? '') : null;
    $verified = ($address !== '') && (($_POST['address_verified'] ?? '') === '1' || $placeId !== null);

    try {
        $pdo->prepare("UPDATE contacts SET address_place_id = ?, address_verified_at = " . ($verified ? 'NOW()' : 'NULL') . " WHERE id = ?")
            ->execute([$placeId, $clientId]);
    } catch (PDOException $e) {
        // The client itself is already saved; only the address check could not be stored
        logError('CLIENT', 'Failed to save address check', ['error' => $e->getMessage(), 'client_id' => $clientId]);
    }
}

/**
 * Check a typed address with Google. POST: address. Returns level ok, warn or fail with a message to show beside the field.
 */
function handleCheckAddress()
{
    global $pdo;
    $address = trim($_POST['address'] ?? '');
    $result  = checkAddressWithGoogle($pdo, $address);
    logInfo('CLIENT', 'Address checked', ['level' => $result['level'], 'address' => $address]);
    jsonResponse($result);
}

function handleUpdateClient()
{
    global $pdo;
    
    try {
        $id = intval($_POST['id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $address = trim($_POST['address'] ?? '');
        $additional_info = trim($_POST['additionalInfo'] ?? '');
        $language = normalizeWhatsAppLanguage($_POST['language'] ?? 'en');
        
        if ($id <= 0) {
            jsonResponse(['success' => false, 'message' => 'Invalid client ID'], 400);
        }
        
        if (empty($name)) {
            jsonResponse(['success' => false, 'message' => 'Name is required'], 400);
        }

        // Normalise phone before storing. A number typed with a leading + is international: it
        // keeps its + (digits only after it), so later WhatsApp links treat it as international
        // instead of as a South African number.
        if ($phone !== '') {
            $isInternational = $phone[0] === '+';
            $normalised = formatPhoneNumberForWhatsApp($phone);
            if ($isInternational && $normalised !== '') {
                $phone = '+' . $normalised;
            } else {
                $phone = $normalised !== '' ? $normalised : preg_replace('/\D/', '', $phone);
            }
        }

        // Update client
        $stmt = $pdo->prepare("
            UPDATE contacts 
            SET name = ?, phone = ?, email = ?, address = ?, additional_info = ?, language = ?
            WHERE id = ?
        ");
        $updated = $stmt->execute([$name, $phone, $email, $address, $additional_info, $language, $id]);
        
        if ($updated) {
            saveClientAddressCheck($pdo, $id, $address);
            logInfo('CLIENT', 'Client updated', [
                'client_id' => $id,
                'name' => $name
            ]);
            
            jsonResponse([
                'success' => true,
                'message' => 'Client updated successfully'
            ]);
        } else {
            jsonResponse([
                'success' => false,
                'message' => 'Failed to update client'
            ], 400);
        }
        
    } catch (PDOException $e) {
        logError('CLIENT', 'Failed to update client', [
            'error' => $e->getMessage(),
            'client_id' => $id ?? null
        ]);
        jsonResponse(['success' => false, 'message' => 'Failed to update client'], 500);
    }
}

function handleDeleteClient()
{    global $pdo;
    
    $id = intval($_POST['id'] ?? 0);
    
    if ($id <= 0) {
        jsonResponse(['success' => false, 'message' => 'Invalid client ID'], 400);
    }
    
    try {
        // Check if client has bookings
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE contact_id = ?");
        $stmt->execute([$id]);
        $bookingCount = $stmt->fetchColumn();
        
        if ($bookingCount > 0) {
            jsonResponse([
                'success' => false,
                'message' => "Cannot delete client with {$bookingCount} booking(s). Delete bookings first."
            ], 400);
        }
        
        // Get client name for logging
        $stmt = $pdo->prepare("SELECT name FROM contacts WHERE id = ?");
        $stmt->execute([$id]);
        $clientName = $stmt->fetchColumn();
        
        // Delete client
        $stmt = $pdo->prepare("DELETE FROM contacts WHERE id = ?");
        $stmt->execute([$id]);
        
        if ($stmt->rowCount() > 0) {
            // Its friend / family links go with it
            $pdo->prepare("DELETE FROM contact_links WHERE contact_id_a = ? OR contact_id_b = ?")->execute([$id, $id]);

            logInfo('CLIENT', 'Client deleted', [
                'client_id' => $id,
                'name' => $clientName
            ]);
            
            jsonResponse([
                'success' => true,
                'message' => 'Client deleted successfully'
            ]);
        } else {
            jsonResponse(['success' => false, 'message' => 'Client not found'], 404);
        }
        
    } catch (PDOException $e) {
        logError('CLIENT', 'Failed to delete client', [
            'error' => $e->getMessage(),
            'client_id' => $id
        ]);
        jsonResponse(['success' => false, 'message' => 'Failed to delete client'], 500);
    }
}

/**
 * Mark a client whose GPS pin was deleted or moved, so Check bookings on the Rate Check (modules/Costing/)
 * recalculates the km of their bookings. Kept apart from the pin update, so the pin still saves before
 * migration 20261217_2230 has run.
 */
function markClientLocationChanged(PDO $pdo, int $id): void
{
    try {
        $now = (new DateTime('now', new DateTimeZone(TIME_ZONE)))->format('Y-m-d H:i:s');
        $pdo->prepare("UPDATE contacts SET location_changed_at = ? WHERE id = ?")->execute([$now, $id]);
    } catch (PDOException $e) {
        logWarning('CLIENT', 'Pin change not marked for Check bookings (Database Update 20261217_2230 not run?)', [
            'client_id' => $id, 'error' => $e->getMessage(),
        ]);
    }
}

function handleSavePickupGps()
{
    global $pdo;

    $id  = intval($_POST['id'] ?? 0);
    $lat = isset($_POST['lat']) ? (float) $_POST['lat'] : null;
    $lng = isset($_POST['lng']) ? (float) $_POST['lng'] : null;

    if ($id <= 0) {
        jsonResponse(['success' => false, 'message' => 'Invalid client ID.'], 400);
    }

    if ($lat === null || $lng === null || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
        jsonResponse(['success' => false, 'message' => 'Invalid GPS coordinates.'], 400);
    }

    try {
        $stmt = $pdo->prepare("UPDATE contacts SET pickup_lat = ?, pickup_lng = ? WHERE id = ?");
        $stmt->execute([$lat, $lng, $id]);
        markClientLocationChanged($pdo, $id);

        logInfo('CLIENT', 'Pickup GPS saved', [
            'client_id' => $id,
            'lat' => $lat,
            'lng' => $lng,
        ]);

        jsonResponse(['success' => true, 'message' => 'GPS location saved.']);

    } catch (PDOException $e) {
        logError('CLIENT', 'Failed to save pickup GPS', [
            'error'     => $e->getMessage(),
            'client_id' => $id,
        ]);
        jsonResponse(['success' => false, 'message' => 'Failed to save GPS location.'], 500);
    }
}

function handleClearPickupGps()
{
    global $pdo;

    $id = intval($_POST['id'] ?? 0);

    if ($id <= 0) {
        jsonResponse(['success' => false, 'message' => 'Invalid client ID.'], 400);
    }

    try {
        $stmt = $pdo->prepare("UPDATE contacts SET pickup_lat = NULL, pickup_lng = NULL WHERE id = ?");
        $stmt->execute([$id]);
        markClientLocationChanged($pdo, $id);

        logInfo('CLIENT', 'Pickup GPS cleared', ['client_id' => $id]);

        jsonResponse(['success' => true, 'message' => 'GPS location cleared.']);

    } catch (PDOException $e) {
        logError('CLIENT', 'Failed to clear pickup GPS', [
            'error'     => $e->getMessage(),
            'client_id' => $id,
        ]);
        jsonResponse(['success' => false, 'message' => 'Failed to clear GPS location.'], 500);
    }
}

function handleToggleArchive()
{
    global $pdo;

    $id = intval($_POST['id'] ?? 0);

    if ($id <= 0) {
        jsonResponse(['success' => false, 'message' => 'Invalid client ID.'], 400);
    }

    try {
        $stmt = $pdo->prepare("SELECT name, is_archived FROM contacts WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $client = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$client) {
            jsonResponse(['success' => false, 'message' => 'Client not found.'], 404);
        }

        $newState = $client['is_archived'] ? 0 : 1;

        $upd = $pdo->prepare("UPDATE contacts SET is_archived = ? WHERE id = ?");
        $upd->execute([$newState, $id]);

        $deletedBookings = 0;
        if ($newState === 1) {
            // Archiving: an archived client shouldn't have upcoming trips on the
            // books. Same "upcoming" definition used by the Bookings list
            // (today or later, not already completed) — past bookings are left
            // alone since they're historical record.
            $today = (new DateTime('now', new DateTimeZone(TIME_ZONE)))->format('Y-m-d');
            $stmt = $pdo->prepare("
                SELECT id, google_calendar_event_id
                FROM bookings
                WHERE contact_id = ? AND trip_date >= ? AND status != 'completed'
            ");
            $stmt->execute([$id, $today]);
            $futureBookings = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (!empty($futureBookings)) {
                foreach ($futureBookings as $fb) {
                    if (!empty($fb['google_calendar_event_id'])) {
                        deleteBookingFromGoogleCalendar($fb['google_calendar_event_id']);
                    }
                }
                $ids = array_column($futureBookings, 'id');
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $del = $pdo->prepare("DELETE FROM bookings WHERE id IN ($placeholders)");
                $del->execute($ids);
                $deletedBookings = count($ids);

                logWarning('CLIENT', 'Deleted future booking(s) on client archive', [
                    'client_id'  => $id,
                    'name'       => $client['name'],
                    'booking_ids' => $ids,
                ]);
            }
        }

        logInfo('CLIENT', $newState ? 'Client archived' : 'Client unarchived', [
            'client_id' => $id,
            'name'      => $client['name'],
        ]);

        $message = $newState ? 'Client archived.' : 'Client unarchived.';
        if ($deletedBookings > 0) {
            $message .= " {$deletedBookings} future booking(s) were removed.";
        }

        jsonResponse([
            'success'          => true,
            'message'          => $message,
            'is_archived'      => $newState,
            'deleted_bookings' => $deletedBookings,
        ]);

    } catch (PDOException $e) {
        logError('CLIENT', 'Failed to toggle archive state', [
            'error'     => $e->getMessage(),
            'client_id' => $id,
        ]);
        jsonResponse(['success' => false, 'message' => 'Failed to update client.'], 500);
    }
}

function handleUpdateWaStatus()
{
    global $pdo;

    $id     = intval($_POST['id'] ?? 0);
    $status = trim($_POST['status'] ?? '');

    $allowed = ['sent', 'positive'];

    if ($id <= 0) {
        jsonResponse(['success' => false, 'message' => 'Invalid client ID.'], 400);
    }

    if (!in_array($status, $allowed, true)) {
        jsonResponse(['success' => false, 'message' => 'Invalid WA status value.'], 400);
    }

    try {
        if ($status === 'sent') {
            $stmt = $pdo->prepare("UPDATE contacts SET wa_status = ?, wa_sent_date = CURDATE() WHERE id = ?");
            $stmt->execute([$status, $id]);
        } else {
            $stmt = $pdo->prepare("UPDATE contacts SET wa_status = ? WHERE id = ?");
            $stmt->execute([$status, $id]);
        }

        logInfo('CLIENT', 'WA status updated', [
            'client_id' => $id,
            'wa_status'  => $status,
        ]);

        $waSentDate = null;
        if ($status === 'sent') {
            $waSentDate = date('Y-m-d');
        }

        jsonResponse(['success' => true, 'message' => 'WA status updated.', 'wa_status' => $status, 'wa_sent_date' => $waSentDate]);

    } catch (PDOException $e) {
        logError('CLIENT', 'Failed to update WA status', [
            'error'     => $e->getMessage(),
            'client_id' => $id,
        ]);
        jsonResponse(['success' => false, 'message' => 'Failed to update WA status.'], 500);
    }
}

/**
 * Builds the combined WhatsApp message for several bookings of one client (ticked on the
 * client's bookings page), logs it once per booking and returns the wa.me link to open.
 * POST: contact_id, booking_ids[] (2 or more, all belonging to that client).
 * With preview=1 only the text is returned: nothing is logged (the preview popup shown before sending).
 */
function handleGroupMessage()
{
    global $pdo;

    $preview = !empty($_POST['preview']);

    $contactId = intval($_POST['contact_id'] ?? 0);
    $bookingIds = array_values(array_unique(array_filter(
        array_map('intval', (array) ($_POST['booking_ids'] ?? [])),
        fn($id) => $id > 0
    )));

    if ($contactId <= 0) {
        jsonResponse(['success' => false, 'message' => 'Invalid client ID.'], 400);
    }
    if (count($bookingIds) < 2) {
        jsonResponse(['success' => false, 'message' => 'Tick at least two bookings.'], 400);
    }
    if (count($bookingIds) > 50) {
        jsonResponse(['success' => false, 'message' => 'Too many bookings ticked (max 50).'], 400);
    }

    $stmt = $pdo->prepare("SELECT * FROM contacts WHERE id = ?");
    $stmt->execute([$contactId]);
    $client = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$client) {
        jsonResponse(['success' => false, 'message' => 'Client not found.'], 404);
    }

    // No validity check on the number: any number saved on the client is used. The standard
    // formatter is tried first; when it does not accept the number (e.g. an international number
    // saved without "+"), the digits as saved are used, without a leading 00 international prefix.
    $rawPhone = trim((string) ($client['phone'] ?? ''));
    if ($rawPhone === '') {
        jsonResponse(['success' => false, 'message' => 'This client has no phone number.'], 400);
    }
    $waPhone = formatPhoneNumberForWhatsApp($rawPhone);
    if ($waPhone === '') {
        $waPhone = preg_replace('/^00/', '', preg_replace('/\D/', '', $rawPhone));
    }
    if ($waPhone === '') {
        jsonResponse(['success' => false, 'message' => 'This client has no phone number.'], 400);
    }

    if (getWhatsAppTemplate($pdo, 'booking_group') === null) {
        jsonResponse(['success' => false, 'message' => 'The combined message is not set up yet. Run the pending updates under Services → Database Updates.'], 400);
    }

    $placeholders = implode(',', array_fill(0, count($bookingIds), '?'));
    // Driver name / phone are joined in for the {driver_name} / {driver_phone} placeholders
    $stmt = $pdo->prepare("
        SELECT b.*, d.name AS driver_name, d.phone AS driver_phone
        FROM bookings b
        LEFT JOIN drivers d ON b.driver_id = d.id
        WHERE b.contact_id = ? AND b.id IN ($placeholders)
    ");
    $stmt->execute(array_merge([$contactId], $bookingIds));
    $bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (count($bookings) !== count($bookingIds)) {
        jsonResponse(['success' => false, 'message' => 'Some ticked bookings could not be found for this client. Reload the page and try again.'], 404);
    }

    // Same pickup / destination resolution as the bookings page
    foreach ($bookings as &$b) {
        $b['pickup_location'] = $b['was_swapped'] ? $b['original_destination'] : $b['original_pickup'];
        $b['destination'] = $b['was_swapped'] ? $b['original_pickup'] : $b['original_destination'];
    }
    unset($b);

    $text = getWhatsAppGroupMessage($pdo, $client, $bookings);
    if ($text === '') {
        jsonResponse(['success' => false, 'message' => 'Could not build the message.'], 500);
    }
    if ($preview) {
        jsonResponse(['success' => true, 'text' => $text, 'url' => 'https://wa.me/' . $waPhone]);
    }

    // One log entry per ticked booking, same text, so each booking's history shows it.
    try {
        $logStmt = $pdo->prepare("
            INSERT INTO whatsapp_log (booking_id, contact_id, message_type, message_content, sent_by)
            VALUES (?, ?, 'booking_group', ?, 'user')
        ");
        foreach ($bookingIds as $bookingId) {
            $logStmt->execute([$bookingId, $contactId, $text]);
        }
    } catch (PDOException $e) {
        logError('CLIENT_API', 'Failed to log combined WhatsApp message', [
            'error' => $e->getMessage(),
            'contact_id' => $contactId
        ]);
    }

    logInfo('CLIENT_API', 'Combined WhatsApp message built', [
        'contact_id' => $contactId,
        'booking_ids' => $bookingIds
    ]);

    jsonResponse([
        'success' => true,
        'text' => $text,
        'url' => 'https://wa.me/' . $waPhone . '?text=' . rawurlencode($text),
    ]);
}

/**
 * Gives several bookings of one client (ticked on the client's bookings page) the same driver,
 * replacing any driver they had, then builds the combined message to that driver, logs it once
 * per booking and returns the wa.me link to open.
 * The booking fee is worked out per booking from its cost and the chosen percentage, the same as
 * assigning a driver on one booking. Each booking's driver notes are kept. A same-day round trip
 * is given to the driver for the whole trip.
 * Refused, with nothing changed, when the ticked bookings do not all have the same payment method.
 * POST: contact_id, booking_ids[] (1 or more, all belonging to that client), driver_id, booking_fee_pct.
 * With preview=1 the message is built as it would be after assigning, but no booking is changed
 * and nothing is logged (the preview popup shown before sending).
 */
function handleAssignDriverGroup()
{
    global $pdo;

    $preview = !empty($_POST['preview']);

    $contactId = intval($_POST['contact_id'] ?? 0);
    $driverId = intval($_POST['driver_id'] ?? 0);
    $bookingIds = array_values(array_unique(array_filter(
        array_map('intval', (array) ($_POST['booking_ids'] ?? [])),
        fn($id) => $id > 0
    )));

    if ($contactId <= 0) {
        jsonResponse(['success' => false, 'message' => 'Invalid client ID.'], 400);
    }
    if (!$bookingIds) {
        jsonResponse(['success' => false, 'message' => 'Tick at least one booking.'], 400);
    }
    if (count($bookingIds) > 50) {
        jsonResponse(['success' => false, 'message' => 'Too many bookings ticked (max 50).'], 400);
    }
    if ($driverId <= 0) {
        jsonResponse(['success' => false, 'message' => 'Choose a driver.'], 400);
    }

    $stmt = $pdo->prepare("SELECT * FROM contacts WHERE id = ?");
    $stmt->execute([$contactId]);
    $client = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$client) {
        jsonResponse(['success' => false, 'message' => 'Client not found.'], 404);
    }

    $stmt = $pdo->prepare("SELECT id, name, phone FROM drivers WHERE id = ? AND active = 1");
    $stmt->execute([$driverId]);
    $driver = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$driver) {
        jsonResponse(['success' => false, 'message' => 'Driver not found.'], 404);
    }
    $driverWaPhone = formatPhoneNumberForWhatsApp((string) ($driver['phone'] ?? ''));
    if ($driverWaPhone === '') {
        jsonResponse(['success' => false, 'message' => $driver['name'] . ' has no valid WhatsApp number. Fix it under Drivers first.'], 400);
    }

    if (getWhatsAppTemplate($pdo, 'driver_group') === null) {
        jsonResponse(['success' => false, 'message' => 'The driver message is not set up yet. Run the pending updates under Services → Database Updates.'], 400);
    }

    $placeholders = implode(',', array_fill(0, count($bookingIds), '?'));
    $stmt = $pdo->prepare("SELECT * FROM bookings WHERE contact_id = ? AND id IN ($placeholders)");
    $stmt->execute(array_merge([$contactId], $bookingIds));
    $bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (count($bookings) !== count($bookingIds)) {
        jsonResponse(['success' => false, 'message' => 'Some ticked bookings could not be found for this client. Reload the page and try again.'], 404);
    }

    $methods = array_unique(array_map(fn($b) => normalizePaymentMethod($b['payment_method'] ?? ''), $bookings));
    if (count($methods) > 1) {
        jsonResponse(['success' => false, 'message' => "The ticked bookings don't all have the same payment method. Fix the odd one before sending."], 400);
    }

    $pct = parseBookingFeePct($_POST['booking_fee_pct'] ?? null, getDefaultBookingFeePct($pdo));

    // The rows as they will be with the new driver, for the message
    $feeFields = [];
    foreach ($bookings as &$b) {
        $fee = resolveBookingFeeFields($driverId, (float) $b['cost'], $pct);
        $feeFields[(int) $b['id']] = $fee;
        $b['driver_id'] = $driverId;
        $b['driver_name'] = $driver['name'];
        $b['driver_phone'] = $driver['phone'];
        $b['booking_fee'] = $fee['fee'];
        $b['booking_fee_pct'] = $fee['pct'];
        $b['no_booking_fee'] = $fee['no_booking_fee'];
        $b['driver_leg'] = 'whole';
        $b['pickup_location'] = $b['was_swapped'] ? $b['original_destination'] : $b['original_pickup'];
        $b['destination'] = $b['was_swapped'] ? $b['original_pickup'] : $b['original_destination'];
    }
    unset($b);

    $text = createDriverGroupMessage($pdo, $client, $bookings);
    if ($text === '') {
        jsonResponse(['success' => false, 'message' => 'Could not build the message. No driver was changed.'], 500);
    }
    if ($preview) {
        jsonResponse(['success' => true, 'text' => $text, 'url' => 'https://wa.me/' . $driverWaPhone]);
    }

    try {
        $pdo->beginTransaction();
        $update = $pdo->prepare(
            "UPDATE bookings SET driver_id = ?, booking_fee = ?, booking_fee_pct = ?, no_booking_fee = ?, driver_leg = 'whole', updated_at = NOW() WHERE id = ?"
        );
        foreach ($feeFields as $bookingId => $fee) {
            $update->execute([$driverId, $fee['fee'], $fee['pct'], $fee['no_booking_fee'], $bookingId]);
        }
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        logError('CLIENT_API', 'Failed to assign driver to several bookings', [
            'error' => $e->getMessage(),
            'contact_id' => $contactId,
            'booking_ids' => $bookingIds,
        ]);
        jsonResponse(['success' => false, 'message' => 'Database error occurred. No driver was changed.'], 500);
    }

    logInfo('CLIENT_API', 'Driver assigned to several bookings', [
        'contact_id' => $contactId,
        'driver_id' => $driverId,
        'booking_ids' => $bookingIds,
        'fee_pct' => $pct,
    ]);

    // Same as assigning on one booking: the calendar event shows the driver straight away
    // A calendar problem is logged but never stops the message: the drivers are already saved.
    foreach ($bookingIds as $bookingId) {
        try {
            syncBookingCalendarEvent($pdo, $bookingId);
        } catch (Throwable $e) {
            logError('CLIENT_API', 'Calendar update failed after assigning a driver', [
                'error' => $e->getMessage(),
                'booking_id' => $bookingId,
            ]);
        }
    }

    try {
        $logStmt = $pdo->prepare("
            INSERT INTO whatsapp_log (booking_id, contact_id, message_type, message_content, sent_by)
            VALUES (?, ?, 'driver_group', ?, 'user')
        ");
        foreach ($bookingIds as $bookingId) {
            $logStmt->execute([$bookingId, $contactId, $text]);
        }
    } catch (PDOException $e) {
        logError('CLIENT_API', 'Failed to log combined driver WhatsApp message', [
            'error' => $e->getMessage(),
            'contact_id' => $contactId
        ]);
    }

    jsonResponse([
        'success' => true,
        'text' => $text,
        'url' => 'https://wa.me/' . $driverWaPhone . '?text=' . rawurlencode($text),
    ]);
}

// ========== FRIEND / FAMILY LINKS ==========

/**
 * Links two clients, or updates the relationship when they are already linked.
 * $fromId is the client whose page the link is made from; $relationship is what $otherId is to $fromId.
 * Pairs are stored smallest id first, as the Duplicates page does.
 */
function saveContactLink(PDO $pdo, int $fromId, int $otherId, string $relationship): void
{
    $relationship = mb_substr(trim($relationship), 0, 50);
    if ($relationship === '') {
        $relationship = 'Household';
    }
    [$a, $b] = $fromId < $otherId ? [$fromId, $otherId] : [$otherId, $fromId];

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM contact_links WHERE contact_id_a = ? AND contact_id_b = ?");
    $stmt->execute([$a, $b]);
    if ((int) $stmt->fetchColumn() > 0) {
        $pdo->prepare("UPDATE contact_links SET link_type = ?, linked_from_id = ? WHERE contact_id_a = ? AND contact_id_b = ?")
            ->execute([$relationship, $fromId, $a, $b]);
    } else {
        $pdo->prepare("INSERT INTO contact_links (contact_id_a, contact_id_b, link_type, linked_from_id) VALUES (?, ?, ?, ?)")
            ->execute([$a, $b, $relationship, $fromId]);
    }
    logInfo('CLIENT', 'Clients linked', ['from_id' => $fromId, 'other_id' => $otherId, 'relationship' => $relationship]);
}

/** POST: client_id (the page's client), other_id, relationship. */
function handleLinkClient()
{
    global $pdo;
    $clientId = intval($_POST['client_id'] ?? 0);
    $otherId  = intval($_POST['other_id'] ?? 0);
    if ($clientId <= 0 || $otherId <= 0 || $clientId === $otherId) {
        jsonResponse(['success' => false, 'message' => 'Pick another client to link'], 400);
    }
    if (!contactLinksReady($pdo)) {
        jsonResponse(['success' => false, 'message' => 'Run Services → Database Updates first'], 400);
    }
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM contacts WHERE id IN (?, ?)");
        $stmt->execute([$clientId, $otherId]);
        if ((int) $stmt->fetchColumn() !== 2) {
            jsonResponse(['success' => false, 'message' => 'Client not found'], 404);
        }
        saveContactLink($pdo, $clientId, $otherId, (string) ($_POST['relationship'] ?? ''));
        jsonResponse(['success' => true, 'message' => 'Linked']);
    } catch (PDOException $e) {
        logError('CLIENT', 'Failed to link clients', ['error' => $e->getMessage(), 'client_id' => $clientId, 'other_id' => $otherId]);
        jsonResponse(['success' => false, 'message' => 'Failed to link'], 500);
    }
}

/** POST: client_id, other_id. Removes the link between the two, whichever way round it was made. */
function handleUnlinkClient()
{
    global $pdo;
    $clientId = intval($_POST['client_id'] ?? 0);
    $otherId  = intval($_POST['other_id'] ?? 0);
    if ($clientId <= 0 || $otherId <= 0) {
        jsonResponse(['success' => false, 'message' => 'Invalid client'], 400);
    }
    try {
        $pdo->prepare("
            DELETE FROM contact_links
            WHERE (contact_id_a = ? AND contact_id_b = ?) OR (contact_id_a = ? AND contact_id_b = ?)
        ")->execute([$clientId, $otherId, $otherId, $clientId]);
        logInfo('CLIENT', 'Clients unlinked', ['client_id' => $clientId, 'other_id' => $otherId]);
        jsonResponse(['success' => true, 'message' => 'Unlinked']);
    } catch (PDOException $e) {
        logError('CLIENT', 'Failed to unlink clients', ['error' => $e->getMessage(), 'client_id' => $clientId, 'other_id' => $otherId]);
        jsonResponse(['success' => false, 'message' => 'Failed to unlink'], 500);
    }
}

/** GET: client_id, q. Up to 10 clients matching name or phone, leaving out the client itself and anyone already linked. */
function handleLinkSearch()
{
    global $pdo;
    $clientId = intval($_GET['client_id'] ?? 0);
    $q = trim($_GET['q'] ?? '');
    if (mb_strlen($q) < 2) {
        jsonResponse(['success' => true, 'clients' => []]);
    }
    // Phones are stored as 27..., so a typed leading 0 is dropped before matching
    $digits = ltrim(preg_replace('/\D/', '', $q), '0');
    try {
        $stmt = $pdo->prepare("
            SELECT c.id, c.name, c.phone, c.address
            FROM contacts c
            WHERE c.id <> ?
              AND (c.name LIKE ? OR (? <> '' AND c.phone LIKE ?))
              AND NOT EXISTS (
                  SELECT 1 FROM contact_links cl
                  WHERE (cl.contact_id_a = ? AND cl.contact_id_b = c.id) OR (cl.contact_id_b = ? AND cl.contact_id_a = c.id)
              )
            ORDER BY c.name ASC
            LIMIT 10
        ");
        $stmt->execute([$clientId, '%' . $q . '%', $digits, '%' . $digits . '%', $clientId, $clientId]);
        jsonResponse(['success' => true, 'clients' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    } catch (PDOException $e) {
        logError('CLIENT', 'Link search failed', ['error' => $e->getMessage()]);
        jsonResponse(['success' => false, 'message' => 'Search failed'], 500);
    }
}
