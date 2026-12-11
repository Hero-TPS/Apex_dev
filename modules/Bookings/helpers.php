<?php
// modules/Bookings/helpers.php
/**
 * Booking helper functions
 * Assumes: 
 * - $pdo is available via dependency injection
 * - TIME_ZONE and CUSTOM_CALENDAR_ID are defined in config
 * - getGoogleAccessToken() is available
 */

/**
 * For a set of trip dates, find every pair of bookings on those dates whose
 * time ranges overlap — checked against ALL bookings regardless of status or
 * driver assignment. Back-to-back bookings that only touch at the boundary
 * are not considered an overlap.
 *
 * Used by add.php/edit.php (via the check_overlap API action), view.php,
 * index.php, and reports.php so every page applies the same definition of
 * "overlap".
 *
 * @param string[] $tripDates Y-m-d dates to check
 * @return array<int, array<int, array{id:int,start_time:string,end_time:string,client_name:string,driver_name:?string}>>
 *         Keyed by booking id => list of the *other* bookings it overlaps with.
 */
function getBookingOverlapsForDates(PDO $pdo, array $tripDates): array
{
    $tripDates = array_values(array_unique(array_filter($tripDates)));
    if (empty($tripDates)) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($tripDates), '?'));
    $sql = "
        SELECT
            b1.id AS booking_id,
            b2.id AS other_id,
            b2.start_time AS other_start,
            b2.end_time AS other_end,
            c2.name AS other_client,
            d2.name AS other_driver
        FROM bookings b1
        JOIN bookings b2
            ON b1.trip_date = b2.trip_date
           AND b1.id != b2.id
           AND CAST(b1.start_time AS TIME) < CAST(b2.end_time AS TIME)
           AND CAST(b1.end_time AS TIME) > CAST(b2.start_time AS TIME)
        JOIN contacts c2 ON b2.contact_id = c2.id
        LEFT JOIN drivers d2 ON b2.driver_id = d2.id
        WHERE b1.trip_date IN ($placeholders)
        ORDER BY b1.id ASC, b2.start_time ASC
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($tripDates);

    $map = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $map[(int) $row['booking_id']][] = [
            'id'          => (int) $row['other_id'],
            'start_time'  => date('H:i', strtotime($row['other_start'])),
            'end_time'    => date('H:i', strtotime($row['other_end'])),
            'client_name' => $row['other_client'],
            'driver_name' => $row['other_driver'] ?? null,
        ];
    }
    return $map;
}

/**
 * Find bookings that overlap with a candidate date/time range, for when the
 * candidate isn't (yet) its own row in `bookings` — e.g. live-checking an
 * add/edit form's in-progress values, or a tentative prebooking's slot.
 * Same overlap definition as getBookingOverlapsForDates() above.
 */
function getOverlapsForCandidateSlot(PDO $pdo, string $tripDate, string $startTime, string $endTime, ?int $excludeBookingId = null): array
{
    $sql = "
        SELECT b.id, b.start_time, b.end_time,
               c.name AS client_name,
               d.name AS driver_name
        FROM bookings b
        JOIN contacts c ON b.contact_id = c.id
        LEFT JOIN drivers d ON b.driver_id = d.id
        WHERE b.trip_date = ?
          AND CAST(b.start_time AS TIME) < ?
          AND CAST(b.end_time AS TIME) > ?
    ";
    $params = [$tripDate, $endTime, $startTime];

    if ($excludeBookingId !== null) {
        $sql .= " AND b.id != ?";
        $params[] = $excludeBookingId;
    }

    $sql .= " ORDER BY b.start_time ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $overlaps = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $overlaps[] = [
            'id' => (int) $row['id'],
            'start_time' => date('H:i', strtotime($row['start_time'])),
            'end_time' => date('H:i', strtotime($row['end_time'])),
            'client_name' => $row['client_name'],
            'driver_name' => $row['driver_name'] ?? null,
        ];
    }
    return $overlaps;
}

