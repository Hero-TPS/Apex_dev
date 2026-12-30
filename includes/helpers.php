<?php
// =============================================================================
// includes/helpers.php — Global helper functions
// =============================================================================

require_once __DIR__ . '/logger.php';

// --- DATA FETCHING ---

/**
 * Fetch all rows from a table.
 * Used by: modules/Bookings/add.php, modules/Bookings/edit.php
 * ⚠️ Only call with hardcoded, trusted table/column names!
 */
function fetchData(PDO $pdo, string $tableName, string $orderBy): array
{
    if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*(\s+(ASC|DESC))?$/i', $orderBy)) {
        logError('HELPERS', "fetchData: Invalid ORDER BY: '$orderBy'");
        return [];
    }
    try {
        return $pdo->query("SELECT * FROM `$tableName` ORDER BY $orderBy")->fetchAll();
    } catch (PDOException $e) {
        logError('HELPERS', "fetchData failed: " . $e->getMessage());
        return [];
    }
}

/**
 * Fetch a single column from a table as a flat array.
 * Used by: services/lists.php, modules/Bookings/add.php, modules/Bookings/edit.php
 * ⚠️ Only call with hardcoded, trusted table/column names!
 */
function fetchColumn(PDO $pdo, string $tableName, string $columnName, string $orderBy): array
{
    if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*(\s+(ASC|DESC))?$/i', $orderBy)) {
        logError('HELPERS', "fetchColumn: Invalid ORDER BY: '$orderBy'");
        return [];
    }
    try {
        return $pdo->query("SELECT `$columnName` FROM `$tableName` ORDER BY $orderBy")->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        logError('HELPERS', "fetchColumn failed: " . $e->getMessage());
        return [];
    }
}

/**
 * If a client was archived, un-archive them the moment a booking or
 * prebooking is actually made for them — booking someone is treated as
 * evidence they're active again, so there's no separate "Unarchive" step.
 * Used by: modules/Bookings/api/index.php, modules/Prebookings/api/index.php
 * Safe to call for any contact_id; no-ops if already active or not found.
 */
function reactivateContactIfArchived(PDO $pdo, int $contactId): void
{
    if ($contactId <= 0) {
        return;
    }
    try {
        $stmt = $pdo->prepare("UPDATE contacts SET is_archived = 0 WHERE id = ? AND is_archived = 1");
        $stmt->execute([$contactId]);
        if ($stmt->rowCount() > 0) {
            logInfo('CLIENT', 'Client auto-reactivated via new booking', ['client_id' => $contactId]);
        }
    } catch (PDOException $e) {
        logError('HELPERS', 'reactivateContactIfArchived failed: ' . $e->getMessage(), ['client_id' => $contactId]);
    }
}

/**
 * Generate 15-minute interval time options (00:00–23:45) for dropdowns.
 * Used by: modules/Bookings/add.php, modules/Bookings/edit.php
 * Returns: array of 'HH:MM' strings
 */
function generateTimeOptions(): array
{
    $times = [];
    for ($hour = 0; $hour < 24; $hour++) {
        for ($minute = 0; $minute < 60; $minute += 15) {
            $times[] = sprintf('%02d:%02d', $hour, $minute);
        }
    }
    return $times;
}


// --- AMOUNTS & DATES (one style for the whole site; the same functions for scripts are in assets/js/common.js) ---

/**
 * A number with a space between the thousands: 12345.6 becomes "12 345.6".
 * The space is a non-breaking one, so an amount never splits over two lines.
 */
function formatNumber($value, int $decimals = 0): string
{
    return number_format((float) $value, $decimals, '.', "\u{00A0}");
}

/** An amount without the R: "1 500", or "1 500.50" when there are cents. */
function formatAmount($value): string
{
    $value = round((float) $value, 2);
    return formatNumber($value, fmod($value, 1.0) == 0.0 ? 0 : 2);
}

/** An amount in rand: "R1 500", "R1 500.50" or "-R200". */
function formatMoney($value): string
{
    $value = round((float) $value, 2);
    return ($value < 0 ? '-' : '') . 'R' . formatAmount(abs($value));
}

/** DD/MM/YYYY from a DateTime, a database date or a timestamp. */
function formatDate($value): string
{
    return $value instanceof DateTimeInterface
        ? $value->format('d/m/Y')
        : date('d/m/Y', is_int($value) ? $value : strtotime((string) $value));
}

/** DD/MM/YYYY HH:MM (24-hour), same kinds of value as formatDate(). */
function formatDateTime($value): string
{
    return $value instanceof DateTimeInterface
        ? $value->format('d/m/Y H:i')
        : date('d/m/Y H:i', is_int($value) ? $value : strtotime((string) $value));
}


// --- WHATSAPP & MESSAGING ---

/**
 * Format a raw phone number for use in a WhatsApp URL.
 * Handles SA local numbers (08x → 27x), international (+xx), and validates SA mobile prefix.
 * Used by: buildWhatsAppUrl(), modules/Bookings/view.php
 * Returns: digits-only string, or '' if invalid/not a mobile number
 */
function formatPhoneNumberForWhatsApp(string $rawPhone): string
{
    if (!$rawPhone) {
        return '';
    }

    $rawPhone = trim($rawPhone);

    // Handle international format (starts with +)
    if (substr($rawPhone, 0, 1) === '+') {
        $phone = preg_replace('/\D/', '', substr($rawPhone, 1));
        return $phone ?: '';
    }

    // Non-+ input: clean digits only
    $phone = preg_replace('/\D/', '', $rawPhone);
    if (!$phone) {
        return '';
    }

    // Apply local SA formatting logic
    if (substr($phone, 0, 1) === '0') {
        $phone = WHATSAPP_COUNTRY_CODE . substr($phone, 1);
    } elseif (substr($phone, 0, strlen(WHATSAPP_COUNTRY_CODE)) !== WHATSAPP_COUNTRY_CODE) {
        $phone = WHATSAPP_COUNTRY_CODE . $phone;
    }

    // Validate SA mobile numbers (27 + 9 digits = 11 total, prefix 6/7/8)
    if (substr($phone, 0, strlen(WHATSAPP_COUNTRY_CODE)) === WHATSAPP_COUNTRY_CODE) {
        if (strlen($phone) !== 11) {
            return '';
        }
        $thirdDigit = $phone[2] ?? '';
        if (!in_array($thirdDigit, ['6', '7', '8'], true)) {
            return ''; // Landline or non-mobile
        }
    }

    return $phone;
}

/**
 * Build a wa.me WhatsApp URL for a given phone number and message.
 * Used by: modules/Bookings/api/index.php, modules/Prebookings/index.php, modules/Prebookings/api/index.php
 * Returns: full URL string, or '#' if phone is invalid
 */
function buildWhatsAppUrl(string $phone, string $message): string
{
    $cleanPhone = formatPhoneNumberForWhatsApp($phone);
    if (!$cleanPhone) {
        return '#';
    }
    return 'https://wa.me/' . $cleanPhone . '?text=' . urlencode($message);
}

/**
 * Build the Waze navigation URLs for a booking's pickup and destination.
 * The client's saved GPS pin always belongs to the client's home address, so it
 * is used for the pickup side when the trip is not swapped, and for the
 * destination side when it is swapped. A GPS pin is only used when the pickup
 * is not a custom ("other") address. Anything without a pin falls back to an
 * address search.
 * Used by: modules/Bookings/view.php, modules/Bookings/api/index.php, modules/Prebookings/index.php,
 *          modules/Prebookings/api/index.php, modules/WhatsApp/helpers.php (buildBookingMessageVars)
 *
 * @param array $booking  Must contain: pickup_location, destination (already
 *                        swapped for display), was_swapped, and optionally
 *                        pickup_is_custom, client_pickup_lat, client_pickup_lng
 * @return array{pickup: string, destination: string}
 */
