<?php
// modules/WhatsApp/helpers.php (WhatsApp messages: templates, placeholders and menus)
// WhatsApp message templates: stored in the whatsapp_templates table, filled in with {placeholders}.
// Expects config.php and includes/helpers.php (and includes/logger.php) to be loaded by the caller.
//
// Template syntax:
//   {name}           replaced by the value. A line whose placeholder is empty is dropped entirely.
//   {if name}        a line of its own: the lines up to {else} / {/if} are kept only when "name" has a value.
//   {if !name}       same, but kept only when "name" is empty.
//   {else}, {/if}    each on a line of its own. {if} blocks may be nested.
// Runs of blank lines are collapsed to one, and blank lines at the start/end are removed.

/**
 * Where each template is used. Decides which placeholders are allowed.
 */
const WHATSAPP_PLACEMENTS = [
    'booking_menu' => 'Booking / client WhatsApp menu',
    'evening'      => "Tomorrow reminder (dashboard and the WhatsApp menu of tomorrow's bookings)",
    'prebooking'   => 'Prebooking reminder',
    'driver'       => 'Message to driver',
    'booking_group' => 'Combined bookings message (client bookings page)',
    'driver_group' => 'Combined bookings message to driver (client bookings page, Assign driver)',
    'uber_report'  => 'Uber fleet manager report (Uber Fleet Report page)',
    'snippet'      => 'Snippet: text the system adds to other messages',
];

/**
 * Snippets: short texts the system adds to client messages (and the booking view) when a booking
 * needs them. Stored in whatsapp_templates (placement 'snippet', template_key as below) and edited
 * under WhatsApp Messages, with an Afrikaans version that falls back to English when empty.
 * The code only decides WHEN a snippet is used; the wording always comes from the stored text.
 * Rows are added by migration 20261130_2300_whatsapp_snippets.sql.
 */
const WHATSAPP_SNIPPETS = [
    'airport_pickup_notice' => [
        'appears_in' => 'Cape Town Airport pickups: booking messages, combined message, booking view and the hint on Add / Edit Booking',
        'variables'  => [],
    ],
    'after_hours_notice' => [
        'appears_in' => 'After-hours trips: booking messages, combined message and booking view',
        'variables'  => [
            'amount' => "The booking's after-hours charge without the R, e.g. 75.00 (type the R in front yourself)",
        ],
    ],
    'return_trip_line' => [
        'appears_in' => 'Same-day round trips with a return time: {return_trip} in booking messages, and the combined message',
        'variables'  => [
            'time'  => 'Return pick-up time (HH:MM)',
            'place' => 'Where the return starts from (the trip destination)',
        ],
    ],
    'return_trip_tbc_line' => [
        'appears_in' => 'Same-day round trips without a return time yet: {return_trip} in booking messages, and the combined message',
        'variables'  => [
            'place' => 'Where the return starts from (the trip destination)',
        ],
    ],
    'google_review_link' => [
        'appears_in' => 'Review request: {google_review_link}. Leave empty to leave its line out',
        'variables'  => [],
        'is_link'    => true,
    ],
    'facebook_review_link' => [
        'appears_in' => 'Review request: {facebook_review_link}. Leave empty to leave its line out',
        'variables'  => [],
        'is_link'    => true,
    ],
];

/** The message asking a client for a review (migration 20261224_1930_whatsapp_review_request.sql). */
const WHATSAPP_REVIEW_KEY = 'review_request';

/** Months after a review request was sent before the popup offers it to the same client again. */
const WHATSAPP_REVIEW_REPEAT_MONTHS = 6;

/**
 * Fixed words in the layout of the combined bookings message ({trips}). Not editable in the
 * intranet; change them here. A word missing from 'af' is sent in English.
 * Used by: whatsAppFixedWord()
 */
const WHATSAPP_FIXED_WORDS = [
    'en' => [
        'at'   => 'at',
        'paid' => '✅ Prepaid',
    ],
    'af' => [
        'at'   => 'om',
        'paid' => '✅ Vooruitbetaal',
    ],
];

/**
 * Languages a message can be sent in. English is the default; a message with no
 * Afrikaans text is sent in English.
 */
const WHATSAPP_LANGUAGES = [
    'en' => 'English',
    'af' => 'Afrikaans',
];

/**
 * Normalise a stored language value: 'af' stays 'af', anything else is English.
 * Used by: the message builders below, modules/Bookings/view.php
 */
function normalizeWhatsAppLanguage($language): string
{
    return $language === 'af' ? 'af' : 'en';
}

/**
 * Two-way language sync: ticking Afrikaans on a booking also makes the client Afrikaans.
 * Only ticking updates the client; a booking saved in English never changes the client.
 * Used by: modules/Bookings/api/index.php (add and update)
 */
function syncClientLanguageFromBooking(PDO $pdo, int $contactId, string $bookingLanguage): void
{
    if ($contactId <= 0 || normalizeWhatsAppLanguage($bookingLanguage) !== 'af') {
        return;
    }
    $stmt = $pdo->prepare("UPDATE contacts SET language = 'af' WHERE id = ? AND language <> 'af'");
    $stmt->execute([$contactId]);
    if ($stmt->rowCount() > 0) {
        logInfo('CLIENT', 'Client set to Afrikaans from a booking', ['client_id' => $contactId]);
    }
}

/**
 * The text of a template for a language: the Afrikaans text when asked for Afrikaans and
 * one has been written, otherwise the English text.
 * Used by: renderWhatsAppTemplateByKey(), getWhatsAppClientMessages(), modules/Bookings/view.php
 *
 * @param array $template  A whatsapp_templates row
 */
function getWhatsAppTemplateBody(array $template, string $language): string
{
    if (normalizeWhatsAppLanguage($language) === 'af' && trim((string) ($template['body_af'] ?? '')) !== '') {
        return $template['body_af'];
    }
    return $template['body'];
}

/**
 * Placeholders that only need the client (usable from the Clients pages).
 * Used by: getWhatsAppVariables(), isClientLevelWhatsAppBody()
 *
 * @return array<string,string> name => description
 */
function getWhatsAppClientVariables(): array
{
    return [
        'client_name'     => 'Client name',
        'client_phone'    => 'Client phone number as saved',
        'business_owner'  => 'Business owner name (config)',
        'business_name'   => 'Business name (config)',
        'payment_details' => 'Bank / EFT details (Services → System Variables → Invoice Payment Details)',
        'google_review_link'   => 'The Google review link snippet (its line drops out when the snippet is empty)',
        'facebook_review_link' => 'The Facebook review link snippet (its line drops out when the snippet is empty)',
    ];
}

/**
 * Placeholders available for booking-based templates.
 * Used by: getWhatsAppVariables()
 *
 * @return array<string,string> name => description
 */
function getWhatsAppBookingVariables(): array
{
    return getWhatsAppClientVariables() + [
        'date'               => 'Trip date (dd/mm/yy)',
        'time'               => 'Trip start time (HH:MM)',
        'pickup'             => 'Pickup location',
        'destination'        => 'Destination',
        'cost'               => 'Cost with R, e.g. R350.00 (empty when the cost is 0)',
        'trip_cost'          => 'Cost with R, always filled, e.g. R0.00',
        'payment_received'   => 'Filled when the booking is prepaid (use with {if})',
        'flight_number'      => 'Flight number',
        'flightradar_url'    => 'Flightradar24 tracking link for the flight number',
        'return_trip'        => 'Same-day round trip only: the return pick-up line, e.g. Return pick-up at 16:30 from Franschhoek. Empty for other bookings, so its line drops out. Put it above the cost line',
        'notes'              => 'Booking notes including the airport / after-hours notices',
        'passenger_name'     => 'Passenger name (empty when same as the client)',
        'passenger_phone'    => 'Passenger phone (empty when there is no separate passenger)',
        'driver_name'        => 'Allocated driver name',
        'driver_phone'       => 'Allocated driver phone',
        'is_update'          => 'Filled when the booking has been edited since it was created (use with {if})',
        'updated_at'         => 'Last edited date and time (only for an edited booking)',
        'created_at'         => 'Created date and time (only for a booking that was not edited)',
        'driver_notes'       => 'Driver notes',
        'waze_pickup'        => 'Waze link to the pickup',
        'waze_destination'   => 'Waze link to the destination',
        'payment_method'     => 'Payment method: Cash, EFT or Card',
        'is_eft'             => 'Filled for EFT bookings only (use with {if})',
        'is_card'            => 'Filled for card bookings only (use with {if})',
        'paid_to_apex'       => 'Filled when the client pays into the Apex bank account: EFT or card (use with {if})',
        'no_booking_fee'     => 'Filled when no booking fee applies (use with {if})',
        'has_booking_fee'    => 'Filled when a booking fee applies (use with {if})',
        'booking_fee'        => 'Apex booking fee with R',
        'settlement_amount'  => 'Amount owed between Apex and the driver, with R',
    ];
}

/**
 * Placeholders available for prebooking reminders.
 * Used by: getWhatsAppVariables()
 *
 * @return array<string,string> name => description
 */
function getWhatsAppPrebookingVariables(): array
{
    return [
        'client_name'     => 'Client name',
        'date'            => 'Trip date (dd/mm/yy)',
        'time'            => 'Trip start time, or TBC',
        'pickup'          => 'Pickup location, or TBC',
        'destination'     => 'Destination, or TBC',
        'cost'            => 'Cost with R, or TBC',
        'notes'           => 'Prebooking notes',
        'passenger_name'  => 'Passenger name (empty when same as the client)',
        'passenger_phone' => 'Passenger phone (empty when there is no separate passenger)',
        'business_owner'  => 'Business owner name (config)',
        'business_name'   => 'Business name (config)',
    ];
}

/**
 * Placeholders available for the combined bookings message (several bookings of one client).
 * Used by: getWhatsAppVariables()
 *
 * @return array<string,string> name => description
 */
function getWhatsAppGroupVariables(): array
{
    return getWhatsAppClientVariables() + [
        'trips'            => 'One block per trip, in date and time order: date, route, flight, cost, "Prepaid" (only when some, not all, trips are paid), the notes typed on the booking followed by the airport / after-hours notices, and the passenger / driver when they differ between trips (layout is fixed)',
        'booking_count'    => 'Number of bookings in the message',
        'cost_total'       => 'Total of all the trips with R, e.g. R1,100.00 (empty when no trip has a cost)',
        'passenger_name'   => 'Passenger name. Only filled when every trip has the same passenger (other than the client); otherwise each trip shows its own in {trips}',
        'passenger_phone'  => 'Passenger phone. Filled together with the passenger name',
        'payment_received' => 'Filled when every trip has been paid (use with {if}). When only some are paid, each paid trip shows a "Prepaid" line in {trips} instead',
        'driver_name'      => 'Driver name. Only filled when every trip has the same driver; otherwise each trip shows its own in {trips}',
        'driver_phone'     => 'Driver phone. Filled together with the driver name',
    ];
}