/**
 * Resolves the transport icon for a booking/prebooking title based on the
 * pickup and destination text (case-insensitive substring matching):
 * - "airport" together with "pickup" in the pickup field     -> 🛬 (collected from the airport — arrival)
 * - "airport" together with "drop off" in the destination field -> 🛫 (dropped at the airport — departure)
 * - "airport" appears alone, without a pickup/drop off pairing, or that pairing
 *   shows up in both fields at once (ambiguous) -> ✈️ fallback
 * - Neither field mentions "airport" at all (plain "pickup"/"drop off" text
 *   included) -> 🚗
 * The arrival/departure icons are reserved for airport trips specifically —
 * "pickup"/"drop off" text alone, without "airport", never triggers them.
 */
function resolveTransportIcon(string $pickup, string $destination): string
{
    $hasAirport = fn(string $text): bool => stripos($text, 'airport') !== false;
    $hasDirectionWord = fn(string $text): bool => stripos($text, 'pickup') !== false || stripos($text, 'drop off') !== false;

    $pickupIsAirportDirectional = $hasAirport($pickup) && $hasDirectionWord($pickup);
    $destinationIsAirportDirectional = $hasAirport($destination) && $hasDirectionWord($destination);

    if ($pickupIsAirportDirectional && $destinationIsAirportDirectional) {
        return '✈️';
    }
    if ($pickupIsAirportDirectional) {
        return '🛬';
    }
    if ($destinationIsAirportDirectional) {
        return '🛫';
    }

    if ($hasAirport($pickup) || $hasAirport($destination)) {
        return '✈️';
    }

    return '🚗';
}

/**
 * Builds the Google Calendar event title for a booking:
 * "{transport icon} {payment icon if paid} {overlap icon if any} {driver icon if assigned} {Client Name}"
 * — all icons lead, client name always comes last. No cost in the title
 * (that's already in the event description).
 *
 * Transport icon: see resolveTransportIcon(). Payment icon (💰) shows only when
 * payment_received is truthy on the booking record. Overlap uses the same shared
 * getBookingOverlapsForDates() definition as add/edit/view/index/reports.
 */
function buildBookingCalendarSummary(array $bookingData): string
{
    global $pdo;

    $pickup = $bookingData['pickup_location'] ?? $bookingData['original_pickup'] ?? '';
    $destination = $bookingData['destination'] ?? $bookingData['original_destination'] ?? '';
    $transportIcon = resolveTransportIcon($pickup, $destination);
    $paymentIcon = !empty($bookingData['payment_received']) ? '💰' : '';

    $overlaps = [];
    if (!empty($bookingData['id']) && !empty($bookingData['trip_date'])) {
        $overlapMap = getBookingOverlapsForDates($pdo, [$bookingData['trip_date']]);
        $overlaps = $overlapMap[(int) $bookingData['id']] ?? [];
    }
    $overlapIcon = !empty($overlaps) ? '⚠️' : '';
    $driverIcon = !empty($bookingData['driver_id']) ? '👤' : '';

    $icons = $transportIcon
        . ($paymentIcon !== '' ? ' ' . $paymentIcon : '')
        . ($overlapIcon !== '' ? ' ' . $overlapIcon : '')
        . ($driverIcon !== '' ? ' ' . $driverIcon : '');

    return $icons . ' ' . $bookingData['client_name'];
}

/**
 * Same icon treatment and ordering as buildBookingCalendarSummary(), for a tentative
 * prebooking's calendar title. Keeps the "TENTATIVE" prefix, then all icons, then the
 * client name last. Driver icon only applies if $data has a driver_id set (prebookings
 * usually won't yet). No payment icon — prebookings don't track payment_received.
 * Overlap is only checked when a start_time is set — an "all day, time TBC" prebooking
 * has nothing to compare against a defaulted 1-hour slot for.
 */