function buildWazeUrls(array $booking): array
{
    $hasGps = !empty($booking['client_pickup_lat']) && !empty($booking['client_pickup_lng']);
    $useGps = $hasGps && empty($booking['pickup_is_custom']);
    $gpsUrl = $hasGps
        ? 'https://waze.com/ul?ll=' . $booking['client_pickup_lat'] . ',' . $booking['client_pickup_lng'] . '&navigate=yes'
        : '';

    $pickupSearchUrl = 'https://waze.com/ul?q=' . urlencode($booking['pickup_location'] ?? '') . '&navigate=yes';
    $destSearchUrl   = 'https://waze.com/ul?q=' . urlencode($booking['destination'] ?? '') . '&navigate=yes';

    if (empty($booking['was_swapped'])) {
        return [
            'pickup'      => $useGps ? $gpsUrl : $pickupSearchUrl,
            'destination' => $destSearchUrl,
        ];
    }

    return [
        'pickup'      => $pickupSearchUrl,
        'destination' => $useGps ? $gpsUrl : $destSearchUrl,
    ];
}

/**
 * Build the Flightradar24 tracking URL for a flight number
 * (spaces removed, lowercased — e.g. "BA 6201" becomes .../ba6201).
 * Used by: modules/Bookings/view.php, modules/Bookings/api/index.php, modules/Prebookings/index.php,
 *          modules/Prebookings/api/index.php, modules/WhatsApp/helpers.php (buildBookingMessageVars)
 */
function buildFlightradarUrl(string $flightNumber): string
{
    $clean = preg_replace('/\s+/', '', $flightNumber);
    return 'https://www.flightradar24.com/data/flights/' . strtolower($clean);
}

// --- PAYMENT METHODS ---

/** Booking payment methods: stored value => label. Cash is the default. */
const PAYMENT_METHODS = [
    'cash' => 'Cash',
    'eft'  => 'EFT',
    'card' => 'Card',
];

/**
 * A submitted payment method, or 'cash' when it isn't one of PAYMENT_METHODS.
 * Used by: modules/Bookings/api/index.php
 *
 * @param mixed $value
 */
function normalizePaymentMethod($value): string
{
    $value = strtolower(trim((string) $value));
    return isset(PAYMENT_METHODS[$value]) ? $value : 'cash';
}

/**
 * Display label for a stored payment method ('cash' / 'eft' / 'card'); anything else shows as Cash.
 * Used by: modules/Bookings/view.php, modules/Bookings/helpers.php, modules/Clients/bookings.php
 */
function paymentMethodLabel(?string $method): string
{
    return PAYMENT_METHODS[normalizePaymentMethod($method)];
}

/**
 * Payment method with its icon, e.g. '🏦 EFT', for the bookings lists. Anything that is not a known
 * method shows as Cash.
 * Used by: modules/Bookings/api/index.php, modules/Clients/bookings.php, modules/Invoices/create.php
 */
function paymentMethodBadge(?string $method): string
{
    $icons = ['cash' => '💵', 'eft' => '🏦', 'card' => '💳'];
    $method = normalizePaymentMethod($method);
    return $icons[$method] . ' ' . PAYMENT_METHODS[$method];
}

/**
 * True when the client's money lands in Apex's bank account (EFT and card, which go to the
 * same account) rather than being handed to the driver as cash.
 * Used by: calculateDriverSettlement()
 */
function isPaidToApexAccount(?string $method): bool
{
    return in_array(normalizePaymentMethod($method), ['eft', 'card'], true);
}

/**
 * Work out who owes whom between Apex Transit and the allocated driver for a booking.
 * Single source of truth for the driver WhatsApp message and the booking view,
 * so the two can never disagree.
 *   - Cash + booking fee:    driver pays Apex the fee.
 *   - EFT or card + booking fee: Apex pays the driver cost minus fee, once the client has paid.
 *   - No booking fee + EFT or card: Apex pays the driver the full cost, once the client has paid.
 *   - No booking fee + cash: nothing due.
 * (Card payments go into the same bank account as EFT, so card behaves exactly like EFT here.)
 *   - No fee recorded:       nothing stated (matches the driver message).
 * Used by: modules/WhatsApp/helpers.php (buildBookingMessageVars), modules/Bookings/view.php
 *
 * @param array $bookingDetails  Needs: cost, payment_method. Optional: booking_fee, no_booking_fee.
 * @return array{direction: string, amount: float, fee: ?float, no_booking_fee: bool, is_eft: bool, is_card: bool, paid_to_apex: bool}
 *               is_eft / is_card are true only for that exact method; paid_to_apex is true for either.
 *               direction is 'driver_pays_apex', 'apex_pays_driver' or 'none'.
 *               fee is null when waived or not recorded.
 */
function calculateDriverSettlement(array $bookingDetails): array
{
    $cost = (float) ($bookingDetails['cost'] ?? 0) * getDriverLegFactor($bookingDetails);
    $method = normalizePaymentMethod($bookingDetails['payment_method'] ?? '');
    $isEft = ($method === 'eft');
    $isCard = ($method === 'card');
    $paidToApex = isPaidToApexAccount($method);
    $noBookingFee = !empty($bookingDetails['no_booking_fee']);
    $fee = (!$noBookingFee && isset($bookingDetails['booking_fee']))
        ? (float) $bookingDetails['booking_fee']
        : null;

    $direction = 'none';
    $amount = 0.0;

    if ($noBookingFee) {
        if ($paidToApex) {
            $direction = 'apex_pays_driver';
            $amount = $cost;
        }
    } elseif ($fee !== null && $fee > 0) {
        if ($paidToApex) {
            $direction = 'apex_pays_driver';
            $amount = $cost - $fee;
        } else {
            $direction = 'driver_pays_apex';
            $amount = $fee;
        }
    }

    return [
        'direction'      => $direction,
        'amount'         => $amount,
        'fee'            => $fee,
        'no_booking_fee' => $noBookingFee,
        'is_eft'         => $isEft,
        'is_card'        => $isCard,
        'paid_to_apex'   => $paidToApex,
    ];
}


// --- SYSTEM VARIABLES ---

/**
 * All configurable system variables, with labels, types, and defaults.
 * Managed via services/variables.php and stored in the system_variables table.
 */