/**
 * Placeholders for the combined bookings message to the driver (placement 'driver_group'): several
 * bookings of one client, all with the same driver and the same payment method.
 * Used by: getWhatsAppVariables()
 *
 * @return array<string,string> name => description
 */
function getWhatsAppDriverGroupVariables(): array
{
    return [
        'driver_name'       => 'Driver name',
        'driver_phone'      => 'Driver phone',
        'client_name'       => 'Client name',
        'client_phone'      => 'Client phone number as saved',
        'trips'             => "One block per trip, in date and time order: date, route, flight and tracking link, the trip's cost, the notes the client gets (booking notes, airport / after-hours notices) and the driver notes, plus the passenger when they differ between trips (layout is fixed)",
        'booking_count'     => 'Number of bookings in the message',
        'cost_total'        => 'Total of all the trips with R, e.g. R1,750.00',
        'passenger_name'    => 'Passenger name. Only filled when every trip has the same passenger (other than the client); otherwise each trip shows its own in {trips}',
        'passenger_phone'   => 'Passenger phone. Filled together with the passenger name',
        'payment_method'    => 'Payment method of the bookings (Cash, EFT or Card)',
        'paid_to_apex'      => 'Filled when the client pays Apex (EFT or Card), for {if}',
        'no_booking_fee'    => 'Filled when there is no booking fee, for {if}',
        'has_booking_fee'   => 'Filled when there is a booking fee, for {if}',
        'booking_fee'       => 'Booking fee of all the trips together, with R',
        'settlement_amount' => 'What the driver owes Apex (cash) or gets from Apex (EFT / Card) for all the trips together, with R',
        'business_owner'    => 'Business owner name (config)',
        'business_name'     => 'Business name (config)',
    ];
}

/**
 * Placeholders for the Uber fleet manager report (placement 'uber_report').
 * Used by: getWhatsAppVariables(), buildUberReportMessageVars()
 *
 * @return array<string,string> name => description
 */
function getWhatsAppUberReportVariables(): array
{
    return [
        'week'           => 'The Uber week, e.g. 09 Nov 2026 – 15 Nov 2026',
        'brought_forward' => "Balance brought forward from last week, with (behind) or (ahead). Empty when there is no earlier balance",
        'card_income'    => 'Uber card income for the week, e.g. R2,500.00',
        'car_rental'     => 'Car rental for the week',
        'fines'          => 'Fines for the week',
        'repairs_paid'   => 'All vehicle repair payments made this week',
        'repairs_detail' => 'Each repair with its original cost, every payment made with its date, and what is still due, plus repair costs not linked to a repair. Empty when nothing is owing and nothing was paid',
        'repairs_owing'  => 'Total of all vehicle repairs still due at the end of that week. Empty when there is only one repair (its own Still due line is the total) or nothing is owing',
        'net'            => 'Net for the week (card income less rental, fines and repairs). A minus sign means a loss',
        'paid_in'        => 'Total paid in for the week',
        'balance'        => 'Running balance after this week, with (behind) or (ahead). Empty before a starting balance has been set',
        'notes'          => "The week's notes as typed on the Uber entry. Empty when there are none",
        'odo'            => 'Last odometer reading from the fuel log with its date, e.g. 48 210 km (12 Nov 2026)',
        'business_owner' => 'Business owner name (config)',
        'business_name'  => 'Business name (config)',
    ];
}

/**
 * Allowed placeholders for a template placement. A snippet has its own set, looked up by its key.
 * Used by: validateWhatsAppTemplateBody(), modules/WhatsApp/partials/template_form.php
 *
 * @param string $key  The template_key; only needed for snippets
 * @return array<string,string> name => description
 */
function getWhatsAppVariables(string $placement, string $key = ''): array
{
    if ($placement === 'snippet') {
        return WHATSAPP_SNIPPETS[$key]['variables'] ?? [];
    }
    if ($placement === 'prebooking') {
        return getWhatsAppPrebookingVariables();
    }
    if ($placement === 'booking_group') {
        return getWhatsAppGroupVariables();
    }
    if ($placement === 'driver_group') {
        return getWhatsAppDriverGroupVariables();
    }
    if ($placement === 'uber_report') {
        return getWhatsAppUberReportVariables();
    }
    return getWhatsAppBookingVariables();
}

/**
 * True when a value counts as "filled" for {if} blocks and line dropping.
 */
function whatsAppValueFilled(array $vars, string $name): bool
{
    return isset($vars[$name]) && trim((string) $vars[$name]) !== '';
}

/**
 * Fill a template body with values. See the syntax notes at the top of this file.
 * Used by: renderWhatsAppTemplateByKey(), modules/Bookings/view.php, modules/Clients/*
 *
 * @param string               $body
 * @param array<string,string> $vars  placeholder name => value
 */
function renderWhatsAppTemplate(string $body, array $vars): string
{
    $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $body));
    $stack = [];
    $out = [];

    foreach ($lines as $line) {
        $trimmed = trim($line);

        if (preg_match('/^\{if (!?)(\w+)\}$/', $trimmed, $m)) {
            $filled = whatsAppValueFilled($vars, $m[2]);
            $stack[] = ['cond' => $m[1] === '!' ? !$filled : $filled, 'else' => false];
            continue;
        }
        if ($trimmed === '{else}') {
            if ($stack) {
                $stack[count($stack) - 1]['else'] = true;
            }
            continue;
        }
        if ($trimmed === '{/if}') {
            array_pop($stack);
            continue;
        }

        $active = true;
        foreach ($stack as $level) {
            if ($level['cond'] === $level['else']) {
                $active = false;
                break;
            }
        }
        if (!$active) {
            continue;
        }

        $dropLine = false;
        $rendered = preg_replace_callback('/\{(\w+)\}/', function ($m) use ($vars, &$dropLine) {
            $value = isset($vars[$m[1]]) ? (string) $vars[$m[1]] : '';
            if (trim($value) === '') {
                $dropLine = true;
                return '';
            }
            return $value;
        }, $line);

        if (!$dropLine) {
            $out[] = $rendered;
        }
    }

    $text = preg_replace("/\n{3,}/", "\n\n", implode("\n", $out));
    return trim($text);
}

/**
 * Names used in a template body (placeholders and {if} conditions).
 *
 * @return string[]
 */
function getWhatsAppBodyVariables(string $body): array
{
    preg_match_all('/\{(?:if\s+!?)?(\w+)\}/', $body, $matches);
    $names = array_diff($matches[1], ['else', 'if']);
    return array_values(array_unique($names));
}

/**
 * Placeholders in the body that need a booking, so a message using them cannot be sent from the
 * Clients pages. Empty when the body only uses client placeholders.
 * Used by: isClientLevelWhatsAppBody(), modules/WhatsApp/api/index.php (save)
 *
 * @return string[]
 */
function getWhatsAppNonClientPlaceholders(string $body): array
{
    return array_values(array_diff(getWhatsAppBodyVariables($body), array_keys(getWhatsAppClientVariables())));
}

/**
 * True when every placeholder in the body only needs the client (no booking involved).
 * Used by: getWhatsAppClientMenuTemplates() (until migration 20261201_1300 has run)
 */
function isClientLevelWhatsAppBody(string $body): bool
{
    return empty(getWhatsAppNonClientPlaceholders($body));
}

/**
 * Check a template body before saving it.
 * Used by: modules/WhatsApp/api/index.php
 *
 * @param string $key  The template_key; only needed for snippets (each has its own placeholders)
 * @return string|null  Error message, or null when the body is fine
 */
function validateWhatsAppTemplateBody(string $body, string $placement, string $key = ''): ?string
{
    $allowed = getWhatsAppVariables($placement, $key);
    $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $body));
    $stack = [];

    foreach ($lines as $index => $line) {
        $lineNo = $index + 1;
        $trimmed = trim($line);

        if (preg_match('/^\{if (!?)(\w+)\}$/', $trimmed, $m)) {
            if (!isset($allowed[$m[2]])) {
                return 'Line ' . $lineNo . ': unknown name {' . $m[2] . '} in {if}.';
            }
            $stack[] = false;
            continue;
        }
        if ($trimmed === '{else}') {
            if (!$stack) {
                return 'Line ' . $lineNo . ': {else} without a matching {if}.';
            }
            if ($stack[count($stack) - 1]) {
                return 'Line ' . $lineNo . ': an {if} block can only have one {else}.';
            }
            $stack[count($stack) - 1] = true;
            continue;
        }
        if ($trimmed === '{/if}') {
            if (!$stack) {
                return 'Line ' . $lineNo . ': {/if} without a matching {if}.';
            }
            array_pop($stack);
            continue;
        }
        if (preg_match('/\{(if\s|else\}|\/if\})/', $line)) {
            return 'Line ' . $lineNo . ': {if ...}, {else} and {/if} must each be on a line of their own.';
        }

        preg_match_all('/\{(\w+)\}/', $line, $matches);
        foreach ($matches[1] as $name) {
            if (!isset($allowed[$name])) {
                return 'Line ' . $lineNo . ': unknown placeholder {' . $name . '}.';
            }
        }
    }

    if ($stack) {
        return 'Missing {/if}: an {if} block is not closed.';
    }
    return null;
}

// --- Template storage ---

/**
 * One template by its key, or null when it does not exist.
 * Used by: renderWhatsAppTemplateByKey()
 */