function buildPrebookingCalendarSummary(array $data, string $pickup, string $destination): string
{
    global $pdo;

    $transportIcon = resolveTransportIcon($pickup, $destination);
    $overlapIcon = '';

    if (!empty($data['start_time']) && !empty($data['trip_date'])) {
        $tz = new DateTimeZone(defined('TIME_ZONE') ? TIME_ZONE : 'UTC');
        $start = new DateTime($data['trip_date'] . ' ' . $data['start_time'], $tz);
        $end = clone $start;
        $end->modify('+1 hour');
        $overlaps = getOverlapsForCandidateSlot($pdo, $data['trip_date'], $start->format('H:i:s'), $end->format('H:i:s'));
        if (!empty($overlaps)) {
            $overlapIcon = '⚠️';
        }
    }

    $driverIcon = !empty($data['driver_id']) ? '👤' : '';

    $icons = $transportIcon
        . ($overlapIcon !== '' ? ' ' . $overlapIcon : '')
        . ($driverIcon !== '' ? ' ' . $driverIcon : '');

    return '📋 TENTATIVE: ' . $icons . ' ' . $data['client_name'];
}

/**
 * Fetch a full booking record by ID (with contact info and allocated driver)
 */
function getBookingById(PDO $pdo, int $id): ?array
{
    if ($id <= 0) {
        return null;
    }

    $sql = "
        SELECT 
            b.*, 
            c.name AS client_name,
            c.phone AS client_phone,
            c.pickup_lat AS client_pickup_lat,
            c.pickup_lng AS client_pickup_lng,
            d.name AS driver_name,
            d.phone AS driver_phone
        FROM bookings b
        JOIN contacts c ON b.contact_id = c.id
        LEFT JOIN drivers d ON b.driver_id = d.id
        WHERE b.id = ?
        LIMIT 1
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/**
 * Delete a booking from the database by ID
 * Returns true if a row was deleted, false otherwise
 */
function deleteBookingFromDb(PDO $pdo, int $id): bool
{
    $stmt = $pdo->prepare("DELETE FROM bookings WHERE id = ?");
    $stmt->execute([$id]);
    return $stmt->rowCount() > 0;
}

/**
 * Delete a Google Calendar event by event ID
 * Returns true on successful deletion (HTTP 204), false otherwise
 */
function deleteBookingFromGoogleCalendar(string $eventId): bool
{
    if (empty($eventId)) {
        return false;
    }

    $accessToken = getGoogleAccessToken();
    if (!$accessToken) {
        return false;
    }

    $url = 'https://www.googleapis.com/calendar/v3/calendars/' . urlencode(CUSTOM_CALENDAR_ID) . '/events/' . urlencode($eventId);

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => 'DELETE',
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $accessToken],
        CURLOPT_TIMEOUT => 10
    ]);

    curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode !== 204) {
        logWarning('CALENDAR', 'Failed to delete calendar event', [
            'event_id' => $eventId,
            'http_code' => $httpCode
        ]);
        return false;
    }

    return true;
}

/**
 * Re-sends a booking's Google Calendar event from what is saved now, for quick
 * changes made outside the edit form (Prepaid tick, payment method, driver).
 * Does nothing when the booking has no calendar event.
 */
function syncBookingCalendarEvent(PDO $pdo, int $bookingId): void
{
    $bookingDetails = getBookingById($pdo, $bookingId);
    if (!$bookingDetails || empty($bookingDetails['google_calendar_event_id'])) {
        return;
    }

    $bookingDetails['pickup_location'] = $bookingDetails['was_swapped']
        ? $bookingDetails['original_destination'] : $bookingDetails['original_pickup'];
    $bookingDetails['destination'] = $bookingDetails['was_swapped']
        ? $bookingDetails['original_pickup'] : $bookingDetails['original_destination'];

    $tz = new DateTimeZone(TIME_ZONE);
    $start_datetime = new DateTime($bookingDetails['trip_date'] . ' ' . $bookingDetails['start_time'], $tz);
    $end_datetime = new DateTime($bookingDetails['trip_date'] . ' ' . $bookingDetails['end_time'], $tz);

    updateBookingInGoogleCalendar($bookingDetails, $start_datetime, $end_datetime);
}

/**
 * Update Google Calendar event for a booking (e.g., after edit)
 * Returns event ID on success, null on failure
 */