const SYSTEM_VARIABLES = [
    'car_rental_price' => ['label' => 'Car Rental Price (R)', 'type' => 'number', 'default' => 2600],
    'financial_months_back' => ['label' => 'Financial History (months)', 'type' => 'number', 'default' => 6],
    'apex_booking_fee_pct' => ['label' => 'Apex Booking Fee (%)', 'type' => 'number', 'default' => 0],
    'rate_per_km' => ['label' => 'Rate per Km (R)', 'type' => 'number', 'default' => 15.00],
    'distance_warning_km' => [
        'label' => 'Distance Warning (km)',
        'type' => 'number',
        'default' => 200,
        'hint' => 'A single trip or leg longer than this shows a warning, because it usually means Google placed an address in the wrong town.',
    ],
    'village_match_text' => [
        'label' => 'Estate Name in Client Addresses',
        'type' => 'text',
        'default' => 'Helderberg Village',
        'optional' => true,
        'hint' => 'Client addresses containing this text (and with no GPS pin) are measured from the estate gate below, because Google cannot find individual house numbers. Leave empty to switch this off.',
    ],
    'village_gate_address' => [
        'label' => 'Estate Main Gate Address',
        'type' => 'text',
        'default' => '59 Bakkerskloof Rd, Helderview, Somerset West',
        'optional' => true,
        'hint' => 'Used for distances only. The client\'s own address stays on bookings.',
    ],
    'after_hours_charge' => ['label' => 'After-Hours Surcharge (R)', 'type' => 'number', 'default' => 75],
    'after_hours_start' => ['label' => 'After-Hours Start Time', 'type' => 'time', 'default' => '20:00'],
    'after_hours_end' => ['label' => 'After-Hours End Time', 'type' => 'time', 'default' => '06:00'],
    'round_trip_discount_pct' => ['label' => 'Same-Day Round Trip Discount (%)', 'type' => 'number', 'default' => 10],
    'log_days_to_keep' => [
        'label' => 'Keep System Logs (days)',
        'type' => 'number',
        'default' => 60,
        'hint' => 'Older entries in System Logs are deleted when the Dashboard is opened. 0 keeps everything.',
    ],
    'invoice_payment_details' => [
        'label' => 'Invoice Payment Details (bank / EFT)',
        'type' => 'textarea',
        'default' => "Bank: (your bank)\nAccount holder: (your name)\nAccount number: (your account number)\nBranch code: (branch code)",
    ],
    'invoice_payment_terms' => [
        'label' => 'Invoice Payment Terms',
        'type' => 'text',
        'default' => '',
        'optional' => true,
        'hint' => 'Free text shown on unpaid invoices, e.g. "Payment due within 7 days". Leave empty to show nothing.',
    ],
    'invoice_footer_note' => [
        'label' => 'Invoice Footer Note',
        'type' => 'text',
        'default' => 'Thank you for your business!',
    ],
    'fleet_manager_whatsapp' => [
        'label' => 'Fleet Manager WhatsApp Number',
        'type' => 'text',
        'default' => '',
        'optional' => true,
        'hint' => 'Receives the weekly Uber report from the Uber Fleet Report page. Local (082 123 4567) or international (+44 ...). Leave empty to switch sending off.',
    ],
    'gps_inbox_keep_days' => ['label' => 'GPS Inbox: Keep Imported Files (days, 0 = forever)', 'type' => 'number', 'default' => 14],
    'client_relationships' => [
        'label' => 'Client Relationships (one per line)',
        'type' => 'textarea',
        'default' => "Partner / spouse\nParent\nChild\nBrother / sister\nOther family\nFriend\nColleague\nHousehold",
        'hint' => 'Choices for "Who are they to this client?" when adding or linking a friend or family member on a client\'s page.',
    ],
];
/**
 * Get a system variable value from the database.
 * Falls back to the default defined in SYSTEM_VARIABLES if not found.
 * Used by: financials/helper.php
 *
 * @param PDO    $pdo
 * @param string $name  Key matching a SYSTEM_VARIABLES entry
 * @return mixed        Stored value, or default, or null if key unknown
 */
function getSystemVariable(PDO $pdo, string $name): mixed
{
    $stmt = $pdo->prepare("SELECT value FROM system_variables WHERE name = ?");
    $stmt->execute([$name]);
    $result = $stmt->fetchColumn();
    return ($result !== false) ? $result : (SYSTEM_VARIABLES[$name]['default'] ?? null);
}

/**
 * True when a location name identifies the Cape Town Airport pickup point
 * specifically — not just any location whose name happens to mention the
 * airport (e.g. an airport drop-off/departure entry). Requires all three
 * keywords present independently (case-insensitive); each is checked on
 * its own rather than against one concatenated phrase, since saved
 * location names don't always put them in the same order or adjacent.
 *
 * @param string $location
 */
function isAirportPickupLocation(string $location): bool
{
    return stripos($location, 'Cape Town') !== false
        && stripos($location, 'Airport') !== false
        && stripos($location, 'Pickup') !== false;
}

/**
 * Whether a trip start time falls within the after-hours window defined by
 * the after_hours_start / after_hours_end system variables. The window may
 * wrap past midnight (e.g. 20:00 to 06:00), so it's checked as "at or after
 * start, OR before end" rather than a simple range.
 * Used by: modules/Bookings/api/index.php
 *
 * @param PDO    $pdo
 * @param string $startTime  "H:i" or "H:i:s" trip start time
 * @return bool
 */
function isAfterHoursStartTime(PDO $pdo, string $startTime): bool
{
    $start = substr((string) getSystemVariable($pdo, 'after_hours_start'), 0, 5);
    $end = substr((string) getSystemVariable($pdo, 'after_hours_end'), 0, 5);
    $time = substr($startTime, 0, 5);

    if ($start === '' || $end === '') {
        return false;
    }
    if ($start <= $end) {
        return $time >= $start && $time < $end;
    }
    // Window wraps past midnight
    return $time >= $start || $time < $end;
}

/**
 * Price of a same-day round trip: the one-way fare doubled, less the discount percentage
 * (round_trip_discount_pct), rounded to the nearest R10.
 * The Add / Edit Booking pages work this out in JavaScript with the same formula (assets/js/same-day-fare.js).
 * Used by: resolveSameDayCost(), modules/Bookings/view.php (Book Again), modules/Bookings/edit.php
 *
 * @param float $oneWayFare   Base fare for one way (after-hours surcharge excluded)
 * @param float $discountPct  Discount in percent, 0 to 100
 * @return float
 */
function calculateSameDayReturnCost(float $oneWayFare, float $discountPct): float
{
    $discountPct = min(100.0, max(0.0, $discountPct));
    return round(($oneWayFare * 2 * (1 - $discountPct / 100)) / 10) * 10;
}

/**
 * The fare to charge for a booking, before any after-hours surcharge, from what the booking form sent.
 * Ordinary booking: the cost as entered. Same-day round trip: the Cost field is the one-way fare and the
 * total is calculateSameDayReturnCost() of it, unless an adjusted total was entered ("Adjust total").
 * The form shows the same calculation live (assets/js/same-day-fare.js).
 * Used by: modules/Bookings/api/index.php (add and update)
 *
 * @param bool  $sameDay   Same-day round trip ticked
 * @param mixed $fareRaw   The Cost field (already resolved from "Other")
 * @param mixed $totalRaw  The Adjust total field (empty = use the calculation)
 * @return array{base: float, one_way_fare: ?float}  one_way_fare is null for an ordinary booking, or when not known
 * @throws InvalidArgumentException when no usable amount was given
 */
function resolveSameDayCost(PDO $pdo, bool $sameDay, $fareRaw, $totalRaw): array
{
    $fare = is_numeric($fareRaw) ? round((float) $fareRaw, 2) : 0.0;

    if (!$sameDay) {
        if ($fare <= 0) {
            throw new InvalidArgumentException('Cost is required');
        }
        return ['base' => $fare, 'one_way_fare' => null];
    }

    $adjusted = is_numeric($totalRaw) ? round((float) $totalRaw, 2) : 0.0;
    if ($adjusted > 0) {
        return ['base' => $adjusted, 'one_way_fare' => $fare > 0 ? $fare : null];
    }
    if ($fare <= 0) {
        throw new InvalidArgumentException('Select the one-way fare (or enter an adjusted total) for the same-day round trip.');
    }
    $total = calculateSameDayReturnCost($fare, (float) getSystemVariable($pdo, 'round_trip_discount_pct'));
    return ['base' => $total, 'one_way_fare' => $fare];
}

