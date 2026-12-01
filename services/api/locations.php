<?php
// services/api/locations.php
// Location Services API: saved destinations (add, rename, delete, merge, Google check),
// client address checks, and the live leg check of the Trip Distance Calculator.
// Used by services/destinations.php, services/client_addresses.php and modules/DistanceCalculator.
// Needs migrations 20261030_1600_address_checking_columns.sql and 20261129_1930_destination_google_address.sql.
header('Content-Type: application/json');
require_once __DIR__ . '/../../config.php';
require_once ROOT_DIR . '/includes/auth_api.php';
require_once ROOT_DIR . '/includes/helpers.php';

$response = ['success' => false, 'message' => 'Invalid action.'];

$action = $_GET['action'] ?? '';

/**
 * A Google point sent by the browser, or [null, null] when missing or out of range.
 */
function postedPoint(): array
{
    $lat = (isset($_POST['lat']) && is_numeric($_POST['lat'])) ? (float) $_POST['lat'] : null;
    $lng = (isset($_POST['lng']) && is_numeric($_POST['lng'])) ? (float) $_POST['lng'] : null;
    if ($lat === null || $lng === null || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
        return [null, null];
    }
    return [$lat, $lng];
}

/**
 * The address Google gave for a picked suggestion, as sent by the browser (trimmed to fit the column).
 */
function postedGoogleAddress(): ?string
{
    $address = trim((string) ($_POST['google_address'] ?? ''));
    return $address === '' ? null : mb_substr($address, 0, 255);
}

/**
 * The saved destination row with this exact name, or null.
 */