function updateBookingInGoogleCalendar(array $bookingData, DateTime $start, DateTime $end): ?string
{
    $accessToken = getGoogleAccessToken();
    if (!$accessToken) {
        return null;
    }

    $eventData = [
        'summary' => buildBookingCalendarSummary($bookingData),
        'location' => $bookingData['was_swapped'] ? $bookingData['original_destination'] : $bookingData['original_pickup'],
        'description' => createEventDescription($bookingData),
        'start' => [
            'dateTime' => $start->format(DateTime::RFC3339),
            'timeZone' => defined('TIME_ZONE') ? TIME_ZONE : 'UTC'
        ],
        'end' => [
            'dateTime' => $end->format(DateTime::RFC3339),
            'timeZone' => defined('TIME_ZONE') ? TIME_ZONE : 'UTC'
        ],
        'reminders' => [
            'useDefault' => false,
            'overrides' => [['method' => 'popup', 'minutes' => 60]]
        ]
    ];

    $url = 'https://www.googleapis.com/calendar/v3/calendars/' . urlencode(CUSTOM_CALENDAR_ID) . '/events/' . urlencode($bookingData['google_calendar_event_id']);

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => 'PUT',
        CURLOPT_POSTFIELDS => json_encode($eventData),
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: application/json'
        ],
        CURLOPT_TIMEOUT => 10
    ]);

    $result = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode === 200) {
        $response = json_decode($result, true);
        return $response['id'] ?? null;
    } else {
        logError('CALENDAR', 'Failed to update calendar event', [
            'http_code' => $httpCode,
            'response' => $result,
            'booking_id' => $bookingData['id'] ?? null,
            'event_id' => $bookingData['google_calendar_event_id'] ?? null
        ]);
        return null;
    }
}

/**
 * Create a new Google Calendar event for a booking
 * Returns event ID on success, null on failure
 */
function createBookingInGoogleCalendar(array $bookingData, DateTime $start, DateTime $end): ?string
{
    $accessToken = getGoogleAccessToken();
    if (!$accessToken) {
        return null;
    }

    $eventData = [
        'summary' => buildBookingCalendarSummary($bookingData),
        'location' => $bookingData['was_swapped'] ? $bookingData['original_destination'] : $bookingData['original_pickup'],
        'description' => createEventDescription($bookingData),
        'start' => [
            'dateTime' => $start->format(DateTime::RFC3339),
            'timeZone' => defined('TIME_ZONE') ? TIME_ZONE : 'UTC'
        ],
        'end' => [
            'dateTime' => $end->format(DateTime::RFC3339),
            'timeZone' => defined('TIME_ZONE') ? TIME_ZONE : 'UTC'
        ],
        'reminders' => [
            'useDefault' => false,
            'overrides' => [['method' => 'popup', 'minutes' => 60]]
        ]
    ];

    $url = 'https://www.googleapis.com/calendar/v3/calendars/' . urlencode(CUSTOM_CALENDAR_ID) . '/events';

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($eventData),
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: application/json'
        ],
        CURLOPT_TIMEOUT => 10
    ]);

    $result = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode === 200) {
        $response = json_decode($result, true);
        return $response['id'] ?? null;
    } else {
        logError('CALENDAR', 'Failed to create calendar event', [
            'http_code' => $httpCode,
            'response' => $result,
            'booking_id' => $bookingData['id'] ?? null,
            'client' => $bookingData['client_name'] ?? null
        ]);
        return null;
    }
}

/**
 * Create a Google Calendar event for a prebooking (yellow/tentative).
 * Uses an all-day event if no start time is supplied, otherwise a 1-hour event.
 * Returns the Google Calendar event ID on success, null on failure.
 */