/**
 * The part of a same-day round trip the allocated driver does, as stored in bookings.driver_leg:
 * 'whole', 'outbound' or 'return'. Anything else, and every booking that is not a same-day round trip,
 * is 'whole'.
 * Used by: getDriverLegFactor(), modules/Bookings/api/index.php, modules/WhatsApp/helpers.php
 *
 * @param mixed $leg  Value from the form or the bookings row
 */
function normalizeDriverLeg($leg): string
{
    $leg = is_string($leg) ? strtolower(trim($leg)) : '';
    return in_array($leg, ['outbound', 'return'], true) ? $leg : 'whole';
}

/**
 * Share of the booking cost that belongs to the allocated driver: 0.5 when the driver does only one leg
 * of a same-day round trip (the stored cost is the total of both legs), otherwise 1.
 * The booking fee and the driver settlement are worked out on this share of the cost.
 * Used by: calculateDriverSettlement(), modules/Bookings/api/index.php
 *
 * @param array $booking  Needs is_same_day_return and driver_leg
 */
function getDriverLegFactor(array $booking): float
{
    if (empty($booking['is_same_day_return'])) {
        return 1.0;
    }
    return normalizeDriverLeg($booking['driver_leg'] ?? '') === 'whole' ? 1.0 : 0.5;
}

/**
 * Split a booking's cost into Apex's own part and the driver's part.
 *   - No driver:  everything is Apex's.
 *   - Driver:     the driver gets the cost of the leg(s) they drive, less the booking fee.
 *                 Apex keeps the fee, plus the other leg when the driver does only one.
 *                 No fee (waived or not recorded) = the driver gets the full cost of their leg(s).
 * Used by: modules/Bookings/api/index.php (dashboard totals)
 *
 * @param array $booking  Needs: cost, driver_id, booking_fee, no_booking_fee, is_same_day_return, driver_leg
 * @return array{apex: float, driver: float}
 */
function splitBookingCost(array $booking): array
{
    $cost = (float) ($booking['cost'] ?? 0);
    if (empty($booking['driver_id'])) {
        return ['apex' => $cost, 'driver' => 0.0];
    }
    $fee = empty($booking['no_booking_fee']) ? (float) ($booking['booking_fee'] ?? 0) : 0.0;
    $driver = max(0.0, round($cost * getDriverLegFactor($booking) - $fee, 2));
    return ['apex' => round($cost - $driver, 2), 'driver' => $driver];
}

/**
 * Get the value a system variable held as of a given date, using
 * system_variable_history. Past periods keep the rate that was in
 * effect at the time — changing the current rate never rewrites them.
 *
 * Lookup rule: the most recent history row for this variable with
 * effective_from <= $asOfDate. If no history rows exist yet for this
 * variable, falls back to the current live system_variables value
 * (via getSystemVariable) — this is what protects existing history
 * before any rows have been logged; nothing gets backfilled.
 *
 * Used by: modules/Uber/helper.php, modules/Financials/helper.php
 *
 * @param PDO    $pdo
 * @param string $name      Key matching a SYSTEM_VARIABLES entry
 * @param string $asOfDate  Date string 'Y-m-d' for the period in question
 * @return mixed            Historical value if one exists on/before that
 *                          date, otherwise the current live value
 */
function getHistoricalVariable(PDO $pdo, string $name, string $asOfDate): mixed
{
    $stmt = $pdo->prepare(
        "SELECT value FROM system_variable_history
         WHERE variable_name = ? AND effective_from <= ?
         ORDER BY effective_from DESC, id DESC
         LIMIT 1"
    );
    $stmt->execute([$name, $asOfDate]);
    $result = $stmt->fetchColumn();

    return ($result !== false) ? $result : getSystemVariable($pdo, $name);
}

/**
 * Resolve car_rental_price for a single week, applying the agreed
 * precedence: a one-off weekly override (if set) always wins; otherwise
 * fall through to the historical rate for that week's as-of date (which
 * itself falls back to the current live value if no history exists yet).
 *
 * Set only from Uber (uber_income.rental_override), but read here by
 * both Uber and Financials so an override made in Uber is automatically
 * reflected in Financials too.
 *
 * @param PDO        $pdo
 * @param mixed      $rentalOverride  uber_income.rental_override for
 *                                    this week, or null if not set
 * @param string     $asOfDate        Date string 'Y-m-d' for this week
 *                                    (used only when there's no override)
 */
function resolveCarRentalForWeek(PDO $pdo, $rentalOverride, string $asOfDate): float
{
    if ($rentalOverride !== null) {
        return (float) $rentalOverride;
    }
    return (float) getHistoricalVariable($pdo, 'car_rental_price', $asOfDate);
}

/**
 * Calculate the Apex booking fee from a trip cost and fee percentage.
 * Returns 0.0 if cost or pct is zero/negative.
 * Used by: modules/Bookings/api/index.php
 */
function calculateBookingFee(float $cost, float $pct): float
{
    if ($cost <= 0 || $pct <= 0) {
        return 0.0;
    }
    return round($cost * $pct / 100, 2);
}

// --- DISTANCES (Google Distance Matrix) ---
// Every server-side distance lookup goes through requestDistanceMatrix(), so there is one place to change
// if Google's API changes. Route lines for maps come from requestRoute() (Google Routes API).
// The browser-side address suggestions and maps use GOOGLE_MAPS_BROWSER_KEY.

/**
 * One Distance Matrix request between two places. Each side is either free text or "place_id:XYZ".
 * region=za only biases ambiguous names towards South Africa; it does not restrict results.
 * Used by: calculateLegDistance()
 *
 * @return array{status: string, km: ?float, minutes: ?int, origin_found: bool, dest_found: bool, from_address: string, to_address: string}
 *         status is 'ok', 'not_found' (an address could not be located), 'no_route' or 'error' (network/API problem).
 *         origin_found / dest_found are false when Google could not locate that side.
 *         from_address / to_address are the addresses Google actually used.
 */
function requestDistanceMatrix(string $origin, string $destination, int $timeout = 8): array
{
    $result = [
        'status' => 'error', 'km' => null, 'minutes' => null,
        'origin_found' => true, 'dest_found' => true,
        'from_address' => '', 'to_address' => '',
    ];

    $url = GOOGLE_DISTANCE_MATRIX_URL . '?' . http_build_query([
        'origins'      => $origin,
        'destinations' => $destination,
        'units'        => 'metric',
        'region'       => 'za',
        'key'          => GOOGLE_API_KEY,
    ]);

    $context = stream_context_create(['http' => ['timeout' => $timeout, 'ignore_errors' => true]]);
    $responseJson = @file_get_contents($url, false, $context);
    if ($responseJson === false) {
        logWarning('DISTANCE', 'Distance lookup got no answer from Google', ['origin' => $origin, 'destination' => $destination]);
        return $result;
    }

    $data = json_decode($responseJson, true);
    if (!is_array($data) || ($data['status'] ?? '') !== 'OK') {
        logWarning('DISTANCE', 'Distance lookup refused by Google', [
            'status'  => is_array($data) ? ($data['status'] ?? '') : 'invalid response',
            'message' => is_array($data) ? ($data['error_message'] ?? '') : '',
        ]);
        return $result;
    }

    $result['from_address'] = (string) ($data['origin_addresses'][0] ?? '');
    $result['to_address']   = (string) ($data['destination_addresses'][0] ?? '');
    $result['origin_found'] = $result['from_address'] !== '';
    $result['dest_found']   = $result['to_address'] !== '';

    $element = $data['rows'][0]['elements'][0] ?? null;
    if (!$element) {
        return $result;
    }

    $elementStatus = $element['status'] ?? '';
    if ($elementStatus === 'OK') {
        $result['status']  = 'ok';
        $result['km']      = round($element['distance']['value'] / 1000, 1);
        $result['minutes'] = isset($element['duration']['value']) ? (int) round($element['duration']['value'] / 60) : null;
    } elseif ($elementStatus === 'NOT_FOUND') {
        $result['status'] = 'not_found';
    } elseif ($elementStatus === 'ZERO_RESULTS') {
        $result['status'] = 'no_route';
    }
    return $result;
}