function findDestination(PDO $pdo, string $name): ?array
{
    $stmt = $pdo->prepare("SELECT * FROM destinations WHERE name = ? LIMIT 1");
    $stmt->execute([$name]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Point every booking still to come, and every prebooking, from one destination name to another.
 * Bookings from past days keep the name they were made with. Returns how many references changed.
 */
function moveDestinationReferences(PDO $pdo, string $from, string $to): int
{
    $changed = 0;
    $refs = [
        "UPDATE bookings SET original_pickup = ? WHERE original_pickup = ? AND trip_date >= CURDATE()",
        "UPDATE bookings SET original_destination = ? WHERE original_destination = ? AND trip_date >= CURDATE()",
        "UPDATE prebookings SET original_pickup = ? WHERE original_pickup = ?",
        "UPDATE prebookings SET original_destination = ? WHERE original_destination = ?",
    ];
    foreach ($refs as $sql) {
        $u = $pdo->prepare($sql);
        $u->execute([$to, $from]);
        $changed += $u->rowCount();
    }
    return $changed;
}

try {
    if ($action === 'add_destination' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        // New saved destination. With a Google place picked (place_id, lat, lng) it is saved as checked straight away.
        $name = trim(preg_replace('/\s+/', ' ', $_POST['name'] ?? ''));
        if ($name === '') {
            throw new Exception('Enter the destination name.');
        }
        if (mb_strlen($name) > 255) {
            throw new Exception('That name is too long.');
        }
        if (findDestination($pdo, $name)) {
            throw new Exception('"' . $name . '" is already in the list.');
        }

        $placeId = cleanGooglePlaceId($_POST['place_id'] ?? '');
        [$lat, $lng] = $placeId !== null ? postedPoint() : [null, null];
        $googleAddress = $placeId !== null ? postedGoogleAddress() : null;

        $pdo->prepare("INSERT INTO destinations (name, place_id, latitude, longitude, google_address, verified_at) VALUES (?, ?, ?, ?, ?, " . ($placeId !== null ? 'NOW()' : 'NULL') . ")")
            ->execute([$name, $placeId, $lat, $lng, $googleAddress]);

        $response = ['success' => true, 'message' => '✅ Added "' . $name . '".', 'destination' => findDestination($pdo, $name)];
        logInfo('LOCATIONS', 'Destination added', ['name' => $name, 'place_id' => $placeId]);

    } elseif ($action === 'rename_destination' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        // Rename keeps the saved Google place; bookings still to come and prebookings follow the new name
        $old = trim($_POST['old_name'] ?? '');
        $new = trim(preg_replace('/\s+/', ' ', $_POST['new_name'] ?? ''));
        if ($old === '' || $new === '') {
            throw new Exception('Enter the new name.');
        }
        if (mb_strlen($new) > 255) {
            throw new Exception('That name is too long.');
        }
        $row = findDestination($pdo, $old);
        if (!$row) {
            throw new Exception('That destination is no longer in the list. Reload the page.');
        }
        if ($new === $old) {
            throw new Exception('The name has not changed.');
        }
        $clash = findDestination($pdo, $new);
        if ($clash && (int) $clash['id'] !== (int) $row['id']) {
            throw new Exception('"' . $new . '" is already in the list. Use Merge if they are the same place.');
        }

        $pdo->beginTransaction();
        $pdo->prepare("UPDATE destinations SET name = ? WHERE id = ?")->execute([$new, $row['id']]);
        $changed = moveDestinationReferences($pdo, $old, $new);
        $pdo->commit();

        $response = [
            'success' => true,
            'message' => '✅ Renamed to "' . $new . '"' . ($changed > 0 ? ', ' . $changed . ' booking/prebooking reference(s) updated.' : '.'),
        ];
        logInfo('LOCATIONS', 'Destination renamed', ['old' => $old, 'new' => $new, 'references' => $changed]);

    } elseif ($action === 'delete_destination' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        // Refused while a booking still to come or a prebooking uses the name; past bookings keep their text
        $name = trim($_POST['name'] ?? '');
        if ($name === '' || !findDestination($pdo, $name)) {
            throw new Exception('That destination is no longer in the list. Reload the page.');
        }

        $stmt = $pdo->prepare("
            SELECT id, trip_date FROM bookings
            WHERE (original_pickup = ? OR original_destination = ?) AND trip_date >= CURDATE()
            ORDER BY trip_date ASC LIMIT 10
        ");
        $stmt->execute([$name, $name]);
        $bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM prebookings WHERE original_pickup = ? OR original_destination = ?");
        $stmt->execute([$name, $name]);
        $prebookings = (int) $stmt->fetchColumn();

        if (!empty($bookings) || $prebookings > 0) {
            $parts = [];
            if (!empty($bookings)) {
                $parts[] = 'booking' . (count($bookings) === 1 ? '' : 's') . ' ' . implode(', ', array_map(
                    fn($b) => '#' . $b['id'] . ' (' . date('d M Y', strtotime($b['trip_date'])) . ')',
                    $bookings
                )) . (count($bookings) === 10 ? ' and possibly more' : '');
            }
            if ($prebookings > 0) {
                $parts[] = $prebookings . ' prebooking' . ($prebookings === 1 ? '' : 's');
            }
            throw new Exception('"' . $name . '" is still used by ' . implode(' and ', $parts) . '. Change those first, or rename or merge this destination instead.');
        }

        $pdo->prepare("DELETE FROM destinations WHERE name = ?")->execute([$name]);
        $response = ['success' => true, 'message' => '✅ Deleted "' . $name . '".'];
        logInfo('LOCATIONS', 'Destination deleted', ['name' => $name]);

    } elseif ($action === 'merge_destinations' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        // Keep one saved destination and fold its duplicates into it
        $keep   = trim($_POST['keep'] ?? '');
        $remove = array_values(array_unique(array_filter(
            array_map('trim', (array) ($_POST['remove'] ?? [])),
            fn($v) => $v !== '' && $v !== $keep
        )));
        if ($keep === '' || empty($remove)) {
            throw new Exception('Choose the destination to keep and at least one duplicate to remove.');
        }
        $keepRow = findDestination($pdo, $keep);
        if (!$keepRow) {
            throw new Exception('The destination to keep was not found.');
        }
        foreach ($remove as $name) {
            if (normalizeDestinationName($name) !== normalizeDestinationName($keep)) {
                throw new Exception('"' . $name . '" is not a duplicate of "' . $keep . '".');
            }
        }

        $pdo->beginTransaction();
        $changed = 0;
        foreach ($remove as $name) {
            $changed += moveDestinationReferences($pdo, $name, $keep);

            // A checked duplicate passes its checked location on to the kept one if that is not checked yet
            $dup = findDestination($pdo, $name);
            if ($dup && empty($keepRow['verified_at']) && !empty($dup['verified_at'])) {
                $pdo->prepare("UPDATE destinations SET place_id = ?, latitude = ?, longitude = ?, google_address = ?, verified_at = ? WHERE id = ?")
                    ->execute([$dup['place_id'], $dup['latitude'], $dup['longitude'], $dup['google_address'], $dup['verified_at'], $keepRow['id']]);
                $keepRow['verified_at'] = $dup['verified_at'];
            }
            $pdo->prepare("DELETE FROM destinations WHERE name = ?")->execute([$name]);
        }
        $pdo->commit();

        $response = [
            'success' => true,
            'message' => '✅ Merged into "' . $keep . '". Removed ' . count($remove) . ' duplicate(s), updated ' . $changed . ' booking/prebooking reference(s).',
        ];
        logInfo('LOCATIONS', 'Destinations merged', ['keep' => $keep, 'removed' => $remove, 'references' => $changed]);

    } elseif ($action === 'check_destination' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        // A destination with an exact place saved: look up that place's own address, because distances use the place.
        // Any other destination: ask Google about the name exactly as saved, because distances use the name.
        // Either way, when Google answers, the destination is recorded as checked with the address Google gave.
        $name = trim($_POST['name'] ?? '');
        $row = $name === '' ? null : findDestination($pdo, $name);
        if (!$row) {
            throw new Exception('That destination is no longer in the list. Reload the page.');
        }

        $hasPoint = $row['latitude'] !== null && $row['longitude'] !== null && $row['latitude'] !== '' && $row['longitude'] !== '';
        if (!empty($row['place_id']) || $hasPoint) {
            $query = !empty($row['place_id'])
                ? 'place_id:' . $row['place_id']
                : ((float) $row['latitude']) . ',' . ((float) $row['longitude']);
            $res = requestDistanceMatrix($query, $query, 10);
            if ($res['origin_found'] && $res['from_address'] !== '' && $res['status'] !== 'not_found') {
                $found = mb_substr($res['from_address'], 0, 255);
                $response = ['success' => true, 'level' => 'ok', 'matched' => $found, 'message' => "Exact place saved: {$found}."];
            } elseif ($res['status'] === 'not_found' || !$res['origin_found']) {
                $response = ['success' => true, 'level' => 'fail', 'matched' => '',
                    'message' => 'Google no longer knows the saved place. Search Google and pick it again.'];
            } else {
                $response = ['success' => true, 'level' => 'warn', 'matched' => '',
                    'message' => 'The check could not be completed (Google did not answer). Please try again.'];
            }
        } else {
            $response = checkAddressWithGoogle($pdo, $name);
        }

        if ($response['level'] === 'ok') {
            $found = mb_substr((string) $response['matched'], 0, 255);
            $pdo->prepare("UPDATE destinations SET verified_at = NOW(), google_address = ? WHERE id = ?")->execute([$found, $row['id']]);
            $response['google_address'] = $found;
            logInfo('LOCATIONS', 'Destination checked', ['name' => $name, 'google_address' => $found]);
        }

    } elseif ($action === 'save_destination_location' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        // A Google suggestion was picked for a saved destination: store that exact place. The name stays as it is.
        $name = trim($_POST['name'] ?? '');
        $placeId = cleanGooglePlaceId($_POST['place_id'] ?? '');
        if ($name === '' || !findDestination($pdo, $name)) {
            throw new Exception('That destination is no longer in the list. Reload the page.');
        }
        if ($placeId === null) {
            throw new Exception('No Google place was picked.');
        }
        [$lat, $lng] = postedPoint();
        $pdo->prepare("UPDATE destinations SET place_id = ?, latitude = ?, longitude = ?, google_address = ?, verified_at = NOW() WHERE name = ?")
            ->execute([$placeId, $lat, $lng, postedGoogleAddress(), $name]);

        $response = ['success' => true, 'message' => '✅ Saved.'];
        logInfo('LOCATIONS', 'Destination place saved', ['name' => $name, 'place_id' => $placeId]);

    } elseif ($action === 'check_client' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        // Ask Google about a client's address as saved; when found, record it as checked (any saved place is kept)
        $id = intval($_POST['id'] ?? 0);
        $stmt = $pdo->prepare("SELECT address FROM contacts WHERE id = ?");
        $stmt->execute([$id]);
        $address = $stmt->fetchColumn();
        if ($address === false) {
            throw new Exception('That client was not found. Reload the page.');
        }
        if (trim((string) $address) === '') {
            throw new Exception('This client has no address. Use Edit to add one.');
        }
        $response = checkAddressWithGoogle($pdo, (string) $address);
        if ($response['level'] === 'ok') {
            $pdo->prepare("UPDATE contacts SET address_verified_at = NOW() WHERE id = ?")->execute([$id]);
            logInfo('LOCATIONS', 'Client address checked', ['client_id' => $id]);
        }

    } elseif ($action === 'save_client_location' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        // A Google suggestion was picked for a client's address: store that exact place. The address text stays as typed.
        $id = intval($_POST['id'] ?? 0);
        $placeId = cleanGooglePlaceId($_POST['place_id'] ?? '');
        if ($placeId === null) {
            throw new Exception('No Google place was picked.');
        }
        $stmt = $pdo->prepare("UPDATE contacts SET address_place_id = ?, address_verified_at = NOW() WHERE id = ? AND TRIM(COALESCE(address, '')) <> ''");
        $stmt->execute([$placeId, $id]);
        if ($stmt->rowCount() === 0) {
            throw new Exception('Could not save: the client was not found or has no address.');
        }
        $response = ['success' => true, 'message' => '✅ Saved.'];
        logInfo('LOCATIONS', 'Client address place saved', ['client_id' => $id, 'place_id' => $placeId]);

    } elseif ($action === 'check_leg') {
        // Trip Distance Calculator: one leg, checked as soon as both ends are entered. Same rules as booking
        // distances: a Google place picked from the suggestions is used exactly, a saved destination name uses
        // its saved location, anything else is used as typed. GET: from, to, from_place_id, to_place_id
        $from = trim($_GET['from'] ?? '');
        $to   = trim($_GET['to'] ?? '');
        if ($from === '' || $to === '') {
            $response = ['success' => true, 'level' => 'info', 'message' => '', 'km' => null, 'minutes' => null];
        } else {
            $result = calculateResolvedLegDistance(
                $pdo, null, $from, $to,
                cleanGooglePlaceId($_GET['from_place_id'] ?? ''),
                cleanGooglePlaceId($_GET['to_place_id'] ?? '')
            );
            $text = distanceCheckMessage($result, $from, $to, getDistanceWarningKm($pdo), 'from the previous address');
            if ($text['level'] === 'ok' && $result['minutes'] !== null) {
                $text['message'] .= ' · ~' . (int) $result['minutes'] . ' min';
            }
            $response = [
                'success' => true,
                'level'   => $text['level'],
                'message' => $text['message'],
                'km'      => $result['km'],
                'minutes' => $result['minutes'],
            ];
        }

    } else {
        $response['message'] = 'Unsupported action or method';
    }

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    logError('LOCATIONS', 'Location operation failed', [
        'error'  => $e->getMessage(),
        'action' => $action
    ]);
    $response = ['success' => false, 'message' => $e->getMessage()];
}

echo json_encode($response, JSON_UNESCAPED_UNICODE);