function createPrebookingInGoogleCalendar(array $data): ?string
{
    $accessToken = getGoogleAccessToken();
    if (!$accessToken) {
        return null;
    }

    $tz          = new DateTimeZone(defined('TIME_ZONE') ? TIME_ZONE : 'UTC');
    $wasSwapped  = !empty($data['was_swapped']);
    $pickup      = $wasSwapped ? ($data['original_destination'] ?? '') : ($data['original_pickup'] ?? '');
    $destination = $wasSwapped ? ($data['original_pickup'] ?? '') : ($data['original_destination'] ?? '');

    $summary = buildPrebookingCalendarSummary($data, $pickup, $destination);

    $description = "📋 Tentative / Pre-booking\n";
    $description .= "👤 Client: " . $data['client_name'] . "\n";
    if (!empty($data['client_phone'])) {
        $description .= "📞 Phone: " . $data['client_phone'] . "\n";
    }
    if ($pickup !== '') {
        $description .= "📍 Pickup: " . $pickup . "\n";
    }
    if ($destination !== '') {
        $description .= "🎯 Destination: " . $destination . "\n";
    }
    if (!empty($data['cost'])) {
        $description .= "💰 Cost: R" . number_format((float) $data['cost'], 2) . "\n";
    }
    if (!empty($data['description'])) {
        $description .= "\n📝 Notes: " . $data['description'] . "\n";
    }
    if (!empty($data['id'])) {
        $description .= "\n🔗 " . BASE_URL . "/modules/Prebookings/?highlight=" . $data['id'];
    }

    if (!empty($data['start_time'])) {
        $start = new DateTime($data['trip_date'] . ' ' . $data['start_time'], $tz);
        $end   = clone $start;
        $end->modify('+1 hour');
        $eventData = [
            'summary'     => $summary,
            'location'    => $pickup !== '' ? $pickup : null,
            'description' => $description,
            'colorId'     => '5',
            'start'       => ['dateTime' => $start->format(DateTime::RFC3339), 'timeZone' => TIME_ZONE],
            'end'         => ['dateTime' => $end->format(DateTime::RFC3339),   'timeZone' => TIME_ZONE],
            'reminders'   => ['useDefault' => false, 'overrides' => [['method' => 'popup', 'minutes' => 60]]],
        ];
    } else {
        $eventData = [
            'summary'     => $summary,
            'location'    => $pickup !== '' ? $pickup : null,
            'description' => $description,
            'colorId'     => '5',
            'start'       => ['date' => $data['trip_date']],
            'end'         => ['date' => $data['trip_date']],
            'reminders'   => ['useDefault' => false, 'overrides' => [['method' => 'popup', 'minutes' => 480]]],
        ];
    }

    // Remove null keys so Google Calendar API doesn't receive them
    $eventData = array_filter($eventData, fn($v) => $v !== null);

    $url = 'https://www.googleapis.com/calendar/v3/calendars/' . urlencode(CUSTOM_CALENDAR_ID) . '/events';

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($eventData),
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $accessToken, 'Content-Type: application/json'],
        CURLOPT_TIMEOUT        => 10,
    ]);

    $result   = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode === 200) {
        $response = json_decode($result, true);
        return $response['id'] ?? null;
    }

    logError('CALENDAR', 'Failed to create prebooking calendar event', [
        'http_code' => $httpCode,
        'response'  => $result,
        'client'    => $data['client_name'] ?? null,
    ]);
    return null;
}

/**
 * Delete a prebooking Google Calendar event by event ID.
 * Returns true on success (HTTP 204), false otherwise.
 */
function deletePrebookingFromGoogleCalendar(string $eventId): bool
{
    return deleteBookingFromGoogleCalendar($eventId);
}