/**
 * Distance between two places, with enough detail to tell the user what went wrong.
 * Either side may carry a Google place id (exact); if Google rejects the id the plain text is tried instead.
 * Used by: calculateResolvedLegDistance(), modules/DistanceCalculator
 *
 * @return array  The requestDistanceMatrix() array, with status 'missing' when either side is blank.
 */
function calculateLegDistance(string $origin, string $destination, ?string $originPlaceId = null, ?string $destPlaceId = null, int $timeout = 8): array
{
    $origin      = trim($origin);
    $destination = trim($destination);
    if ($origin === '' || $destination === '') {
        return [
            'status' => 'missing', 'km' => null, 'minutes' => null,
            'origin_found' => true, 'dest_found' => true,
            'from_address' => '', 'to_address' => '',
        ];
    }

    $o = $originPlaceId ? 'place_id:' . $originPlaceId : $origin;
    $d = $destPlaceId ? 'place_id:' . $destPlaceId : $destination;

    $result = requestDistanceMatrix($o, $d, $timeout);

    // A stale or rejected place id: fall back to the typed text before giving up
    if ($result['status'] === 'not_found' && ($originPlaceId || $destPlaceId)) {
        $result = requestDistanceMatrix($origin, $destination, $timeout);
    }
    return $result;
}

/**
 * Where to measure from for a client's home address. Checked in this order:
 *  1. the client's GPS pin (pickup_lat / pickup_lng)
 *  2. the estate main gate, when there is no pin and the address contains the estate name
 *     (Services → System Variables: village_match_text, village_gate_address)
 *  3. the client's saved Google place id (address_place_id, from migration 20261030_1600)
 *  4. the address as typed
 * Only ever used for the client's own home address: a pickup or drop-off entered as "Other" is never
 * treated as the client's address (see resolveTripPoint()).
 * Used by: resolveTripPoint()
 *
 * @param array $client  Keys used: address, pickup_lat, pickup_lng, address_place_id (all optional)
 * @return array{query: string, place_id: ?string, source: string}  source is pin, village, place_id, address or none
 */
function resolveClientLocation(PDO $pdo, array $client): array
{
    $lat = $client['pickup_lat'] ?? null;
    $lng = $client['pickup_lng'] ?? null;
    if ($lat !== null && $lat !== '' && $lng !== null && $lng !== '' && ((float) $lat !== 0.0 || (float) $lng !== 0.0)) {
        return ['query' => ((float) $lat) . ',' . ((float) $lng), 'place_id' => null, 'source' => 'pin'];
    }

    $address = trim((string) ($client['address'] ?? ''));

    $match = trim((string) getSystemVariable($pdo, 'village_match_text'));
    $gate  = trim((string) getSystemVariable($pdo, 'village_gate_address'));
    if ($match !== '' && $gate !== '' && $address !== '' && stripos($address, $match) !== false) {
        return ['query' => $gate, 'place_id' => null, 'source' => 'village'];
    }

    $placeId = trim((string) ($client['address_place_id'] ?? ''));
    if ($address !== '' && $placeId !== '') {
        return ['query' => $address, 'place_id' => $placeId, 'source' => 'place_id'];
    }

    if ($address !== '') {
        return ['query' => $address, 'place_id' => null, 'source' => 'address'];
    }
    return ['query' => '', 'place_id' => null, 'source' => 'none'];
}

/**
 * Where to measure to/from for a destination name. A preset destination with a stored point or place id
 * uses it; anything else (an "Other" destination, or a preset not yet checked) is used as typed.
 * Until migration 20261030_1600 has run, every destination is simply used as typed.
 * Used by: resolveTripPoint()
 *
 * @return array{query: string, place_id: ?string, source: string}  source is point, place_id, address or none
 */