function getWhatsAppTemplate(PDO $pdo, string $key): ?array
{
    $stmt = $pdo->prepare("SELECT * FROM whatsapp_templates WHERE template_key = ?");
    $stmt->execute([$key]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * One template by its id, or null when it does not exist.
 * Used by: modules/WhatsApp/edit.php, modules/WhatsApp/api/index.php
 */
function getWhatsAppTemplateById(PDO $pdo, int $id): ?array
{
    if ($id <= 0) {
        return null;
    }
    $stmt = $pdo->prepare("SELECT * FROM whatsapp_templates WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Every template, in menu order.
 * Used by: modules/WhatsApp/index.php
 */
function getWhatsAppTemplates(PDO $pdo): array
{
    $stmt = $pdo->query("SELECT * FROM whatsapp_templates ORDER BY sort_order ASC, label ASC");
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Active templates that appear in the WhatsApp menu and are sent to the client (recipient 'client').
 * Passenger templates are not included: see getWhatsAppPassengerTemplates(). Returns [] (and logs)
 * when the table is missing, so pages still load before the migration has been run. Before the
 * recipient column exists (migration 20261112_1640) every template is a client template.
 * Used by: modules/Bookings/view.php, modules/Bookings/api/index.php, modules/Clients/*
 */
function getWhatsAppMenuTemplates(PDO $pdo): array
{
    try {
        $stmt = $pdo->query("SELECT * FROM whatsapp_templates WHERE placement = 'booking_menu' AND recipient = 'client' AND active = 1 ORDER BY sort_order ASC, label ASC");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        try {
            $stmt = $pdo->query("SELECT * FROM whatsapp_templates WHERE placement = 'booking_menu' AND active = 1 ORDER BY sort_order ASC, label ASC");
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e2) {
            logError('WHATSAPP', 'Failed to load WhatsApp menu templates', ['error' => $e2->getMessage()]);
            return [];
        }
    }
}

/**
 * Active templates that are sent to a booking's passenger (recipient 'passenger'). Returns []
 * before the recipient column exists (migration 20261112_1640), which is a normal state, so
 * nothing is logged.
 * Used by: getWhatsAppPassengerMessages()
 */
function getWhatsAppPassengerTemplates(PDO $pdo): array
{
    try {
        $stmt = $pdo->query("SELECT * FROM whatsapp_templates WHERE placement = 'booking_menu' AND recipient = 'passenger' AND active = 1 ORDER BY sort_order ASC, label ASC");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];
    }
}

/**
 * The passenger messages for one booking, filled in and ready for renderWhatsAppMenu(). Always
 * English (passenger messages have no Afrikaans version yet, and the booking language is the
 * client's). Returns [] when the booking has no separate passenger (none given, or the passenger
 * is the client) or the passenger has no usable WhatsApp number, so the menu never offers a
 * message it cannot send.
 * Each message carries its own 'phone' (the passenger's WhatsApp number) and a 'section' heading.
 * The last entry is always a blank message to the passenger ('blank' => true, no text), so the
 * "To passenger" section is available even when no passenger template is switched on.
 * Used by: modules/Bookings/view.php, modules/Bookings/api/index.php (bookings list)
 *
 * @param array $booking  Booking row with client_name, passenger_name / passenger_phone and the
 *                        fields buildBookingMessageVars() reads
 * @return array<int,array{key:string,label:string,text:string,phone:string,section:string,blank?:bool}>
 */
function getWhatsAppPassengerMessages(PDO $pdo, array $booking, ?array $templates = null): array
{
    $vars = buildBookingMessageVars($pdo, array_merge($booking, ['language' => 'en']));
    if ($vars['passenger_name'] === '') {
        return [];
    }
    $waPhone = formatPhoneNumberForWhatsApp($vars['passenger_phone']);
    if ($waPhone === '') {
        return [];
    }

    $messages = [];
    foreach ($templates ?? getWhatsAppPassengerTemplates($pdo) as $template) {
        $messages[] = [
            'key'     => $template['template_key'],
            'label'   => $template['label'],
            'text'    => renderWhatsAppTemplate(getWhatsAppTemplateBody($template, 'en'), $vars),
            'phone'   => $waPhone,
            'section' => 'To passenger',
        ];
    }
    $messages[] = [
        'key'     => 'message',
        'label'   => 'Blank message',
        'text'    => '',
        'phone'   => $waPhone,
        'section' => 'To passenger',
        'blank'   => true,
    ];
    return $messages;
}

/** Menu label of the tomorrow reminder, to the client and to the passenger. */
const WHATSAPP_TOMORROW_REMINDER_LABEL = '⏰ Tomorrow reminder';

/**
 * True when the booking's trip is tomorrow (TIME_ZONE) and it is not done yet.
 * Used by: addWhatsAppTomorrowReminders()
 */
function isWhatsAppTomorrowBooking(array $booking): bool
{
    if (($booking['status'] ?? '') === 'completed' || empty($booking['trip_date'])) {
        return false;
    }
    $tomorrow = (new DateTime('tomorrow', new DateTimeZone(TIME_ZONE)))->format('Y-m-d');
    return substr((string) $booking['trip_date'], 0, 10) === $tomorrow;
}

/**
 * The active passenger reminder template (placement 'evening', recipient 'passenger'), loaded once
 * per request. Null before migration 20261208_1700 has run, or when it is switched off.
 * Used by: addWhatsAppTomorrowReminders()
 */
function getWhatsAppPassengerReminderTemplate(PDO $pdo): ?array
{
    static $loaded = false;
    static $template = null;
    if (!$loaded) {
        $loaded = true;
        try {
            $stmt = $pdo->query("SELECT * FROM whatsapp_templates WHERE template_key = 'passenger_reminder' AND active = 1");
            $template = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (PDOException $e) {
            $template = null;
        }
    }
    return $template;
}

/**
 * Adds the "Tomorrow reminder" items to a booking's WhatsApp menu when its trip is tomorrow:
 * - to the client at the top: the evening confirmation (same text as the dashboard's Tomorrow's
 *   Confirmations, in the booking's language). Sending it marks the booking confirmed
 *   (assets/js/whatsapp-menu.js, 'confirm'), and it shows when it was last sent today.
 * - to the passenger first in the "To passenger" section: the passenger_reminder template
 *   (English). Only when $messages already has that section, i.e. a separate passenger with a number.
 * Other days return $messages unchanged.
 * Used by: modules/Bookings/view.php, modules/Bookings/api/index.php (bookings list), modules/Clients/bookings.php
 *
 * @param array $booking   Booking row (b.*) with client_name, pickup_location / destination resolved
 *                         for was_swapped and, if allocated, driver_name / driver_phone
 * @param array $messages  The menu messages: getWhatsAppBookingMessages() then getWhatsAppPassengerMessages()
 */
function addWhatsAppTomorrowReminders(PDO $pdo, array $booking, array $messages): array
{
    if (!isWhatsAppTomorrowBooking($booking)) {
        return $messages;
    }

    $clientText = createEveningConfirmationMessage($pdo, $booking);
    if (trim($clientText) !== '') {
        $note = '';
        $confirmedAt = (string) ($booking['last_confirmed_at'] ?? '');
        $today = (new DateTime('now', new DateTimeZone(TIME_ZONE)))->format('Y-m-d');
        if ($confirmedAt !== '' && substr($confirmedAt, 0, 10) === $today) {
            $note = '✅ sent today ' . substr($confirmedAt, 11, 5);
        }
        array_unshift($messages, [
            'key'     => 'evening_confirmation',
            'label'   => WHATSAPP_TOMORROW_REMINDER_LABEL,
            'text'    => $clientText,
            'confirm' => true,
            'note'    => $note,
        ]);
    }

    $template = getWhatsAppPassengerReminderTemplate($pdo);
    if ($template !== null) {
        foreach ($messages as $i => $m) {
            if (($m['section'] ?? '') === 'To passenger') {
                $vars = buildBookingMessageVars($pdo, array_merge($booking, ['language' => 'en']));
                $text = renderWhatsAppTemplate(getWhatsAppTemplateBody($template, 'en'), $vars);
                if (trim($text) !== '') {
                    array_splice($messages, $i, 0, [[
                        'key'     => 'passenger_reminder',
                        'label'   => WHATSAPP_TOMORROW_REMINDER_LABEL,
                        'text'    => $text,
                        'phone'   => $m['phone'],
                        'section' => 'To passenger',
                    ]]);
                }
                break;
            }
        }
    }

    return $messages;
}

/**
 * Every booking-menu message filled in for one booking, in the booking's language, ready for
 * renderWhatsAppMenu(). Includes the client-level ones (bank details, pickup message, ...).
 * Used by: modules/Bookings/view.php, modules/Bookings/api/index.php (bookings list), modules/Clients/bookings.php
 *
 * @param array      $booking   Booking row (bookings.language) with client_name, client_phone,
 *                              pickup_location, destination and, if allocated, driver_name / driver_phone
 * @param array|null $templates Already-loaded getWhatsAppMenuTemplates() result, so a list of
 *                              bookings loads the templates once instead of once per booking
 * @return array<int,array{key:string,label:string,text:string}>
 */
function getWhatsAppBookingMessages(PDO $pdo, array $booking, ?array $templates = null): array
{
    $vars = buildBookingMessageVars($pdo, $booking);
    $language = normalizeWhatsAppLanguage($booking['language'] ?? 'en');
    $messages = [];
    foreach ($templates ?? getWhatsAppMenuTemplates($pdo) as $template) {
        if ($template['template_key'] === WHATSAPP_REVIEW_KEY && !hasWhatsAppReviewLink($vars)) {
            continue; // no link filled in yet: nothing to ask with
        }
        $messages[] = [
            'key'   => $template['template_key'],
            'label' => $template['label'],
            'text'  => renderWhatsAppTemplate(getWhatsAppTemplateBody($template, $language), $vars),
        ];
    }
    return $messages;
}

/**
 * Menu templates ticked "Also show on the Clients pages" (show_on_clients). Saving checks that
 * such a message only uses client placeholders. Until migration 20261201_1300 adds the column,
 * the old rule applies: every message that only uses client placeholders.
 * Used by: modules/Clients/api/index.php
 */
function getWhatsAppClientMenuTemplates(PDO $pdo): array
{
    return array_values(array_filter(
        getWhatsAppMenuTemplates($pdo),
        fn($tpl) => array_key_exists('show_on_clients', $tpl)
            ? !empty($tpl['show_on_clients'])
            : isClientLevelWhatsAppBody($tpl['body'])
    ));
}

/**
 * Where a message shows, for the WhatsApp Messages list.
 * Used by: modules/WhatsApp/index.php
 */
function getWhatsAppShowsIn(array $tpl): string
{
    if ($tpl['placement'] !== 'booking_menu') {
        return WHATSAPP_PLACEMENTS[$tpl['placement']] ?? $tpl['placement'];
    }
    if (($tpl['recipient'] ?? 'client') === 'passenger') {
        return 'Booking page (to passenger)';
    }
    $onClients = array_key_exists('show_on_clients', $tpl)
        ? !empty($tpl['show_on_clients'])
        : isClientLevelWhatsAppBody($tpl['body']);
    return $onClients ? 'Booking and Clients pages' : 'Booking page';
}

/**
 * Render a stored template by key, in the given language. Logs and returns '' when it
 * cannot be found.
 * Used by: createWhatsAppMessage() and the other message builders below
 */
function renderWhatsAppTemplateByKey(PDO $pdo, string $key, array $vars, string $language = 'en'): string
{
    try {
        $template = getWhatsAppTemplate($pdo, $key);
    } catch (PDOException $e) {
        logError('WHATSAPP', 'Failed to load WhatsApp template', ['key' => $key, 'error' => $e->getMessage()]);
        return '';
    }
    if ($template === null) {
        logError('WHATSAPP', 'WhatsApp template not found', ['key' => $key]);
        return '';
    }
    return renderWhatsAppTemplate(getWhatsAppTemplateBody($template, $language), $vars);
}

/**
 * A unique template_key for a new custom template, built from its label.
 * Used by: modules/WhatsApp/api/index.php
 */
function generateWhatsAppTemplateKey(PDO $pdo, string $label): string
{
    $slug = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '_', $label), '_'));
    $base = substr('custom_' . ($slug !== '' ? $slug : 'template'), 0, 44);
    $key = $base;
    $suffix = 2;
    while (getWhatsAppTemplate($pdo, $key) !== null) {
        $key = $base . '_' . $suffix++;
    }
    return $key;
}

/**
 * True for messages that never go to a client, so they have no Afrikaans text.
 * Used by: whatsAppListAfrikaansStatus(), modules/WhatsApp/api/index.php, modules/WhatsApp/partials/template_form.php
 */
function isWhatsAppEnglishOnlyPlacement(string $placement): bool
{
    return in_array($placement, ['driver', 'driver_group', 'uber_report'], true);
}

/**
 * True for a snippet that holds a web address instead of text: it may be empty, must otherwise be a
 * full link, and has no Afrikaans version.
 * Used by: whatsAppListAfrikaansStatus(), modules/WhatsApp/api/index.php, modules/WhatsApp/partials/template_form.php
 */
function isWhatsAppLinkSnippet(string $key): bool
{
    return !empty(WHATSAPP_SNIPPETS[$key]['is_link']);
}

/**
 * Afrikaans column text: English-only messages (driver, Uber report, to passenger) say so; the rest
 * show whether an Afrikaans text is saved (without one, the English is sent).
 * Used by: modules/WhatsApp/index.php
 */
function whatsAppListAfrikaansStatus(array $tpl): string
{
    if ($tpl['placement'] === 'snippet' && isWhatsAppLinkSnippet((string) $tpl['template_key'])) {
        return '—';
    }
    if (isWhatsAppEnglishOnlyPlacement($tpl['placement']) || ($tpl['recipient'] ?? 'client') === 'passenger') {
        return 'English only';
    }
    return trim((string) ($tpl['body_af'] ?? '')) !== '' ? '✅' : 'Sends English';
}

// --- Preview ---

/** Sample values for previewing snippets (they do not depend on one booking). */
const WHATSAPP_SNIPPET_PREVIEW_VALUES = [
    'amount' => '75.00',
    'time'   => '16:30',
    'place'  => 'Franschhoek',
];

/**
 * True when the edit form can preview this kind of message. Prebooking reminders and the Uber
 * report are built from other pages, so they cannot be previewed from a booking.
 * Used by: modules/WhatsApp/partials/template_form.php, buildWhatsAppPreviewVars()
 */
function canPreviewWhatsAppPlacement(string $placement): bool
{
    return in_array($placement, ['booking_menu', 'evening', 'driver', 'driver_group', 'booking_group', 'snippet'], true);
}

/**
 * The placeholder values to preview a message with, in one language. Snippets use
 * WHATSAPP_SNIPPET_PREVIEW_VALUES; the rest are filled from the booking, the same way the real
 * message is built. Returns null when the placement cannot be previewed or needs a booking that
 * is missing.
 * Used by: modules/WhatsApp/api/index.php (preview)
 *
 * @param array|null $booking  From getBookingById(), with pickup_location / destination already
 *                             resolved for was_swapped
 */
function buildWhatsAppPreviewVars(PDO $pdo, string $placement, ?array $booking, string $language): ?array
{
    if (!canPreviewWhatsAppPlacement($placement)) {
        return null;
    }
    if ($placement === 'snippet') {
        return WHATSAPP_SNIPPET_PREVIEW_VALUES;
    }
    if ($booking === null) {
        return null;
    }

    $booking['language'] = normalizeWhatsAppLanguage($language);
    if ($placement === 'driver') {
        $vars = buildBookingMessageVars($pdo, buildDriverLegBooking($booking));
        if ($vars['driver_name'] === '') {
            $vars['driver_name'] = 'Driver';
        }
        return $vars;
    }
    if ($placement === 'driver_group') {
        $vars = buildDriverGroupMessageVars($pdo, (string) ($booking['client_name'] ?? ''), (string) ($booking['client_phone'] ?? ''), [$booking]);
        if ($vars['driver_name'] === '') {
            $vars['driver_name'] = 'Driver';
        }
        return $vars;
    }
    if ($placement === 'booking_group') {
        return buildGroupMessageVars($pdo, (string) ($booking['client_name'] ?? ''), (string) ($booking['client_phone'] ?? ''), [$booking], $booking['language']);
    }
    return buildBookingMessageVars($pdo, $booking);
}

// --- Export for live ---

/**
 * A migration that makes another database's messages and snippets exactly like this database's:
 * every row is inserted, or updated when its template_key already exists (name, recipient,
 * Clients pages, English and Afrikaans text, menu on/off, order). Placement and built-in stay as
 * they are on an existing row. Your own messages that are not in this database are deleted there;
 * built-in messages and snippets are never deleted. Running it twice changes nothing.
 * Used by: modules/WhatsApp/api/index.php (export)
 */
function buildWhatsAppExportSql(PDO $pdo): string
{
    $rows = $pdo->query("SELECT * FROM whatsapp_templates ORDER BY placement ASC, sort_order ASC, template_key ASC")->fetchAll(PDO::FETCH_ASSOC);
    $q = fn($v) => $v === null ? 'NULL' : $pdo->quote((string) $v);
    $now = (new DateTime('now', new DateTimeZone(TIME_ZONE)))->format('Y-m-d H:i');

    $sql = "-- WhatsApp messages and snippets exported from " . (defined('APP_ENV') ? APP_ENV : 'dev') . " on {$now} (" . count($rows) . " rows).\n"
        . "-- Made by the \"Export messages for live\" button on WhatsApp Messages. Do not edit this file.\n"
        . "-- Inserts or updates every message by its key; deletes your own messages that were deleted there.\n"
        . "-- Safe to run more than once.\n";

    $keys = [];
    foreach ($rows as $r) {
        $keys[] = $q($r['template_key']);
        $sql .= "\nINSERT INTO whatsapp_templates (template_key, label, placement, recipient, show_on_clients, body, body_af, active, sort_order, is_builtin)\n"
            . "VALUES (" . implode(', ', [
                $q($r['template_key']),
                $q($r['label']),
                $q($r['placement']),
                $q($r['recipient'] ?? 'client'),
                (int) ($r['show_on_clients'] ?? 0),
                $q($r['body']),
                $q($r['body_af']),
                (int) $r['active'],
                (int) $r['sort_order'],
                (int) $r['is_builtin'],
            ]) . ")\n"
            . "ON DUPLICATE KEY UPDATE label = VALUES(label), recipient = VALUES(recipient), show_on_clients = VALUES(show_on_clients),\n"
            . "    body = VALUES(body), body_af = VALUES(body_af), active = VALUES(active), sort_order = VALUES(sort_order);\n";
    }

    if ($keys) {
        $sql .= "\nDELETE FROM whatsapp_templates\nWHERE is_builtin = 0 AND placement = 'booking_menu'\n"
            . "  AND template_key NOT IN (" . implode(', ', $keys) . ");\n";
    }
    return $sql;
}

// --- Snippets and fixed words ---

/**
 * Every snippet row, keyed by template_key, loaded once per request. Returns [] (and logs) when the
 * table cannot be read.
 * Used by: renderWhatsAppSnippet()
 *
 * @return array<string,array>
 */
function getWhatsAppSnippetRows(PDO $pdo): array
{
    static $rows = null;
    if ($rows === null) {
        $rows = [];
        try {
            $stmt = $pdo->query("SELECT * FROM whatsapp_templates WHERE placement = 'snippet'");
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $rows[$row['template_key']] = $row;
            }
        } catch (PDOException $e) {
            logError('WHATSAPP', 'Failed to load WhatsApp snippets', ['error' => $e->getMessage()]);
        }
    }
    return $rows;
}

/**
 * A snippet filled in with its values, in the given language (Afrikaans falls back to English when
 * it has no Afrikaans text). Returns '' and logs once when the snippet does not exist yet: run
 * migration 20261130_2300_whatsapp_snippets.sql under Services → Database Updates.
 * Used by: appendAirportPickupNotice(), appendAfterHoursNotice(), buildSameDayReturnLine(),
 *          modules/Bookings/add.php, modules/Bookings/edit.php
 *
 * @param string               $key   A key of WHATSAPP_SNIPPETS
 * @param array<string,string> $vars  placeholder name => value
 */
function renderWhatsAppSnippet(PDO $pdo, string $key, array $vars = [], string $language = 'en'): string
{
    static $missingLogged = [];
    $rows = getWhatsAppSnippetRows($pdo);
    if (!isset($rows[$key])) {
        if (!isset($missingLogged[$key])) {
            $missingLogged[$key] = true;
            logError('WHATSAPP', 'WhatsApp snippet not found. Run the pending updates under Services → Database Updates.', ['key' => $key]);
        }
        return '';
    }
    return renderWhatsAppTemplate(getWhatsAppTemplateBody($rows[$key], $language), $vars);
}

/**
 * A fixed layout word of the combined bookings message, in the given language. Falls back to
 * English when the word has no Afrikaans version.
 * Used by: buildWhatsAppTripsText()
 *
 * @param string $word  A key of WHATSAPP_FIXED_WORDS['en']
 */
function whatsAppFixedWord(string $word, string $language = 'en'): string
{
    $language = normalizeWhatsAppLanguage($language);
    return WHATSAPP_FIXED_WORDS[$language][$word] ?? WHATSAPP_FIXED_WORDS['en'][$word] ?? '';
}

/**
 * Returns booking notes with the Cape Town Airport pickup snippet (airport_pickup_notice) on a line
 * of its own, when the effective pickup is the Cape Town Airport pickup (isAirportPickupLocation()).
 * Computed at display time only, never written into bookings.description. Not added again when the
 * notes already hold the same text.
 * Used by: buildBookingMessageVars(), getWhatsAppTripNoticeLines(), modules/Bookings/view.php
 *
 * @param string      $pickup  Effective pickup location, already resolved for was_swapped
 * @param string|null $notes   Raw stored notes/description text
 * @param string      $lang    'en' (default) or 'af'
 */
function appendAirportPickupNotice(PDO $pdo, string $pickup, ?string $notes, string $lang = 'en'): string
{
    $notes = $notes ?? '';
    if (!isAirportPickupLocation($pickup)) {
        return $notes;
    }

    $notice = renderWhatsAppSnippet($pdo, 'airport_pickup_notice', [], $lang);
    if ($notice === '' || stripos($notes, $notice) !== false) {
        return $notes;
    }
    return trim($notes) === '' ? $notice : rtrim($notes) . "\n" . $notice;
}

/**
 * Returns booking notes with the after-hours snippet (after_hours_notice) on a line of its own,
 * when the booking has an after-hours charge. {amount} is the charge without the R. Computed at
 * display time only, never written into bookings.description. Not added again when the notes
 * already hold the same text.
 * Used by: buildBookingMessageVars(), getWhatsAppTripNoticeLines(), modules/Bookings/view.php
 *
 * @param float|string|null $afterHoursCharge  bookings.after_hours_charge value
 * @param string|null       $notes             Raw stored notes/description text
 * @param string            $lang              'en' (default) or 'af'
 */
function appendAfterHoursNotice(PDO $pdo, $afterHoursCharge, ?string $notes, string $lang = 'en'): string
{
    $notes = $notes ?? '';
    $charge = (float) $afterHoursCharge;
    if ($charge <= 0) {
        return $notes;
    }

    $notice = renderWhatsAppSnippet($pdo, 'after_hours_notice', ['amount' => number_format($charge, 2)], $lang);
    if ($notice === '' || stripos($notes, $notice) !== false) {
        return $notes;
    }
    return trim($notes) === '' ? $notice : rtrim($notes) . "\n" . $notice;
}

/**
 * The {return_trip} line of the booking messages: when the client is collected again on the way back
 * of a same-day round trip. Uses the return_trip_line snippet when the return time is known, and
 * return_trip_tbc_line while it is not. Empty when the booking is not a same-day round trip.
 * Used by: buildBookingMessageVars(), buildWhatsAppTripsText()
 *
 * @param array  $booking  Needs is_same_day_return, return_pickup_time and destination (the place the
 *                         return starts from, already resolved for was_swapped)
 * @param string $lang     'en' (default) or 'af'
 */
function buildSameDayReturnLine(PDO $pdo, array $booking, string $lang = 'en'): string
{
    if (empty($booking['is_same_day_return'])) {
        return '';
    }

    $time = !empty($booking['return_pickup_time']) ? substr((string) $booking['return_pickup_time'], 0, 5) : '';
    $vars = [
        'time'  => $time,
        'place' => trim((string) ($booking['destination'] ?? '')),
    ];
    return renderWhatsAppSnippet($pdo, $time === '' ? 'return_trip_tbc_line' : 'return_trip_line', $vars, $lang);
}

// --- Placeholder values ---

/**
 * Bank / EFT details text (the invoice_payment_details system variable), read once per request.
 */
function getWhatsAppPaymentDetails(PDO $pdo): string
{
    static $details = null;
    if ($details === null) {
        $details = trim((string) getSystemVariable($pdo, 'invoice_payment_details'));
    }
    return $details;
}

/**
 * Values for the client-level placeholders.
 * Used by: buildBookingMessageVars(), getWhatsAppClientMessages()
 *
 * @return array<string,string>
 */
function buildClientMessageVars(PDO $pdo, string $clientName, string $clientPhone = ''): array
{
    return [
        'client_name'     => trim($clientName),
        'client_phone'    => trim($clientPhone),
        'business_owner'  => BUSINESS_OWNER,
        'business_name'   => BUSINESS_NAME,
        'payment_details' => getWhatsAppPaymentDetails($pdo),
    ] + getWhatsAppReviewLinks($pdo);
}

/**
 * The review links from the two link snippets, as placeholder values; '' when a snippet is empty or
 * does not exist yet (migration 20261224_1930_whatsapp_review_request.sql).
 * Used by: buildClientMessageVars()
 *
 * @return array<string,string>
 */
function getWhatsAppReviewLinks(PDO $pdo): array
{
    $rows = getWhatsAppSnippetRows($pdo);
    return [
        'google_review_link'   => trim((string) ($rows['google_review_link']['body'] ?? '')),
        'facebook_review_link' => trim((string) ($rows['facebook_review_link']['body'] ?? '')),
    ];
}

/**
 * True when at least one review link is filled in. Without one the review request is not offered.
 * Used by: getWhatsAppBookingMessages(), getWhatsAppClientMessages()
 */
function hasWhatsAppReviewLink(array $vars): bool
{
    return whatsAppValueFilled($vars, 'google_review_link') || whatsAppValueFilled($vars, 'facebook_review_link');
}

/**
 * The review request to offer when a booking is marked done, or null when there is nothing to
 * offer: no usable number, no review link filled in, the message switched off or not there yet, or
 * it was sent to this client in the last WHATSAPP_REVIEW_REPEAT_MONTHS months (whatsapp_log, from
 * the popup or the menu).
 * Used by: modules/Bookings/api/index.php (update_status)
 *
 * @param array $booking  From getBookingById(), with pickup_location / destination already
 *                        resolved for was_swapped
 * @return array{key:string,text:string,url:string,client_name:string,booking_id:int,contact_id:int}|null
 */
function getWhatsAppReviewOffer(PDO $pdo, array $booking): ?array
{
    $contactId = (int) ($booking['contact_id'] ?? 0);
    $phone = (string) ($booking['client_phone'] ?? '');
    if ($contactId <= 0 || formatPhoneNumberForWhatsApp($phone) === '') {
        return null;
    }

    $templates = array_filter(getWhatsAppMenuTemplates($pdo), fn($tpl) => $tpl['template_key'] === WHATSAPP_REVIEW_KEY);
    $messages = $templates ? getWhatsAppBookingMessages($pdo, $booking, $templates) : [];
    if (!$messages || trim($messages[0]['text']) === '') {
        return null;
    }

    $stmt = $pdo->prepare("
        SELECT 1 FROM whatsapp_log
        WHERE contact_id = ? AND message_type = ?
          AND sent_at > DATE_SUB(NOW(), INTERVAL " . WHATSAPP_REVIEW_REPEAT_MONTHS . " MONTH)
        LIMIT 1
    ");
    $stmt->execute([$contactId, WHATSAPP_REVIEW_KEY]);
    if ($stmt->fetchColumn()) {
        return null;
    }

    return [
        'key'         => WHATSAPP_REVIEW_KEY,
        'text'        => $messages[0]['text'],
        'url'         => buildWhatsAppUrl($phone, $messages[0]['text']),
        'client_name' => trim((string) ($booking['client_name'] ?? '')),
        'booking_id'  => (int) $booking['id'],
        'contact_id'  => $contactId,
    ];
}

/**
 * Render the client-level templates for one client (Clients pages), in that client's language.
 *
 * @param array  $templates  From getWhatsAppClientMenuTemplates()
 * @param string $language   contacts.language ('en' or 'af')
 * @return array<int,array{key:string,label:string,text:string}>
 */
function getWhatsAppClientMessages(PDO $pdo, array $templates, string $clientName, string $clientPhone = '', string $language = 'en'): array
{
    $vars = buildClientMessageVars($pdo, $clientName, $clientPhone);
    $messages = [];
    foreach ($templates as $tpl) {
        if ($tpl['template_key'] === WHATSAPP_REVIEW_KEY && !hasWhatsAppReviewLink($vars)) {
            continue; // no link filled in yet: nothing to ask with
        }
        $messages[] = [
            'key'   => $tpl['template_key'],
            'label' => $tpl['label'],
            'text'  => renderWhatsAppTemplate(getWhatsAppTemplateBody($tpl, $language), $vars),
        ];
    }
    return $messages;
}

/**
 * Values for every booking placeholder. Anything the booking row does not have comes out empty.
 * Used by: the booking message builders below, modules/Bookings/view.php
 *
 * @param array $b  Booking row with pickup_location / destination already resolved for was_swapped
 * @return array<string,string>
 */
function buildBookingMessageVars(PDO $pdo, array $b): array
{
    $tz = new DateTimeZone(TIME_ZONE);

    $date = '';
    $time = '';
    if (!empty($b['trip_date'])) {
        // The time stays empty when it is not known yet (the return leg of a trip without a return time)
        $start = new DateTime($b['trip_date'] . ' ' . (!empty($b['start_time']) ? $b['start_time'] : '00:00:00'), $tz);
        $date = $start->format('d/m/y');
        $time = !empty($b['start_time']) ? $start->format('H:i') : '';
    }

    $clientName = trim($b['client_name'] ?? '');
    $pickup = (string) ($b['pickup_location'] ?? '');
    $cost = (float) ($b['cost'] ?? 0);

    // Passenger lines only when someone other than the client is being collected
    $passengerName = trim($b['passenger_name'] ?? '');
    $passengerPhone = trim($b['passenger_phone'] ?? '');
    if ($passengerName === '' || strcasecmp($passengerName, $clientName) === 0) {
        $passengerName = '';
        $passengerPhone = '';
    }

    $lang = normalizeWhatsAppLanguage($b['language'] ?? 'en');
    $notes = appendAirportPickupNotice($pdo, $pickup, $b['description'] ?? '', $lang);
    $notes = appendAfterHoursNotice($pdo, $b['after_hours_charge'] ?? null, $notes, $lang);
    $returnTrip = buildSameDayReturnLine($pdo, $b, $lang);

    $isUpdate = !empty($b['updated_at']);
    $updatedAt = $isUpdate ? (new DateTime($b['updated_at'], $tz))->format('d/m/y H:i') : '';
    $createdAt = (!$isUpdate && !empty($b['date_created']))
        ? (new DateTime($b['date_created'], $tz))->format('d/m/y H:i')
        : '';

    $flightNumber = trim($b['flight_number'] ?? '');
    $waze = buildWazeUrls($b);

    $settlement = calculateDriverSettlement($b);
    $fee = $settlement['fee'];
    $hasBookingFee = !$settlement['no_booking_fee'] && $fee !== null && $fee > 0;

    return buildClientMessageVars($pdo, $clientName, (string) ($b['client_phone'] ?? '')) + [
        'date'              => $date,
        'time'              => $time,
        'pickup'            => $pickup,
        'destination'       => (string) ($b['destination'] ?? ''),
        'cost'              => $cost > 0 ? 'R' . number_format($cost, 2) : '',
        'trip_cost'         => 'R' . number_format($cost, 2),
        'payment_received'  => !empty($b['payment_received']) ? '1' : '',
        'flight_number'     => $flightNumber,
        'flightradar_url'   => $flightNumber !== '' ? buildFlightradarUrl($flightNumber) : '',
        'return_trip'       => $returnTrip,
        'notes'             => $notes,
        'passenger_name'    => $passengerName,
        'passenger_phone'   => $passengerPhone,
        'driver_name'       => trim($b['driver_name'] ?? ''),
        'driver_phone'      => trim($b['driver_phone'] ?? ''),
        'is_update'         => $isUpdate ? '1' : '',
        'updated_at'        => $updatedAt,
        'created_at'        => $createdAt,
        'driver_notes'      => (string) ($b['driver_notes'] ?? ''),
        'waze_pickup'       => $waze['pickup'],
        'waze_destination'  => $waze['destination'],
        'payment_method'    => paymentMethodLabel($b['payment_method'] ?? ''),
        'is_eft'            => $settlement['is_eft'] ? '1' : '',
        'is_card'           => $settlement['is_card'] ? '1' : '',
        'paid_to_apex'      => $settlement['paid_to_apex'] ? '1' : '',
        'no_booking_fee'    => $settlement['no_booking_fee'] ? '1' : '',
        'has_booking_fee'   => $hasBookingFee ? '1' : '',
        'booking_fee'       => $fee !== null ? 'R' . number_format($fee, 2) : '',
        'settlement_amount' => 'R' . number_format($settlement['amount'], 2),
    ];
}

/**
 * Values for the prebooking reminder placeholders.
 *
 * @param array $d  Needs client_name, trip_date. Optional: start_time, original_pickup,
 *                  original_destination, was_swapped, cost, description, passenger_name, passenger_phone
 * @return array<string,string>
 */
function buildPrebookingMessageVars(array $d): array
{
    $tz = new DateTimeZone(TIME_ZONE);
    $date = new DateTime($d['trip_date'], $tz);
    $tbc = normalizeWhatsAppLanguage($d['language'] ?? 'en') === 'af' ? 'Nog te bevestig' : 'TBC';

    $time = !empty($d['start_time'])
        ? (new DateTime($d['trip_date'] . ' ' . $d['start_time'], $tz))->format('H:i')
        : $tbc;

    $swapped = !empty($d['was_swapped']);
    $rawPickup = $d['original_pickup'] ?? '';
    $rawDest = $d['original_destination'] ?? '';
    $pickup = $swapped ? $rawDest : $rawPickup;
    $destination = $swapped ? $rawPickup : $rawDest;

    $cost = isset($d['cost']) ? (float) $d['cost'] : 0;

    $clientName = trim($d['client_name'] ?? '');
    $passengerName = trim($d['passenger_name'] ?? '');
    $passengerPhone = trim($d['passenger_phone'] ?? '');
    if ($passengerName === '' || strcasecmp($passengerName, $clientName) === 0) {
        $passengerName = '';
        $passengerPhone = '';
    }

    return [
        'client_name'     => $clientName,
        'date'            => $date->format('d/m/y'),
        'time'            => $time,
        'pickup'          => $pickup !== '' ? $pickup : $tbc,
        'destination'     => $destination !== '' ? $destination : $tbc,
        'cost'            => $cost > 0 ? 'R' . number_format($cost, 2) : $tbc,
        'notes'           => (string) ($d['description'] ?? ''),
        'passenger_name'  => $passengerName,
        'passenger_phone' => $passengerPhone,
        'business_owner'  => BUSINESS_OWNER,
        'business_name'   => BUSINESS_NAME,
    ];
}

// --- Combined message (several bookings of one client) ---

/**
 * Hours either side of a booking's creation in which the client's other bookings count as made in
 * the same booking session (Book Again: repeat / return trips).
 */
const WHATSAPP_GROUP_WINDOW_HOURS = 5;

/**
 * The client's bookings created within WHATSAPP_GROUP_WINDOW_HOURS of the given booking (itself
 * included), in trip order, with pickup_location / destination resolved for was_swapped. These are
 * the bookings offered for a combined message from the booking page. Returns [] when the booking
 * has no creation time.
 * Used by: modules/Bookings/view.php
 *
 * @param array $booking  Booking row with id, contact_id and date_created
 * @return array[]
 */
function getWhatsAppRecentClientBookings(PDO $pdo, array $booking, int $hours = WHATSAPP_GROUP_WINDOW_HOURS): array
{
    if (empty($booking['date_created']) || empty($booking['contact_id'])) {
        return [];
    }

    // The window is worked out from the booking's own creation time, so the database and PHP
    // time zones never have to agree.
    $created = new DateTime($booking['date_created'], new DateTimeZone('UTC'));
    $from = (clone $created)->modify('-' . $hours . ' hours')->format('Y-m-d H:i:s');
    $to = (clone $created)->modify('+' . $hours . ' hours')->format('Y-m-d H:i:s');

    $stmt = $pdo->prepare("
        SELECT * FROM bookings
        WHERE contact_id = ? AND date_created BETWEEN ? AND ?
        ORDER BY trip_date ASC, start_time ASC
    ");
    $stmt->execute([(int) $booking['contact_id'], $from, $to]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as &$row) {
        $row['pickup_location'] = $row['was_swapped'] ? $row['original_destination'] : $row['original_pickup'];
        $row['destination'] = $row['was_swapped'] ? $row['original_pickup'] : $row['original_destination'];
    }
    unset($row);
    return $rows;
}

/**
 * Splits note text into its non-empty, trimmed, unique lines.
 * Used by: getWhatsAppTripNoticeLines(), buildWhatsAppTripsText()
 *
 * @return string[]
 */
function splitWhatsAppNoteLines(?string $text): array
{
    $lines = [];
    foreach (preg_split('/\R/', (string) $text) as $line) {
        $line = trim($line);
        if ($line !== '') {
            $lines[] = $line;
        }
    }
    return array_values(array_unique($lines));
}

/**
 * The notices the system adds to a trip (airport pickup, after-hours surcharge), one per line, in
 * the given language. They belong to a single trip, so {trips} shows them under that trip.
 * Used by: buildWhatsAppTripsText()
 *
 * @param array $booking  Row with pickup_location and after_hours_charge
 * @return string[]
 */
function getWhatsAppTripNoticeLines(PDO $pdo, array $booking, string $language = 'en'): array
{
    $notices = appendAirportPickupNotice($pdo, (string) ($booking['pickup_location'] ?? ''), '', $language);
    $notices = appendAfterHoursNotice($pdo, $booking['after_hours_charge'] ?? null, $notices, $language);
    return splitWhatsAppNoteLines($notices);
}

/**
 * A booking's passenger as [name, phone]. ['', ''] when there is no separate passenger (none
 * given, or the passenger is the client), as in the single confirmation.
 * Used by: buildWhatsAppTripsText(), buildGroupMessageVars()
 *
 * @return string[]
 */
function getWhatsAppGroupPassenger(array $booking, string $clientName): array
{
    $name = trim((string) ($booking['passenger_name'] ?? ''));
    if ($name === '' || strcasecmp($name, trim($clientName)) === 0) {
        return ['', ''];
    }
    return [$name, trim((string) ($booking['passenger_phone'] ?? ''))];
}

/**
 * A booking's allocated driver as [name, phone]; ['', ''] when no driver is allocated.
 * Used by: buildWhatsAppTripsText(), buildGroupMessageVars()
 *
 * @return string[]
 */
function getWhatsAppGroupDriver(array $booking): array
{
    $name = trim((string) ($booking['driver_name'] ?? ''));
    return $name === '' ? ['', ''] : [$name, trim((string) ($booking['driver_phone'] ?? ''))];
}

/**
 * One "icon name 📱 phone" line for a [name, phone] pair, or '' when there is no name.
 * Used by: buildWhatsAppTripsText()
 *
 * @param string[] $pair
 */
function formatWhatsAppPersonLine(string $icon, array $pair): string
{
    if ($pair[0] === '') {
        return '';
    }
    return $icon . ' ' . $pair[0] . ($pair[1] !== '' ? ' 📱 ' . $pair[1] : '');
}

/**
 * The [name, phone] pair that every booking has, or ['', ''] when the bookings differ.
 * Used by: buildGroupMessageVars()
 *
 * @param array[] $pairs  One [name, phone] per booking
 * @return string[]
 */
function getSharedWhatsAppPair(array $pairs): array
{
    $keys = array_unique(array_map(fn($p) => $p[0] . "\n" . $p[1], $pairs));
    if (count($keys) !== 1) {
        return ['', ''];
    }
    return $pairs[0][0] !== '' ? $pairs[0] : ['', ''];
}

/**
 * The {trips} text: one block per trip, in date and time order. Trips are never merged, even when
 * they are identical in everything but the date. A block is, in this order:
 *   📅 date (and time)
 *   📍 pickup -> destination
 *   ✈️ flight number
 *   ↩️ the return pick-up line - same-day round trips only
 *   💰 cost
 *   ✅ Prepaid - only when some, not all, of the trips are paid (all paid is the
 *      {payment_received} flag of the template)
 *   📝 the notes typed on the booking, then the airport / after-hours notices - one line each
 *   👤 passenger and 🚗 driver - only when they differ between the trips (when every trip has the
 *      same ones they are the {passenger_name} / {driver_name} lines of the template)
 * Used by: buildGroupMessageVars()
 *
 * @param array[] $bookings  Rows with trip_date, start_time, cost, flight_number, description,
 *                           after_hours_charge, is_same_day_return, return_pickup_time, payment_received, passenger_name / passenger_phone,
 *                           driver_name / driver_phone and pickup_location / destination already
 *                           resolved for was_swapped
 * @param string  $language  'en' or 'af' (the fixed words of WHATSAPP_FIXED_WORDS and the snippets change)
 */
function buildWhatsAppTripsText(PDO $pdo, array $bookings, string $clientName, string $language = 'en'): string
{
    $tz = new DateTimeZone(TIME_ZONE);
    $atWord = whatsAppFixedWord('at', $language);

    usort($bookings, fn($a, $b) => [(string) ($a['trip_date'] ?? ''), (string) ($a['start_time'] ?? '')]
        <=> [(string) ($b['trip_date'] ?? ''), (string) ($b['start_time'] ?? '')]);

    $passengerKeys = array_map(fn($b) => implode("\n", getWhatsAppGroupPassenger($b, $clientName)), $bookings);
    $driverKeys = array_map(fn($b) => implode("\n", getWhatsAppGroupDriver($b)), $bookings);
    $passengersDiffer = count(array_unique($passengerKeys)) > 1;
    $driversDiffer = count(array_unique($driverKeys)) > 1;

    $paidCount = count(array_filter($bookings, fn($b) => !empty($b['payment_received'])));
    $somePaid = $paidCount > 0 && $paidCount < count($bookings);
    $paidLine = whatsAppFixedWord('paid', $language);

    $blocks = [];
    foreach ($bookings as $b) {
        if (empty($b['trip_date'])) {
            continue;
        }

        $start = new DateTime($b['trip_date'] . ' ' . (!empty($b['start_time']) ? $b['start_time'] : '00:00:00'), $tz);
        $dateLine = '📅 ' . $start->format('d/m/y');
        if (!empty($b['start_time'])) {
            $dateLine .= ' ' . $atWord . ' ' . $start->format('H:i');
        }

        $pickup = trim((string) ($b['pickup_location'] ?? ''));
        $destination = trim((string) ($b['destination'] ?? ''));
        $lines = [$dateLine, '📍 ' . $pickup . ' -> ' . $destination];

        $flight = trim((string) ($b['flight_number'] ?? ''));
        if ($flight !== '') {
            $lines[] = '✈️ ' . $flight;
        }

        $returnLine = buildSameDayReturnLine($pdo, $b, $language);
        if ($returnLine !== '') {
            $lines[] = '↩️ ' . $returnLine;
        }

        $cents = (int) round(((float) ($b['cost'] ?? 0)) * 100);
        if ($cents > 0) {
            $lines[] = '💰 R' . number_format($cents / 100, 2);
        }

        if ($somePaid && !empty($b['payment_received'])) {
            $lines[] = $paidLine;
        }

        // Typed notes first, then the notices (same order as the single booking message)
        $notices = getWhatsAppTripNoticeLines($pdo, $b, $language);
        $typedNotes = array_diff(splitWhatsAppNoteLines($b['description'] ?? ''), $notices);
        foreach (array_unique(array_merge($typedNotes, $notices)) as $noteLine) {
            $lines[] = '📝 ' . $noteLine;
        }

        if ($passengersDiffer) {
            $passengerLine = formatWhatsAppPersonLine('👤', getWhatsAppGroupPassenger($b, $clientName));
            if ($passengerLine !== '') {
                $lines[] = $passengerLine;
            }
        }
        if ($driversDiffer) {
            $driverLine = formatWhatsAppPersonLine('🚗', getWhatsAppGroupDriver($b));
            if ($driverLine !== '') {
                $lines[] = $driverLine;
            }
        }

        $blocks[] = implode("\n", $lines);
    }
    return implode("\n\n", $blocks);
}

/**
 * Values for the combined bookings message placeholders.
 * Used by: getWhatsAppGroupMessage()
 *
 * @param array[] $bookings  Same rows as buildWhatsAppTripsText(), plus payment_received
 * @return array<string,string>
 */
function buildGroupMessageVars(PDO $pdo, string $clientName, string $clientPhone, array $bookings, string $language = 'en'): array
{
    $totalCents = array_sum(array_map(fn($b) => (int) round(((float) ($b['cost'] ?? 0)) * 100), $bookings));

    // Passenger and driver are single lines of the template only when every trip has the same one.
    // When they differ, each trip's block in {trips} shows its own instead.
    [$passengerName, $passengerPhone] = getSharedWhatsAppPair(array_map(fn($b) => getWhatsAppGroupPassenger($b, $clientName), $bookings));
    [$driverName, $driverPhone] = getSharedWhatsAppPair(array_map(fn($b) => getWhatsAppGroupDriver($b), $bookings));

    $allPaid = count($bookings) > 0 && count(array_filter($bookings, fn($b) => !empty($b['payment_received']))) === count($bookings);

    return buildClientMessageVars($pdo, $clientName, $clientPhone) + [
        'trips'            => buildWhatsAppTripsText($pdo, $bookings, $clientName, $language),
        'booking_count'    => (string) count($bookings),
        'cost_total'       => $totalCents > 0 ? 'R' . number_format($totalCents / 100, 2) : '',
        'passenger_name'   => $passengerName,
        'passenger_phone'  => $passengerPhone,
        'payment_received' => $allPaid ? '1' : '',
        'driver_name'      => $driverName,
        'driver_phone'     => $driverPhone,
    ];
}

/**
 * The combined message for several bookings of one client, in the client's language.
 * Returns '' when there are no bookings or the 'booking_group' template is missing (logged).
 * Used by: modules/Clients/bookings.php, modules/Clients/api (Piece 2)
 *
 * @param array   $client    contacts row (name, phone, language)
 * @param array[] $bookings  Rows with trip_date, start_time, cost and pickup_location / destination
 *                           already resolved for was_swapped, plus the other fields listed on
 *                           buildWhatsAppTripsText() and buildGroupMessageVars()
 */
function getWhatsAppGroupMessage(PDO $pdo, array $client, array $bookings): string
{
    if (!$bookings) {
        return '';
    }
    $language = normalizeWhatsAppLanguage($client['language'] ?? 'en');
    $vars = buildGroupMessageVars($pdo, (string) ($client['name'] ?? ''), (string) ($client['phone'] ?? ''), $bookings, $language);
    return renderWhatsAppTemplateByKey($pdo, 'booking_group', $vars, $language);
}

/**
 * The {trips} text of the combined message to the driver: one block per trip, in date and time order.
 *   📅 date (and time)
 *   📍 pickup -> destination
 *   ✈️ flight number and 📡 tracking link
 *   💰 the trip's cost (the driver's leg only, for a driver doing one leg of a same-day round trip)
 *   📝 the notes the client gets in the combined client message (typed booking notes, then the
 *      airport / after-hours notices), then the driver notes - one line each
 *   👤 passenger - only when they differ between the trips
 * What the driver owes or gets is not shown per trip; the template shows it once, after the total.
 * Used by: buildDriverGroupMessageVars()
 *
 * @param array[] $bookings  Rows already passed through buildDriverLegBooking()
 */
function buildWhatsAppDriverTripsText(PDO $pdo, array $bookings, string $clientName): string
{
    $tz = new DateTimeZone(TIME_ZONE);

    $passengerKeys = array_map(fn($b) => implode("\n", getWhatsAppGroupPassenger($b, $clientName)), $bookings);
    $passengersDiffer = count(array_unique($passengerKeys)) > 1;

    $blocks = [];
    foreach ($bookings as $b) {
        if (empty($b['trip_date'])) {
            continue;
        }

        $start = new DateTime($b['trip_date'] . ' ' . (!empty($b['start_time']) ? $b['start_time'] : '00:00:00'), $tz);
        $dateLine = '📅 ' . $start->format('d/m/y');
        if (!empty($b['start_time'])) {
            $dateLine .= ' at ' . $start->format('H:i');
        }

        $lines = [$dateLine, '📍 ' . trim((string) ($b['pickup_location'] ?? '')) . ' -> ' . trim((string) ($b['destination'] ?? ''))];

        $flight = trim((string) ($b['flight_number'] ?? ''));
        if ($flight !== '') {
            $lines[] = '✈️ ' . $flight;
            $lines[] = '📡 Track: ' . buildFlightradarUrl($flight);
        }

        $lines[] = '💰 R' . number_format((float) ($b['cost'] ?? 0), 2);

        // Same notes as the client's combined message (always English here), then the driver notes
        $notices = getWhatsAppTripNoticeLines($pdo, $b, 'en');
        $typedNotes = array_diff(splitWhatsAppNoteLines($b['description'] ?? ''), $notices);
        $driverNotes = splitWhatsAppNoteLines($b['driver_notes'] ?? '');
        foreach (array_unique(array_merge($typedNotes, $notices, $driverNotes)) as $noteLine) {
            $lines[] = '📝 ' . $noteLine;
        }

        if ($passengersDiffer) {
            $passengerLine = formatWhatsAppPersonLine('👤', getWhatsAppGroupPassenger($b, $clientName));
            if ($passengerLine !== '') {
                $lines[] = $passengerLine;
            }
        }

        $blocks[] = implode("\n", $lines);
    }
    return implode("\n\n", $blocks);
}

/**
 * Values for the combined message to the driver. The booking fee and what is owed are worked out per
 * trip with calculateDriverSettlement() (the same as the single driver message) and added up.
 * Used by: createDriverGroupMessage(), buildWhatsAppPreviewVars()
 *
 * @param array[] $bookings  Rows with driver_name / driver_phone joined and pickup_location /
 *                           destination already resolved for was_swapped; all with the same driver
 *                           and payment method
 * @return array<string,string>
 */
function buildDriverGroupMessageVars(PDO $pdo, string $clientName, string $clientPhone, array $bookings): array
{
    $bookings = array_map('buildDriverLegBooking', $bookings);
    usort($bookings, fn($a, $b) => [(string) ($a['trip_date'] ?? ''), (string) ($a['start_time'] ?? '')]
        <=> [(string) ($b['trip_date'] ?? ''), (string) ($b['start_time'] ?? '')]);

    $totalCents = 0;
    $feeCents = 0;
    $settlementCents = 0;
    $anyFee = false;
    $allNoFee = count($bookings) > 0;
    foreach ($bookings as $b) {
        $totalCents += (int) round(((float) ($b['cost'] ?? 0)) * 100);
        $settlement = calculateDriverSettlement($b);
        $settlementCents += (int) round($settlement['amount'] * 100);
        if (!$settlement['no_booking_fee']) {
            $allNoFee = false;
        }
        if ($settlement['fee'] !== null && $settlement['fee'] > 0) {
            $anyFee = true;
            $feeCents += (int) round($settlement['fee'] * 100);
        }
    }

    $first = $bookings[0] ?? [];
    $method = normalizePaymentMethod($first['payment_method'] ?? '');
    [$passengerName, $passengerPhone] = getSharedWhatsAppPair(array_map(fn($b) => getWhatsAppGroupPassenger($b, $clientName), $bookings));
    [$driverName, $driverPhone] = getWhatsAppGroupDriver($first);

    return [
        'driver_name'       => $driverName,
        'driver_phone'      => $driverPhone,
        'client_name'       => trim($clientName),
        'client_phone'      => trim($clientPhone),
        'trips'             => buildWhatsAppDriverTripsText($pdo, $bookings, $clientName),
        'booking_count'     => (string) count($bookings),
        'cost_total'        => 'R' . number_format($totalCents / 100, 2),
        'passenger_name'    => $passengerName,
        'passenger_phone'   => $passengerPhone,
        'payment_method'    => paymentMethodLabel($method),
        'paid_to_apex'      => isPaidToApexAccount($method) ? '1' : '',
        'no_booking_fee'    => $allNoFee ? '1' : '',
        'has_booking_fee'   => (!$allNoFee && $anyFee) ? '1' : '',
        'booking_fee'       => 'R' . number_format($feeCents / 100, 2),
        'settlement_amount' => 'R' . number_format($settlementCents / 100, 2),
        'business_owner'    => BUSINESS_OWNER,
        'business_name'     => BUSINESS_NAME,
    ];
}

/**
 * The combined message to the driver of several bookings of one client. Always English.
 * Returns '' when there are no bookings or the 'driver_group' template is missing (logged).
 * Used by: modules/Clients/api/index.php (assign_driver_group)
 */
function createDriverGroupMessage(PDO $pdo, array $client, array $bookings): string
{
    if (!$bookings) {
        return '';
    }
    $vars = buildDriverGroupMessageVars($pdo, (string) ($client['name'] ?? ''), (string) ($client['phone'] ?? ''), $bookings);
    if ($vars['driver_name'] === '') {
        $vars['driver_name'] = 'Driver';
    }
    return renderWhatsAppTemplateByKey($pdo, 'driver_group', $vars);
}

/**
 * Fill in the placeholders of the Uber fleet manager report from getUberWeekReport()
 * (modules/Uber/helper.php), so the message always carries the same figures as the report page.
 * Used by: getUberReportMessage()
 *
 * @param array $report  From getUberWeekReport()
 * @return array<string,string>
 */
function buildUberReportMessageVars(array $report): array
{
    $money = function (float $amount): string {
        return 'R' . number_format(abs(round($amount, 2)), 2);
    };
    // A minus sign for a loss / being behind
    $signed = function (float $amount) use ($money): string {
        return (round($amount, 2) < 0 ? '-' : '') . $money($amount);
    };

    $repairLines = [];
    foreach ($report['repairs'] as $repair) {
        $repairLines[] = '*' . $repair['description'] . '*';
        $repairLines[] = 'Original cost: ' . $money($repair['original']);
        foreach ($repair['payments'] as $payment) {
            $repairLines[] = 'Paid ' . $payment['date_display'] . ': ' . $money($payment['amount']);
        }
        $repairLines[] = $repair['remaining'] > 0.004
            ? 'Still due: ' . $money($repair['remaining'])
            : 'Still due: R0.00 (fully paid)';
        $repairLines[] = '';
    }
    if ($report['repairs_unlinked'] > 0) {
        $repairLines[] = 'Other repair costs this week (not linked to a repair): ' . $money($report['repairs_unlinked']);
    }
    while ($repairLines && end($repairLines) === '') {
        array_pop($repairLines);
    }

    // Balance with (behind) / (ahead); '' when there is none
    $balanceWithNote = function (?float $amount) use ($signed): string {
        if ($amount === null) {
            return '';
        }
        $text = $signed($amount);
        if (round($amount, 2) < 0) {
            $text .= ' (behind)';
        } elseif (round($amount, 2) > 0) {
            $text .= ' (ahead)';
        }
        return $text;
    };

    $odoText = '';
    if ($report['odo'] !== null) {
        $odoText = number_format($report['odo']['km'], 0, '.', ' ') . ' km (' . $report['odo']['date'] . ')';
    }

    return [
        'week'           => $report['week_display'],
        'brought_forward' => $balanceWithNote($report['brought_forward']),
        'card_income'    => $money($report['card_income']),
        'car_rental'     => $money($report['car_rental']),
        'fines'          => $money($report['fines']),
        'repairs_paid'   => $money($report['vehicle_repairs']),
        'repairs_detail' => implode("\n", $repairLines),
        'repairs_owing'  => (count($report['repairs']) > 1 && $report['repairs_owing'] > 0.004) ? $money($report['repairs_owing']) : '',
        'net'            => $signed($report['net']),
        'paid_in'        => $money($report['paid_in']),
        'balance'        => $balanceWithNote($report['balance']),
        'notes'          => $report['notes'],
        'odo'            => $odoText,
        'business_owner' => BUSINESS_OWNER,
        'business_name'  => BUSINESS_NAME,
    ];
}

/**
 * The WhatsApp text for the Uber fleet manager report (always English).
 * Returns '' when the 'uber_fleet_report' template is missing (logged).
 * Used by: modules/Uber/report.php, modules/Uber/api/report.php
 *
 * @param array $report  From getUberWeekReport()
 */
function getUberReportMessage(PDO $pdo, array $report): string
{
    return renderWhatsAppTemplateByKey($pdo, 'uber_fleet_report', buildUberReportMessageVars($report), 'en');
}

// --- Message builders (templates: confirmation, evening_confirmation, prebooking_reminder, driver_notification) ---

/**
 * The booking confirmation message (new or updated booking), in the booking's language.
 * Used by: modules/Bookings/api/index.php
 *
 * @param array $bookingDetails  Booking row (with bookings.language) with pickup_location / destination resolved for was_swapped
 */
function createWhatsAppMessage(PDO $pdo, array $bookingDetails): string
{
    return renderWhatsAppTemplateByKey(
        $pdo,
        'confirmation',
        buildBookingMessageVars($pdo, $bookingDetails),
        normalizeWhatsAppLanguage($bookingDetails['language'] ?? 'en')
    );
}

/**
 * The evening confirmation message for tomorrow's booking, in the booking's language.
 * Used by: modules/Bookings/api/index.php (tomorrows_bookings)
 */
function createEveningConfirmationMessage(PDO $pdo, array $bookingDetails): string
{
    return renderWhatsAppTemplateByKey(
        $pdo,
        'evening_confirmation',
        buildBookingMessageVars($pdo, $bookingDetails),
        normalizeWhatsAppLanguage($bookingDetails['language'] ?? 'en')
    );
}

/**
 * The reminder message for a prebooking, in the client's language (a prebooking has no
 * language of its own, so the caller passes contacts.language as 'language').
 * Used by: modules/Prebookings/index.php, modules/Prebookings/api/index.php
 */
function createPrebookingWhatsAppMessage(PDO $pdo, array $prebookingDetails): string
{
    return renderWhatsAppTemplateByKey(
        $pdo,
        'prebooking_reminder',
        buildPrebookingMessageVars($prebookingDetails),
        normalizeWhatsAppLanguage($prebookingDetails['language'] ?? 'en')
    );
}

/**
 * The booking as the allocated driver should see it. A driver who does the whole trip, and every booking
 * that is not a same-day round trip, gets the booking unchanged. A driver who does one leg of a same-day
 * round trip gets a booking of just that leg, at half of the cost:
 *   - 'outbound': the normal trip out, with no return line.
 *   - 'return':   the places swapped (and the Waze links with them), the return pickup time as the time,
 *                 and no return line. The time is empty while the return time is still to be confirmed.
 * Used by: createDriverBookingMessage()
 *
 * @param array $b  Booking row with pickup_location / destination already resolved for was_swapped
 * @return array    Row to pass to buildBookingMessageVars()
 */
function buildDriverLegBooking(array $b): array
{
    $leg = normalizeDriverLeg($b['driver_leg'] ?? '');
    if (empty($b['is_same_day_return']) || $leg === 'whole') {
        return $b;
    }

    $b['cost'] = (float) ($b['cost'] ?? 0) * getDriverLegFactor($b);
    // The cost is halved here already, so the settlement must not halve it a second time
    $b['driver_leg'] = 'whole';
    $b['is_same_day_return'] = 0;

    if ($leg === 'return') {
        [$b['pickup_location'], $b['destination']] = [(string) ($b['destination'] ?? ''), (string) ($b['pickup_location'] ?? '')];
        $b['was_swapped'] = empty($b['was_swapped']) ? 1 : 0;
        $b['start_time'] = !empty($b['return_pickup_time']) ? $b['return_pickup_time'] : '';
    }
    return $b;
}

/**
 * The message sent to an allocated driver about a booking. Always English.
 * Used by: modules/Bookings/view.php
 */
function createDriverBookingMessage(PDO $pdo, array $bookingDetails): string
{
    $vars = buildBookingMessageVars($pdo, buildDriverLegBooking($bookingDetails));
    if ($vars['driver_name'] === '') {
        $vars['driver_name'] = 'Driver';
    }
    return renderWhatsAppTemplateByKey($pdo, 'driver_notification', $vars);
}

// --- WhatsApp menu ---

/**
 * HTML for the "💬 WhatsApp ▾" dropdown: one item per message plus a blank message.
 * Messages with a 'section' (the passenger messages) are listed after the blank message under a
 * heading and are sent to their own 'phone' instead of $waPhone.
 * Opening / closing and logging are handled by assets/js/whatsapp-menu.js, which the page must load.
 * Used by: modules/Bookings/view.php, modules/Clients/bookings.php
 *
 * @param string $waPhone     Digits-only number from formatPhoneNumberForWhatsApp() (the client's)
 * @param array  $messages    Each: key, label, text. Optional: phone (digits-only, overrides $waPhone), section (heading),
 *                            blank (true = open the chat with no text, so empty text is not skipped),
 *                            confirm (true = sending marks the booking confirmed), note (small line under the label)
 * @param string $buttonClass CSS classes for the button (page-level or table-level style)
 * @param string $buttonLabel Text on the button
 */
function renderWhatsAppMenu(string $waPhone, array $messages, ?int $bookingId, ?int $contactId, string $buttonClass = 'page-action-btn whatsapp', string $buttonLabel = '💬 WhatsApp ▾'): string
{
    // The button works when the client has a number, or when a message brings its own (a passenger's)
    $hasOwnPhone = false;
    foreach ($messages as $m) {
        if (!empty($m['phone'])) {
            $hasOwnPhone = true;
            break;
        }
    }
    if ($waPhone === '' && !$hasOwnPhone) {
        return '<button type="button" class="' . e($buttonClass) . '" disabled title="No valid WhatsApp number on file">' . e($buttonLabel) . '</button>';
    }

    $ids = ($bookingId !== null ? ' data-booking-id="' . (int) $bookingId . '"' : '')
        . ($contactId !== null ? ' data-contact-id="' . (int) $contactId . '"' : '');

    $renderItem = function (array $m) use ($waPhone, $ids): string {
        $phone = !empty($m['phone']) ? $m['phone'] : $waPhone;
        if ($phone !== '' && !empty($m['blank'])) {
            return '<a class="at-wa-menu-item" target="_blank" rel="noopener"'
                . ' href="https://wa.me/' . e($phone) . '"'
                . ' data-wa-key="' . e($m['key']) . '" data-wa-msg=""' . $ids . '>'
                . e($m['label']) . '</a>';
        }
        if ($phone === '' || trim($m['text']) === '') {
            return ''; // no number to send to, or e.g. bank details not filled in yet — nothing to send
        }
        // A tomorrow reminder to the client marks the booking confirmed when sent (whatsapp-menu.js)
        $confirm = !empty($m['confirm']) ? ' data-wa-confirm="1"' : '';
        $note = !empty($m['note']) ? '<small class="at-wa-menu-note">' . e($m['note']) . '</small>' : '';
        return '<a class="at-wa-menu-item' . ($confirm !== '' ? ' at-wa-menu-item--reminder' : '') . '" target="_blank" rel="noopener"'
            . ' href="https://wa.me/' . e($phone) . '?text=' . e(urlencode($m['text'])) . '"'
            . ' data-wa-key="' . e($m['key']) . '" data-wa-msg="' . e($m['text']) . '"' . $confirm . $ids . '>'
            . e($m['label']) . $note . '</a>';
    };

    $clientMessages = [];
    $sections = [];
    foreach ($messages as $m) {
        if (!empty($m['section'])) {
            $sections[$m['section']][] = $m;
        } else {
            $clientMessages[] = $m;
        }
    }

    $html = '<div class="at-wa-menu">';
    $html .= '<button type="button" class="' . e($buttonClass) . ' at-wa-menu-toggle" aria-haspopup="true" aria-expanded="false">' . e($buttonLabel) . '</button>';
    $html .= '<div class="at-wa-menu-list" hidden>';
    foreach ($clientMessages as $m) {
        $html .= $renderItem($m);
    }
    if ($waPhone !== '') {
        $html .= '<a class="at-wa-menu-item" target="_blank" rel="noopener"'
            . ' href="https://wa.me/' . e($waPhone) . '"'
            . ' data-wa-key="message" data-wa-msg=""' . $ids . '>Blank message</a>';
    }
    foreach ($sections as $heading => $sectionMessages) {
        $items = '';
        foreach ($sectionMessages as $m) {
            $items .= $renderItem($m);
        }
        if ($items !== '') {
            $html .= '<div class="at-wa-menu-heading">' . e($heading) . '</div>' . $items;
        }
    }
    $html .= '</div></div>';

    return $html;
}