function createEventDescription(array $bookingData): string
{
    $pickup = $bookingData['was_swapped'] ? $bookingData['original_destination'] : $bookingData['original_pickup'];
    $destination = $bookingData['was_swapped'] ? $bookingData['original_pickup'] : $bookingData['original_destination'];

    $description = "📍 Pickup: " . $pickup . "\n";
    $description .= "🎯 Destination: " . $destination . "\n";
    if (!empty($bookingData['is_same_day_return'])) {
        $description .= "↩️ Same-day return from " . $destination . ": "
            . (!empty($bookingData['return_pickup_time'])
                ? substr((string) $bookingData['return_pickup_time'], 0, 5)
                : 'time to be confirmed') . "\n";
    }
    $description .= "💰 Cost: R" . number_format($bookingData['cost'], 2) . "\n";
    $description .= "💳 Payment: " . paymentMethodLabel($bookingData['payment_method'] ?? '') . "\n";

    if (!empty($bookingData['client_phone'])) {
        $description .= "📞 Phone: " . $bookingData['client_phone'] . "\n";
    }
    if (!empty($bookingData['flight_number'])) {
        $description .= "✈️ Flight: " . $bookingData['flight_number'] . "\n";
    }
    if (!empty($bookingData['driver_name'])) {
        $description .= "🚗 Driver: " . $bookingData['driver_name'];
        if (!empty($bookingData['driver_phone'])) {
            $description .= " | " . $bookingData['driver_phone'];
        }
        $description .= "\n";
        if (!empty($bookingData['no_booking_fee'])) {
            $description .= "💼 Booking Fee: None (full amount to driver)\n";
        } elseif (!empty($bookingData['booking_fee'])) {
            $description .= "💼 Booking Fee: R" . number_format((float) $bookingData['booking_fee'], 2) . "\n";
        }
        if (!empty($bookingData['driver_notes'])) {
            $description .= "📝 Driver Notes: " . $bookingData['driver_notes'] . "\n";
        }
    }
    if (!empty($bookingData['description'])) {
        $description .= "\n📝 Notes: " . $bookingData['description'] . "\n";
    }

    // Link back to booking view
    if (!empty($bookingData['id'])) {
        $description .= "\n🔗 " . BASE_URL . "/modules/Bookings/view.php?id=" . $bookingData['id'];
    }

    return $description;
}

// --- BOOKING FEE PERCENTAGE (per booking, chosen when a driver is allocated) ---

const BOOKING_FEE_PCT_MAX  = 30;
const BOOKING_FEE_PCT_STEP = 5;

/**
 * The percentages offered in the booking fee dropdown: 0, 5, 10 ... 30.
 * 0 means "no booking fee" (full amount goes to the driver).
 * Used by: add.php, edit.php, view.php and the API.
 *
 * @return int[]
 */
function getBookingFeePctOptions(): array
{
    return range(0, BOOKING_FEE_PCT_MAX, BOOKING_FEE_PCT_STEP);
}

/**
 * Round any percentage to the nearest dropdown option (clamped to 0–30).
 */
function snapBookingFeePct(float $pct): int
{
    $snapped = (int) (round($pct / BOOKING_FEE_PCT_STEP) * BOOKING_FEE_PCT_STEP);
    return max(0, min(BOOKING_FEE_PCT_MAX, $snapped));
}

/**
 * The dropdown's default: the apex_booking_fee_pct system variable, snapped
 * to the nearest dropdown option so an odd value (e.g. 12.5) still selects something valid.
 */
function getDefaultBookingFeePct(PDO $pdo): int
{
    return snapBookingFeePct((float) getSystemVariable($pdo, 'apex_booking_fee_pct'));
}

/**
 * Validate a submitted percentage. Anything that isn't one of the dropdown
 * options falls back to $default — the client-side value is never trusted.
 *
 * @param mixed $raw
 */
function parseBookingFeePct($raw, int $default): int
{
    if ($raw === null || $raw === '' || !is_numeric($raw)) {
        return $default;
    }
    $value = (int) $raw;
    if ((float) $raw !== (float) $value || !in_array($value, getBookingFeePctOptions(), true)) {
        return $default;
    }
    return $value;
}

/**
 * Turn the chosen percentage into the three stored values, so the existing
 * no_booking_fee flag and booking_fee amount (read by the settlement logic,
 * WhatsApp messages, reports and the calendar event) stay consistent.
 *   - No driver:        pct NULL, no fee, flag 0.
 *   - Driver + 0%:      pct 0, no fee, no_booking_fee 1.
 *   - Driver + pct > 0: pct stored, fee = cost × pct, no_booking_fee 0.
 *
 * @return array{pct: ?int, fee: ?float, no_booking_fee: int}
 */