function resolveDestinationLocation(PDO $pdo, string $name): array
{
    $name = trim($name);
    if ($name === '') {
        return ['query' => '', 'place_id' => null, 'source' => 'none'];
    }

    try {
        $stmt = $pdo->prepare("SELECT place_id, latitude, longitude FROM destinations WHERE name = ? LIMIT 1");
        $stmt->execute([$name]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $ex) {
        $row = false;   // columns not added yet (migration not run): use the name as typed
    }

    if ($row) {
        if ($row['latitude'] !== null && $row['longitude'] !== null && $row['latitude'] !== '' && $row['longitude'] !== '') {
            return ['query' => ((float) $row['latitude']) . ',' . ((float) $row['longitude']), 'place_id' => null, 'source' => 'point'];
        }
        if (!empty($row['place_id'])) {
            return ['query' => $name, 'place_id' => $row['place_id'], 'source' => 'place_id'];
        }
    }
    return ['query' => $name, 'place_id' => null, 'source' => 'address'];
}

/**
 * The client row used to work out where a trip's pickup or destination really is.
 * Used by: modules/Bookings/api/index.php (distance_km on save, live distance check)
 */
function fetchClientForLocation(PDO $pdo, int $contactId): ?array
{
    if ($contactId <= 0) {
        return null;
    }
    $stmt = $pdo->prepare("SELECT * FROM contacts WHERE id = ? LIMIT 1");
    $stmt->execute([$contactId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Where to measure from/to for one end of a trip, given the text on the booking.
 *  - a Google place already picked on the form (placeId) is used as is
 *  - text that is exactly the client's home address uses resolveClientLocation() (pin, estate gate, saved place, text)
 *  - a saved destination name uses resolveDestinationLocation()
 *  - anything else is used as typed
 * Works for either end, so a swapped booking (client address as the destination) is handled the same way.
 *
 * @return array{query: string, place_id: ?string, source: string}
 */
function resolveTripPoint(PDO $pdo, string $text, ?array $client, ?string $placeId = null): array
{
    $text = trim($text);
    if ($text === '') {
        return ['query' => '', 'place_id' => null, 'source' => 'none'];
    }
    if ($placeId) {
        return ['query' => $text, 'place_id' => $placeId, 'source' => 'place_id'];
    }
    if ($client) {
        $norm = fn(string $s) => strtolower(preg_replace('/\s+/', ' ', trim($s)));
        $clientAddress = $norm((string) ($client['address'] ?? ''));
        if ($clientAddress !== '' && $norm($text) === $clientAddress) {
            return resolveClientLocation($pdo, $client);
        }
    }
    return resolveDestinationLocation($pdo, $text);
}

/**
 * Driving distance between two ends of a trip using the best known location for each end.
 * Same return shape as calculateLegDistance().
 * Used by: modules/Bookings/api/index.php (distance_km on save, live distance check)
 */
function calculateResolvedLegDistance(PDO $pdo, ?array $client, string $from, string $to, ?string $fromPlaceId = null, ?string $toPlaceId = null, int $timeout = 8): array
{
    $a = resolveTripPoint($pdo, $from, $client, $fromPlaceId);
    $b = resolveTripPoint($pdo, $to, $client, $toPlaceId);
    return calculateLegDistance($a['query'], $b['query'], $a['place_id'], $b['place_id'], $timeout);
}

/**
 * The driving route between two resolved trip points (resolveTripPoint()), for drawing on a map
 * (assets/js/trip-map.js): the Google encoded polyline plus the route's km and minutes. Uses the Google
 * Routes API with the server key, so that key's project needs the Routes API enabled. Only basic fields are
 * asked for and traffic is not used, so every call bills as "Compute Routes Essentials" (10 000 free a month).
 * A stale place id falls back to the typed text, as for distances.
 * Used by: requestRoutePolyline(), modules/Bookings/api/index.php (route_map)
 *
 * @return ?array{polyline: string, km: ?float, minutes: ?int}  null when Google gave no route
 */
function requestRoute(array $a, array $b, int $timeout = 8): ?array
{
    $waypoint = function (array $p, bool $usePlaceId): array {
        if ($usePlaceId && !empty($p['place_id'])) {
            return ['placeId' => $p['place_id']];
        }
        if (preg_match('/^\s*(-?\d{1,3}(?:\.\d+)?)\s*,\s*(-?\d{1,3}(?:\.\d+)?)\s*$/', $p['query'], $m)) {
            return ['location' => ['latLng' => ['latitude' => (float) $m[1], 'longitude' => (float) $m[2]]]];
        }
        return ['address' => $p['query']];
    };

    $ask = function (bool $usePlaceId) use ($a, $b, $waypoint, $timeout): array {
        $body = json_encode([
            'origin'      => $waypoint($a, $usePlaceId),
            'destination' => $waypoint($b, $usePlaceId),
            'travelMode'  => 'DRIVE',
            'regionCode'  => 'za',
        ]);
        $context = stream_context_create(['http' => [
            'method'        => 'POST',
            'header'        => "Content-Type: application/json\r\n"
                             . 'X-Goog-Api-Key: ' . GOOGLE_API_KEY . "\r\n"
                             . "X-Goog-FieldMask: routes.polyline.encodedPolyline,routes.distanceMeters,routes.duration\r\n",
            'content'       => $body,
            'timeout'       => $timeout,
            'ignore_errors' => true,
        ]]);
        $json = @file_get_contents('https://routes.googleapis.com/directions/v2:computeRoutes', false, $context);
        $data = $json === false ? null : json_decode($json, true);
        return is_array($data) ? $data : ['error' => ['message' => 'no answer from Google']];
    };

    if (trim($a['query'] ?? '') === '' || trim($b['query'] ?? '') === '') {
        return null;
    }
    $data = $ask(true);
    $hasPlaceId = !empty($a['place_id']) || !empty($b['place_id']);
    if (empty($data['routes'][0]['polyline']['encodedPolyline']) && $hasPlaceId && !isset($data['error']['status'])) {
        $data = $ask(false);
    }

    $route = $data['routes'][0] ?? [];
    $line  = $route['polyline']['encodedPolyline'] ?? '';
    if ($line === '') {
        if (isset($data['error'])) {
            // Typically PERMISSION_DENIED until the Routes API is enabled for the server key
            logWarning('DISTANCE', 'Route for the map refused by Google', [
                'status'  => (string) ($data['error']['status'] ?? ''),
                'message' => (string) ($data['error']['message'] ?? ''),
            ]);
        }
        return null;
    }
    return [
        'polyline' => $line,
        'km'       => isset($route['distanceMeters']) ? round($route['distanceMeters'] / 1000, 1) : null,
        'minutes'  => isset($route['duration']) ? (int) round(((float) rtrim((string) $route['duration'], 's')) / 60) : null,
    ];
}

/**
 * Just the route line between two resolved trip points (see requestRoute()).
 * Used by: tripLegCheck()
 */
function requestRoutePolyline(array $a, array $b, int $timeout = 8): ?string
{
    $route = requestRoute($a, $b, $timeout);
    return $route ? $route['polyline'] : null;
}

/**
 * One leg of a multi-stop route, checked and ready to show: the distance note (as on bookings), the km and
 * minutes, and the route line for the map. Same rules as booking distances (resolveTripPoint()).
 * Used by: modules/DistanceCalculator/index.php (Calculate Route), services/api/locations.php (check_leg)
 *
 * @return array{success: bool, level: string, message: string, km: ?float, minutes: ?int, polyline: ?string}
 *         level is ok, warn, fail or info (info = one end is still empty)
 */
function tripLegCheck(PDO $pdo, string $from, string $to, ?string $fromPlaceId, ?string $toPlaceId, float $warningKm): array
{
    $from = trim($from);
    $to   = trim($to);
    if ($from === '' || $to === '') {
        return ['success' => true, 'level' => 'info', 'message' => '', 'km' => null, 'minutes' => null, 'polyline' => null];
    }
    $a = resolveTripPoint($pdo, $from, null, $fromPlaceId);
    $b = resolveTripPoint($pdo, $to, null, $toPlaceId);
    $result = calculateLegDistance($a['query'], $b['query'], $a['place_id'], $b['place_id']);
    $text = distanceCheckMessage($result, $from, $to, $warningKm, 'from the previous address');
    if ($text['level'] === 'ok' && $result['minutes'] !== null) {
        $text['message'] .= ' · ~' . (int) $result['minutes'] . ' min';
    }
    $ok = $result['status'] === 'ok' && $result['km'] !== null;
    return [
        'success'  => true,
        'level'    => $text['level'],
        'message'  => $text['message'],
        'km'       => $ok ? $result['km'] : null,
        'minutes'  => $ok ? $result['minutes'] : null,
        'polyline' => $ok ? requestRoutePolyline($a, $b) : null,
    ];
}

/**
 * True once the address-checking columns exist on contacts (migration 20261030_1600). Pages that save them
 * use this so they keep working, without the new fields, until the migration has been run.
 * Used by: modules/Clients/api/index.php, services/client_addresses.php
 */
function addressColumnsReady(PDO $pdo): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $pdo->query("SELECT address_place_id, address_verified_at FROM contacts LIMIT 0");
            $ready = true;
        } catch (PDOException $ex) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * The relationship choices for linked clients (system variable client_relationships), one per line, blanks and repeats dropped.
 * Used by: modules/Clients/add.php, modules/Clients/bookings.php
 */
function getClientRelationships(PDO $pdo): array
{
    $lines = preg_split('/\R/', (string) getSystemVariable($pdo, 'client_relationships'));
    $list = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line !== '' && !in_array($line, $list, true)) {
            $list[] = mb_substr($line, 0, 50);
        }
    }
    return $list ?: ['Household'];
}

/**
 * True once contact_links has the linked_from_id column (migration 20261213_1600_contact_links_relationships.sql).
 * Used by: modules/Clients/bookings.php, modules/Clients/add.php, modules/Clients/api/index.php
 */
function contactLinksReady(PDO $pdo): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $pdo->query("SELECT linked_from_id FROM contact_links LIMIT 0");
            $ready = true;
        } catch (PDOException $ex) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * A Google place id as sent by the browser: letters, digits, dash and underscore only. Anything else is dropped.
 * Used by: modules/Clients/api/index.php, services/api/locations.php
 */
function cleanGooglePlaceId($value): ?string
{
    $value = trim((string) $value);
    return preg_match('/^[A-Za-z0-9_-]{10,255}$/', $value) ? $value : null;
}

/**
 * A destination name reduced for comparing: lower case, letters and digits only. "Cape Town  Airport." and
 * "cape town airport" come out the same. Used by: services/destinations.php, services/api/locations.php (merge).
 */
function normalizeDestinationName(string $name): string
{
    return preg_replace('/[^a-z0-9]+/', '', strtolower($name));
}

/**
 * Ask Google whether it can find an address, and return the address Google matched it to.
 * No reference point and no distance is involved: the address is simply looked up against itself.
 * Used by: modules/Clients/api/index.php (Check address), services/api/locations.php (destination and client checks)
 *
 * @return array{success: bool, level: string, message: string, matched: string, km: null}
 *         level is ok (Google found it), fail (not found) or warn (no answer from Google)
 */
function checkAddressWithGoogle(PDO $pdo, string $address): array
{
    $address = trim($address);
    if ($address === '') {
        return ['success' => true, 'level' => 'warn', 'message' => 'Enter an address first.', 'matched' => '', 'km' => null];
    }

    $res = requestDistanceMatrix($address, $address, 10);

    if ($res['origin_found'] && $res['from_address'] !== '' && $res['status'] !== 'not_found') {
        return [
            'success' => true, 'level' => 'ok', 'matched' => $res['from_address'], 'km' => null,
            'message' => "Google found: {$res['from_address']}.",
        ];
    }

    if ($res['status'] === 'not_found' || !$res['origin_found']) {
        return [
            'success' => true, 'level' => 'fail', 'matched' => '', 'km' => null,
            'message' => 'Google could not find this address. Try the search box, add the suburb or town, or set a GPS pin.',
        ];
    }

    return ['success' => true, 'level' => 'warn', 'message' => 'The check could not be completed (Google did not answer). Please try again.', 'matched' => '', 'km' => null];
}

/**
 * The distance (km) above which a single trip or leg gets a "check the address" warning.
 * Set in Services → System Variables (distance_warning_km); 200 when not set.
 */
function getDistanceWarningKm(PDO $pdo): float
{
    $limit = (float) getSystemVariable($pdo, 'distance_warning_km');
    return $limit > 0 ? $limit : 200.0;
}

/**
 * Turn a calculateLegDistance() result into one line of plain text to show beside the form or in a table.
 * Never a pop-up; callers escape the message when they output it.
 * Used by: modules/DistanceCalculator, modules/Bookings/api/index.php (check_distance)
 *
 * @param array  $result     A calculateLegDistance() result
 * @param string $from       The start as the user typed it (used in "couldn't find" messages)
 * @param string $to         The end as the user typed it
 * @param float  $limit      getDistanceWarningKm()
 * @param string $label      Words after the distance, e.g. 'one way'; '' for none
 * @param bool   $roundTrip  Also show the there-and-back total
 * @return array{level: string, message: string}  level is ok, warn, fail or info
 */
function distanceCheckMessage(array $result, string $from, string $to, float $limit, string $label = 'one way', bool $roundTrip = false): array
{
    $km     = $result['km'] ?? null;
    $status = $result['status'] ?? '';

    if ($status === 'ok' && $km !== null) {
        $text = '📏 ' . formatNumber($km, 1) . ' km' . ($label !== '' ? ' ' . $label : '');
        if ($roundTrip) {
            $text .= ' · ' . formatNumber($km * 2, 1) . ' km return';
        }
        if ($km > $limit) {
            $text = '⚠️ ' . formatNumber($km, 1) . ' km' . ($label !== '' ? ' ' . $label : '')
                . ' is over ' . formatNumber($limit) . ' km. Check the address.';
            if (!empty($result['from_address']) || !empty($result['to_address'])) {
                $text .= ' Google read the route as: ' . ($result['from_address'] ?: $from) . ' → ' . ($result['to_address'] ?: $to) . '.';
            }
            return ['level' => 'warn', 'message' => $text];
        }
        return ['level' => 'ok', 'message' => $text];
    }

    if ($status === 'not_found') {
        if (empty($result['origin_found']) && empty($result['dest_found'])) {
            return ['level' => 'fail', 'message' => "❌ Google couldn't find “{$from}” or “{$to}”. Check the addresses."];
        }
        $bad = empty($result['origin_found']) ? $from : $to;
        return ['level' => 'fail', 'message' => "❌ Google couldn't find “{$bad}”. Check the address."];
    }
    if ($status === 'no_route') {
        return ['level' => 'fail', 'message' => "❌ No driving route found between “{$from}” and “{$to}”. Check the addresses."];
    }
    if ($status === 'error') {
        return ['level' => 'fail', 'message' => '❌ The distance lookup failed (network or Google error). Please try again.'];
    }
    if ($status === 'missing') {
        return ['level' => 'info', 'message' => 'Enter both addresses to calculate the distance.'];
    }
    return ['level' => 'info', 'message' => 'Distance not calculated yet.'];
}

// --- RETURN TO PREVIOUS PAGE ---

/**
 * Where an edit page sends you after Save (and its Cancel/Back button): the page you came from,
 * passed as ?return=/path?query by a link marked data-return (see assets/js/return-link.js).
 * Only a path on this site is accepted, so a crafted link can't send you off-site; anything else,
 * or no ?return=, gives $default.
 * Used by: the edit pages (Bookings, Prebookings, Clients, Uber, Invoices)
 */
function returnUrl(string $default): string
{
    $return = $_GET['return'] ?? '';
    if (!is_string($return) || !preg_match('#^/(?![/\\\\])[^\\s\\\\]*$#', $return)) {
        return $default;
    }
    $sitePath = rtrim((string) parse_url(BASE_URL, PHP_URL_PATH), '/') . '/';
    return strpos($return, $sitePath) === 0 ? $return : $default;
}

// --- OUTPUT HELPERS ---

/**
 * Escape a string for safe HTML output (shorthand for htmlspecialchars).
 * Used by: templates throughout
 */
function e(?string $string): string
{
    return htmlspecialchars($string ?? '', ENT_QUOTES, 'UTF-8');
}

/**
 * Build the breadcrumb HTML for the $breadcrumb variable: Home ▾ › Section ▾ › ... › Current page.
 * "Home" opens the full menu (Dashboard and every section with its pages, see navRenderHomeMenu());
 * the section opens a dropdown of its pages (from navSections() in includes/nav.php), with the current page ticked.
 * The section is found from the page's URL, so a first item that just names the section
 * (e.g. 'Uber' or 'Services') is replaced by the section dropdown.
 * Must be called after config.php is loaded (BASE_URL required for 'url' values).
 * Used by: all pages with $show_breadcrumb = true (output by includes/header.php)
 *
 * @param array $items  Each item: ['label' => '...'] for the current page,
 *                      or ['label' => '...', 'url' => '...'] for a parent segment.
 * @return string       Full breadcrumb HTML, starting with the Home dropdown.
 */
function buildBreadcrumb(array $items): string
{
    require_once __DIR__ . '/nav.php';

    $sections = navSections();
    [$sectionKey, $currentUrl] = navFindCurrent($sections);
    $sep = '<span class="bc-sep" aria-hidden="true">›</span>';

    // Home dropdown: the Dashboard, then every section with its pages.
    $parts = [navRenderHomeMenu($sections, $sectionKey, $currentUrl)];

    if ($sectionKey !== null) {
        $section = $sections[$sectionKey];
        $links = [];
        foreach ($section['pages'] as $page) {
            $links[] = [
                'label'   => $page['label'],
                'url'     => BASE_URL . $page['url'],
                'current' => $page['url'] === $currentUrl,
            ];
        }
        $toggle = htmlspecialchars($section['icon'] . ' ' . $section['label'], ENT_QUOTES, 'UTF-8');
        $parts[] = navRenderDropdown($toggle, $links, $section['label']);

        // The section dropdown stands in for a first item that only names the section.
        if (!empty($items) && strcasecmp(trim($items[0]['label']), $section['label']) === 0) {
            array_shift($items);
        }
        // A section's own list page (e.g. Uber with no further items) shows its menu name.
        if (empty($items) && $currentUrl !== null) {
            foreach ($section['pages'] as $page) {
                if ($page['url'] === $currentUrl) {
                    $items[] = ['label' => $page['label']];
                }
            }
        }
    }

    foreach ($items as $item) {
        if (!empty($item['url'])) {
            $parts[] = '<a href="' . htmlspecialchars($item['url'], ENT_QUOTES, 'UTF-8') . '">'
                . htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') . '</a>';
        } else {
            $parts[] = '<span class="bc-current">' . htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') . '</span>';
        }
    }
    return implode($sep, $parts);
}