function resolveBookingFeeFields(?int $driverId, float $cost, int $pct): array
{
    if ($driverId === null) {
        return ['pct' => null, 'fee' => null, 'no_booking_fee' => 0];
    }
    if ($pct <= 0) {
        return ['pct' => 0, 'fee' => null, 'no_booking_fee' => 1];
    }
    $fee = calculateBookingFee($cost, (float) $pct);
    return ['pct' => $pct, 'fee' => $fee > 0 ? $fee : null, 'no_booking_fee' => 0];
}

/**
 * Which dropdown option to pre-select for an existing booking.
 * Older bookings (booking_fee_pct is NULL) are worked out from what they
 * stored: no_booking_fee → 0%, a stored fee → its share of the cost, else the default.
 */
function getBookingFeePctForForm(array $booking, int $default): int
{
    if (empty($booking['driver_id'])) {
        return $default;
    }
    if (isset($booking['booking_fee_pct']) && $booking['booking_fee_pct'] !== null && $booking['booking_fee_pct'] !== '') {
        return snapBookingFeePct((float) $booking['booking_fee_pct']);
    }
    if (!empty($booking['no_booking_fee'])) {
        return 0;
    }
    $cost = (float) ($booking['cost'] ?? 0);
    $fee  = (float) ($booking['booking_fee'] ?? 0);
    if ($cost > 0 && $fee > 0) {
        return snapBookingFeePct($fee / $cost * 100);
    }
    return $default;
}

/**
 * When a save fails because the booking_fee_pct column doesn't exist yet,
 * return a message pointing at Services → Database Updates; otherwise null.
 */
function bookingFeePctMigrationHint(Throwable $e): ?string
{
    if (stripos($e->getMessage(), 'booking_fee_pct') !== false && stripos($e->getMessage(), 'unknown column') !== false) {
        return 'The database needs an update before booking fees can be saved. Run Services → Database Updates.';
    }
    return null;
}

/**
 * The return pickup time of a same-day round trip, as 'HH:MM:00', or null when it is not set yet
 * (the client often decides on the day) or the booking is not a same-day round trip.
 * The return is on the booking's own date, so it has to be later than the start time.
 * Used by: modules/Bookings/api/index.php (add, update)
 *
 * @param bool   $sameDay    Whether the booking is a same-day round trip
 * @param mixed  $raw        Submitted value, 'HH:MM' or empty
 * @param string $startTime  The outbound start time, 'HH:MM' or 'HH:MM:SS'
 * @return string|null
 * @throws InvalidArgumentException  When the time is not a valid time or is not later than the start time
 */
function resolveReturnPickupTime(bool $sameDay, $raw, string $startTime): ?string
{
    $raw = is_string($raw) ? trim($raw) : '';
    if (!$sameDay || $raw === '') {
        return null;
    }
    if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)(:[0-5]\d)?$/', $raw)) {
        throw new InvalidArgumentException('The return pickup time is not a valid time.');
    }
    $time = substr($raw, 0, 5);
    if ($time <= substr($startTime, 0, 5)) {
        throw new InvalidArgumentException('The return pickup time must be later than the start time. A return on another day is a separate booking.');
    }
    return $time . ':00';
}

/**
 * A booking's end, from its start and its duration in hours. Works in whole minutes, because
 * DateTime::modify() misreads a decimal such as '+1.5 hours' (it adds 5 hours instead).
 * Used by: modules/Bookings/api/index.php (add, update, check_overlap)
 *
 * @param string     $tripDate   'YYYY-MM-DD'
 * @param string     $startTime  'HH:MM' or 'HH:MM:SS'
 * @param float|string $hours    Duration in hours, e.g. 1.5
 */
function calculateBookingEnd(string $tripDate, string $startTime, $hours): DateTime
{
    $end = new DateTime($tripDate . ' ' . $startTime, new DateTimeZone(TIME_ZONE));
    $minutes = (int) round((float) $hours * 60);
    if ($minutes > 0) {
        $end->add(new DateInterval('PT' . $minutes . 'M'));
    }
    return $end;
}