/**
 * The month a report page shows: ?month=YYYY-MM, or this month, kept between $first and $last.
 * Used by: Financials/index.php, Financials/last_year.php, Uber/index.php, Fuel/index.php
 */
function monthFromRequest(DateTime $first, DateTime $last): DateTime
{
    $tz = new DateTimeZone(TIME_ZONE);
    $month = new DateTime((new DateTime('now', $tz))->format('Y-m-01'), $tz);
    if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) ($_GET['month'] ?? ''))) {
        $month = new DateTime($_GET['month'] . '-01', $tz);
    }
    return max($first, min($last, $month));
}

/**
 * First day of the month of a Unix time (such as the oldest record), or of this month when there is none or it is later.
 * Used by: Uber/index.php, Fuel/index.php
 */
function firstReportMonth(int $oldestUnix): DateTime
{
    $tz = new DateTimeZone(TIME_ZONE);
    $oldest = (new DateTime('@' . ($oldestUnix > 0 ? min($oldestUnix, time()) : time())))->setTimezone($tz);
    return new DateTime($oldest->format('Y-m-01'), $tz);
}

/**
 * The month bar: previous month, the month (tap it to pick one), next month. assets/js/month-nav.js changes the month
 * without reloading the page: it replaces #monthBody, which the page must have around everything that belongs to the
 * month. Without JavaScript the buttons are plain ?month=YYYY-MM links.
 * Used by: Financials/index.php, Financials/last_year.php, Uber/index.php, Fuel/index.php
 */
function renderMonthNav(DateTime $month, DateTime $first, DateTime $last, string $note = ''): string
{
    $button = function (string $id, DateTime $to, string $text) use ($first, $last): string {
        $hidden = ($to < $first || $to > $last) ? ' style="display:none"' : '';
        return '<span class="at-month-side"><a id="' . $id . '" class="page-action-btn primary" href="?month=' . $to->format('Y-m') . '"'
            . $hidden . '>' . $text . '</a></span>';
    };
    $prev = (clone $month)->modify('-1 month');
    $next = (clone $month)->modify('+1 month');
    $today = (new DateTime('now', new DateTimeZone(TIME_ZONE)))->format('Y-m');

    return '<div class="at-day-nav" id="monthNav" data-month="' . $month->format('Y-m') . '" data-first="' . $first->format('Y-m')
        . '" data-last="' . $last->format('Y-m') . '" data-today="' . $today . '">'
        . $button('prevMonthBtn', $prev, '← ' . $prev->format('M'))
        . '<label class="at-day-label" title="Pick a month"><strong id="monthLabel">' . $month->format('F Y') . '</strong>'
        . '<small id="monthNote">' . htmlspecialchars($note) . '</small>'
        . '<input type="month" id="monthPicker" class="at-day-picker" aria-label="Pick a month" value="' . $month->format('Y-m')
        . '" min="' . $first->format('Y-m') . '" max="' . $last->format('Y-m') . '"></label>'
        . $button('nextMonthBtn', $next, $next->format('M') . ' →')
        . '</div>';
}

/**
 * Apply an optional ?months= override on top of a system-variable months-back
 * value, for a temporary quick view (e.g. "Show Last 12 Months") that doesn't
 * touch the saved setting itself.
 * Used by: Financials/balance_sheet.php, Bookings/reports.php, Costing
 *
 * @param int $monthsBack  The months-back value from the saved system variable
 * @return int             $monthsBack, or the ?months= override if present and valid
 */
function applyMonthsOverride(int $monthsBack): int
{
    if (!empty($_GET['months']) && ctype_digit((string) $_GET['months'])) {
        return max(1, (int) $_GET['months']);
    }
    return $monthsBack;
}

/**
 * Render a small toggle link for report pages using applyMonthsOverride():
 * "Show Last N Months" when viewing the default range, or "Back to Default"
 * when a temporary override is currently active. Reload-based, not saved.
 * Used by: Financials/balance_sheet.php, Bookings/reports.php, Costing
 *
 * @param int $currentMonthsBack  The months value currently in effect (after override)
 * @param int $defaultMonthsBack  The saved system-variable value (or its fallback)
 * @param int $quickViewMonths    The quick-view months count to offer (default 12)
 * @return string                 HTML for the toggle, or '' if there's nothing to offer
 */
function renderMonthsOverrideToggle(int $currentMonthsBack, int $defaultMonthsBack, int $quickViewMonths = 12): string
{
    if ($currentMonthsBack !== $defaultMonthsBack) {
        return '<div class="months-toggle"><a href="?" class="months-toggle-btn">'
            . 'Back to Default (' . $defaultMonthsBack . ' months)</a></div>';
    }
    if ($currentMonthsBack < $quickViewMonths) {
        return '<div class="months-toggle"><a href="?months=' . $quickViewMonths . '" class="months-toggle-btn">'
            . 'Show Last ' . $quickViewMonths . ' Months</a></div>';
    }
    return '';
}

/**
 * Send a JSON response and exit.
 * Used by: all API files site-wide.
 *
 * @param mixed $data        Array to encode as JSON
 * @param int   $statusCode  HTTP status code (default 200)
 */
function jsonResponse($data, int $statusCode = 200): void
{
    http_response_code($statusCode);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

// ---------------------------------------------------------------------------
// One-time form codes: stop the same add form being saved twice (Back + Save,
// an old tab, a double tap). The add page puts issueFormToken() in a hidden
// field; the API claims it just before inserting. Kept in the session, which
// PHP locks per request, so two sends of one form are handled one at a time.
// ---------------------------------------------------------------------------

function issueFormToken(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return '';
    }
    $tokens = $_SESSION['form_tokens'] ?? [];
    // Forget codes older than a day and keep the list short
    $cutoff = time() - 86400;
    $tokens = array_filter($tokens, fn($t) => ($t['at'] ?? 0) >= $cutoff);
    if (count($tokens) > 50) {
        $tokens = array_slice($tokens, -50, null, true);
    }
    $token = bin2hex(random_bytes(16));
    $tokens[$token] = ['at' => time(), 'id' => null];
    $_SESSION['form_tokens'] = $tokens;
    return $token;
}

/**
 * Claim a form code before saving. Returns the id already saved with this code,
 * or null when the save may go ahead (the code is then marked as in use).
 * A missing code (another caller of the API) never blocks a save.
 */
function claimFormToken(string $token): ?int
{
    if ($token === '' || session_status() !== PHP_SESSION_ACTIVE) {
        return null;
    }
    $existing = $_SESSION['form_tokens'][$token] ?? null;
    if ($existing && !empty($existing['id'])) {
        return (int) $existing['id'];
    }
    $_SESSION['form_tokens'][$token] = ['at' => time(), 'id' => null];
    return null;
}

/** Record the id saved with a form code, so a second send of that form points to it. */
function completeFormToken(string $token, int $id): void
{
    if ($token === '' || session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    $_SESSION['form_tokens'][$token] = ['at' => time(), 'id' => $id];
}