/**
 * A booking's duration in hours, from its stored start and end times. An end earlier than the start
 * runs past midnight. Used by: modules/Bookings/edit.php to preselect the Duration list.
 */
function calculateBookingDurationHours(string $startTime, string $endTime): float
{
    $start = strtotime('1970-01-01 ' . $startTime . ' UTC');
    $end = strtotime('1970-01-01 ' . $endTime . ' UTC');
    if ($start === false || $end === false) {
        return 0.0;
    }
    if ($end < $start) {
        $end += 86400;
    }
    return ($end - $start) / 3600;
}

/**
 * Duration of a same-day round trip that has a return time: from the outbound start to the return
 * pickup, plus half an hour, rounded up to the next value in the Durations list. When even the longest
 * value is too short, the longest is used and 'capped' is true. Null when there is no return time or no
 * durations are set up (the duration then stays a manual choice).
 * Used by: modules/Bookings/api/index.php (add, update). The Add / Edit Booking pages work it out in
 * JavaScript with the same rule.
 *
 * @param array       $durations   Values of the durations table, as numbers or numeric strings
 * @param string      $startTime   Outbound start, 'HH:MM' or 'HH:MM:SS'
 * @param string|null $returnTime  Return pickup from resolveReturnPickupTime(), or null
 * @return array{hours: float, capped: bool}|null
 */
function calculateSameDayDuration(array $durations, string $startTime, ?string $returnTime): ?array
{
    if ($returnTime === null || $startTime === '') {
        return null;
    }
    $values = array_values(array_filter(array_map('floatval', $durations), fn($d) => $d > 0));
    if (!$values) {
        return null;
    }
    sort($values);

    [$sh, $sm] = array_map('intval', explode(':', substr($startTime, 0, 5)));
    [$rh, $rm] = array_map('intval', explode(':', substr($returnTime, 0, 5)));
    $needed = (($rh * 60 + $rm) - ($sh * 60 + $sm)) / 60 + 0.5;

    foreach ($values as $value) {
        if ($value + 0.0001 >= $needed) {
            return ['hours' => $value, 'capped' => false];
        }
    }
    return ['hours' => end($values), 'capped' => true];
}

/**
 * The after-hours surcharge for a booking, or null when none applies. It is charged once for every pickup
 * that falls in the after-hours window: the outbound pickup and, on a same-day round trip, the return pickup.
 * Only applied when the popup was accepted on the page, and never for a time outside the window.
 * Used by: modules/Bookings/api/index.php (add, update)
 *
 * @param string|null $returnTime  Return pickup time from resolveReturnPickupTime(), or null
 * @return float|null              Total surcharge to add to the cost
 */
function calculateAfterHoursCharge(PDO $pdo, bool $confirmed, string $startTime, ?string $returnTime): ?float
{
    if (!$confirmed) {
        return null;
    }
    $legs = 0;
    if ($startTime !== '' && isAfterHoursStartTime($pdo, $startTime)) {
        $legs++;
    }
    if ($returnTime !== null && isAfterHoursStartTime($pdo, $returnTime)) {
        $legs++;
    }
    if ($legs === 0) {
        return null;
    }
    return round((float) getSystemVariable($pdo, 'after_hours_charge') * $legs, 2);
}

/**
 * Friendly message when a booking cannot be saved because the same-day round trip update has not been run yet.
 * Returns null for any other error.
 */
function sameDayReturnMigrationHint(Throwable $e): ?string
{
    $message = $e->getMessage();
    if (stripos($message, 'unknown column') !== false
        && (stripos($message, 'is_same_day_return') !== false || stripos($message, 'return_pickup_time') !== false
            || stripos($message, 'driver_leg') !== false || stripos($message, 'one_way_fare') !== false)) {
        return 'The database needs an update before same-day round trips can be saved. Run Services → Database Updates.';
    }
    return null;
}
