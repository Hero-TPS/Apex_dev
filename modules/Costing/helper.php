<?php
// modules/Costing/helper.php
// Rate Check: the basic Apex rate per km (before profit), worked out from data the site already keeps.
//   Fuel per week  = car km per week x consumption (fuel logs) x the latest fill-up's fuel price
//   Shortfall      = car rental less Uber card income, averaged over the weeks that have an Uber entry
//   Apex km        = booking distances of your own bookings, no other driver. A booking whose one-way km is over the
//                    Distance Warning (System Variables) is left out and listed to check, as its address is likely wrong.
//                    An airport trip (one way) counts twice: you drive base to client to airport and back to base.
//   Basic rate     = (fuel per week + shortfall per week) / Apex km per week
// Apex pays all the fuel (Uber's too) and the shortfall, so the fuel is not split between Uber and Apex here.
// Only the "Check bookings" button changes anything: it recalculates the saved km of suspect bookings, exactly as
// saving the booking would. No other module reads from here.
// Used by: modules/Costing/index.php

if (!defined('ROOT_DIR')) {
    die('Direct access not allowed');
}

/**
 * How many months the Rate Check covers: Financial History (months) in System Variables, like the other report pages,
 * or a temporary ?months= override (the "Show Last 12 Months" toggle). Returns [months in effect, default months].
 * @return array{0: int, 1: int}
 */
function costingMonths(PDO $pdo): array
{
    $default = (int) getSystemVariable($pdo, 'financial_months_back');
    if ($default < 1) {
        $default = 3;
    }
    return [applyMonthsOverride($default), $default];
}

/** The complete Mon-Sun weeks that make up $months months (52 weeks / 12 a month, at least 1) */
function costingWeeksForMonths(int $months): int
{
    return max(1, (int) round($months * 52 / 12));
}

/**
 * The last $weeks complete Mon-Sun weeks, ending last Sunday.
 * @return array{from: DateTime, to: DateTime, mondays: DateTime[]}
 */
function costingPeriod(int $weeks): array
{
    $tz = new DateTimeZone(TIME_ZONE);
    $thisMonday = new DateTime('monday this week', $tz);
    $thisMonday->setTime(0, 0, 0);
    $from = (clone $thisMonday)->modify('-' . $weeks . ' weeks');
    $to = (clone $thisMonday)->modify('-1 second');
    $mondays = [];
    for ($i = 0; $i < $weeks; $i++) {
        $mondays[] = (clone $from)->modify('+' . $i . ' weeks');
    }
    return ['from' => $from, 'to' => $to, 'mondays' => $mondays];
}

/**
 * Fuel from the fuel logs of the period: km between fill-ups (trip_km, so a vehicle change does not distort it),
 * litres, and the price of the latest fill-up up to today (the month's government price).
 * @return array{km: float, litres: float, fillups: int, price: ?float, price_date: ?DateTime}
 */
function costingFuel(PDO $pdo, DateTime $from, DateTime $to): array
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) AS fillups, COALESCE(SUM(trip_km), 0) AS km,
                COALESCE(SUM(total_cost / NULLIF(fuel_price, 0)), 0) AS litres
         FROM fuel_logs WHERE log_timestamp BETWEEN ? AND ?"
    );
    $stmt->execute([$from->getTimestamp(), $to->getTimestamp()]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    $last = $pdo->query("SELECT fuel_price, log_timestamp FROM fuel_logs WHERE fuel_price > 0 ORDER BY log_timestamp DESC LIMIT 1")
        ->fetch(PDO::FETCH_ASSOC);
    $priceDate = null;
    if ($last) {
        $priceDate = new DateTime('@' . (int) $last['log_timestamp']);
        $priceDate->setTimezone(new DateTimeZone(TIME_ZONE));
    }

    return [
        'km'         => (float) $row['km'],
        'litres'     => (float) $row['litres'],
        'fillups'    => (int) $row['fillups'],
        'price'      => $last ? (float) $last['fuel_price'] : null,
        'price_date' => $priceDate,
    ];
}

/**
 * Uber per week: car rental (the week's override, else the rate as it stood that week) less card income
 * (total income less cash received). A positive shortfall is what Apex paid in; negative means Uber was over.
 * Fines and vehicle repairs are left out. Weeks with no Uber entry are listed but not averaged.
 * @return array<int, array{monday: DateTime, logged: bool, rental: float, card: float, shortfall: float}>
 */
function costingUberWeeks(PDO $pdo, array $mondays): array
{
    // Matched within half a day of the Monday, so an entry saved from another time zone is still found
    $stmt = $pdo->prepare(
        "SELECT total_income, cash_received, rental_override FROM uber_income
         WHERE week_start BETWEEN ? AND ? ORDER BY week_start LIMIT 1"
    );
    $weeks = [];
    foreach ($mondays as $monday) {
        $stmt->execute([$monday->getTimestamp() - 43200, $monday->getTimestamp() + 43200]);
        $uber = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$uber) {
            $weeks[] = ['monday' => $monday, 'logged' => false, 'rental' => 0.0, 'card' => 0.0, 'shortfall' => 0.0];
            continue;
        }
        $sunday = (clone $monday)->modify('+6 days')->format('Y-m-d');
        $rental = resolveCarRentalForWeek($pdo, $uber['rental_override'], $sunday);
        $card = (float) $uber['total_income'] - (float) $uber['cash_received'];
        $weeks[] = ['monday' => $monday, 'logged' => true, 'rental' => $rental, 'card' => $card, 'shortfall' => $rental - $card];
    }
    return $weeks;
}

/** SQL for a booking's one-way km: the saved km, halved for a round trip or same-day round trip */
const COSTING_LEG_KM_SQL = "(distance_km / CASE WHEN is_round_trip = 1 OR is_same_day_return = 1 THEN 2 ELSE 1 END)";

/**
 * SQL that is true for a one-way airport trip: "airport" in the pickup or destination (as the transport icons work it
 * out, modules/Bookings/helpers.php), not already a round trip or same-day round trip. Its km count twice in the
 * Rate Check only; the booking itself is not changed.
 */
const COSTING_AIRPORT_SQL = "((original_pickup LIKE '%airport%' OR original_destination LIKE '%airport%')
    AND is_round_trip = 0 AND is_same_day_return = 0)";

/**
 * Apex km per week from your own bookings (no other driver), as saved on the booking.
 * Bookings with a one-way km over $limit are not added: they are counted under 'flagged' and listed by costingFlaggedBookings().
 * One-way airport trips count twice (COSTING_AIRPORT_SQL); 'airport' and 'airport_km' are their count and the km added.
 * @return array<string, array{bookings: int, km: float, missing: int, flagged: int, airport: int, airport_km: float}> keyed by the Monday (Y-m-d)
 */
function costingApexWeeks(PDO $pdo, array $mondays, float $limit): array
{
    $leg = COSTING_LEG_KM_SQL;
    $airport = COSTING_AIRPORT_SQL;
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) AS bookings,
                COALESCE(SUM(CASE WHEN $leg > CAST(? AS DECIMAL(10,2)) THEN 0
                                  WHEN $airport THEN distance_km * 2 ELSE distance_km END), 0) AS km,
                COALESCE(SUM(CASE WHEN distance_km IS NULL OR distance_km <= 0 THEN 1 ELSE 0 END), 0) AS missing,
                COALESCE(SUM(CASE WHEN $leg > CAST(? AS DECIMAL(10,2)) THEN 1 ELSE 0 END), 0) AS flagged,
                COALESCE(SUM(CASE WHEN $leg > CAST(? AS DECIMAL(10,2)) THEN 0 WHEN $airport THEN 1 ELSE 0 END), 0) AS airport,
                COALESCE(SUM(CASE WHEN $leg > CAST(? AS DECIMAL(10,2)) THEN 0 WHEN $airport THEN distance_km ELSE 0 END), 0) AS airport_km
         FROM bookings WHERE driver_id IS NULL AND trip_date BETWEEN ? AND ?"
    );
    $weeks = [];
    foreach ($mondays as $monday) {
        $stmt->execute([$limit, $limit, $limit, $limit, $monday->format('Y-m-d'), (clone $monday)->modify('+6 days')->format('Y-m-d')]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $weeks[$monday->format('Y-m-d')] = [
            'bookings' => (int) $row['bookings'], 'km' => (float) $row['km'],
            'missing' => (int) $row['missing'], 'flagged' => (int) $row['flagged'],
            'airport' => (int) $row['airport'], 'airport_km' => (float) $row['airport_km'],
        ];
    }
    return $weeks;
}

/**
 * Your own bookings in the period whose one-way km is over $limit, oldest first, with what the page lists.
 * @return array<int, array{id: int, trip_date: string, client: string, pickup: string, destination: string, km: float, round_trip: bool}>
 */
function costingFlaggedBookings(PDO $pdo, DateTime $from, DateTime $to, float $limit): array
{
    $leg = COSTING_LEG_KM_SQL;
    $stmt = $pdo->prepare(
        "SELECT b.id, b.trip_date, b.original_pickup, b.original_destination, b.distance_km,
                b.is_round_trip, b.is_same_day_return, c.name AS client
         FROM bookings b LEFT JOIN contacts c ON c.id = b.contact_id
         WHERE b.driver_id IS NULL AND b.trip_date BETWEEN ? AND ? AND $leg > CAST(? AS DECIMAL(10,2))
         ORDER BY b.trip_date, b.start_time"
    );
    $stmt->execute([$from->format('Y-m-d'), $to->format('Y-m-d'), $limit]);
    $list = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $list[] = [
            'id' => (int) $r['id'], 'trip_date' => $r['trip_date'], 'client' => (string) $r['client'],
            'pickup' => (string) $r['original_pickup'], 'destination' => (string) $r['original_destination'],
            'km' => (float) $r['distance_km'], 'round_trip' => (bool) ($r['is_round_trip'] || $r['is_same_day_return']),
        ];
    }
    return $list;
}

/**
 * "Check bookings": recalculate the saved km of your own bookings in the period that are over $limit one way or
 * have no km, and of every booking in the period of a client whose GPS pin was deleted or moved
 * (contacts.location_changed_at), with the same address rules as saving the booking (modules/Bookings/api/index.php,
 * update). Only distance_km changes, and only when Google gives a distance. A client's mark is cleared once all their
 * bookings in the period are checked. Stops after $seconds so the host does not time out; $skip holds ids already
 * checked in this round, and the result says how many are left.
 * @return array{checked: int[], changed: int, failed: int, left: int, pin_clients: int, pin_bookings: int}
 */
function costingRecheckBookings(PDO $pdo, DateTime $from, DateTime $to, float $limit, array $skip, int $seconds = 20): array
{
    $leg = COSTING_LEG_KM_SQL;
    $range = [$from->format('Y-m-d'), $to->format('Y-m-d')];
    $cols = "b.id, b.contact_id, b.original_pickup, b.original_destination, b.distance_km, b.is_round_trip, b.is_same_day_return";
    $stmt = $pdo->prepare(
        "SELECT $cols FROM bookings b
         WHERE b.driver_id IS NULL AND b.trip_date BETWEEN ? AND ?
           AND (b.distance_km IS NULL OR b.distance_km <= 0 OR " . str_replace('distance_km', 'b.distance_km', $leg) . " > CAST(? AS DECIMAL(10,2)))
         ORDER BY b.trip_date, b.start_time"
    );
    $stmt->execute([$range[0], $range[1], $limit]);
    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[(int) $r['id']] = $r;
    }

    // Clients whose pin was deleted or moved: all their bookings in the period (none before migration 20261217_2230)
    $pinRows = [];
    try {
        $stmt = $pdo->prepare(
            "SELECT $cols FROM bookings b JOIN contacts c ON c.id = b.contact_id
             WHERE c.location_changed_at IS NOT NULL AND b.trip_date BETWEEN ? AND ?
             ORDER BY b.trip_date, b.start_time"
        );
        $stmt->execute($range);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $pinRows[(int) $r['id']] = $r;
        }
        $marked = $pdo->query("SELECT id FROM contacts WHERE location_changed_at IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        $marked = [];
    }
    $all = $rows + $pinRows;
    $todo = array_values(array_filter($all, fn($r) => !in_array((int) $r['id'], $skip, true)));

    $update = $pdo->prepare("UPDATE bookings SET distance_km = ? WHERE id = ?");
    $started = time();
    $checked = [];
    $changed = 0;
    $failed = 0;
    foreach ($todo as $r) {
        if (time() - $started >= $seconds) {
            break;
        }
        $checked[] = (int) $r['id'];
        $km = calculateResolvedLegDistance($pdo, fetchClientForLocation($pdo, (int) $r['contact_id']),
            (string) $r['original_pickup'], (string) $r['original_destination'])['km'];
        if ($km === null) {
            $failed++;
            continue;
        }
        if ($r['is_round_trip'] || $r['is_same_day_return']) {
            $km = round($km * 2, 1);
        }
        if ($r['distance_km'] === null || abs((float) $r['distance_km'] - $km) >= 0.1) {
            $update->execute([$km, (int) $r['id']]);
            $changed++;
        }
    }

    // Clear the mark of each marked client with nothing left to check in this round
    $done = array_merge($skip, $checked);
    $leftByClient = [];
    foreach ($pinRows as $id => $r) {
        if (!in_array($id, $done, true)) {
            $leftByClient[(int) $r['contact_id']] = true;
        }
    }
    if ($marked) {
        $clear = $pdo->prepare("UPDATE contacts SET location_changed_at = NULL WHERE id = ?");
        foreach ($marked as $clientId) {
            if (!isset($leftByClient[(int) $clientId])) {
                $clear->execute([(int) $clientId]);
            }
        }
    }

    return [
        'checked' => $checked, 'changed' => $changed, 'failed' => $failed, 'left' => count($todo) - count($checked),
        'pin_clients' => count($marked), 'pin_bookings' => count(array_intersect(array_keys($pinRows), $checked)),
    ];
}

/** Price per km at or above this many times the rate per km of the day puts a booking on "Possible return trips" */
const COSTING_RETURN_RATIO = 1.4;

/**
 * Possible return trips: your own one-way bookings in the period (not round trip, not an airport trip as those already
 * count twice, km saved and not over $limit, not looked at before) whose price per km is at least COSTING_RETURN_RATIO times the rate per km of that day.
 * The price leaves out the after-hours surcharge. Highest ratio first.
 * Needs the costing_return_checks table (migration 20261215_1330); throws PDOException without it.
 * @return array{list: array<int, array>, below: int}  below = bookings checked but under the ratio
 */
function costingPossibleReturns(PDO $pdo, DateTime $from, DateTime $to, float $limit): array
{
    $stmt = $pdo->prepare(
        "SELECT b.id, b.trip_date, b.original_pickup, b.original_destination, b.distance_km,
                b.cost - COALESCE(b.after_hours_charge, 0) AS price, c.name AS client
         FROM bookings b
         LEFT JOIN contacts c ON c.id = b.contact_id
         LEFT JOIN costing_return_checks r ON r.booking_id = b.id
         WHERE b.driver_id IS NULL AND b.trip_date BETWEEN ? AND ?
           AND b.is_round_trip = 0 AND b.is_same_day_return = 0
           AND b.distance_km > 0 AND b.distance_km <= CAST(? AS DECIMAL(10,2))
           AND r.booking_id IS NULL
           AND b.original_pickup NOT LIKE '%airport%' AND b.original_destination NOT LIKE '%airport%'"
    );
    $stmt->execute([$from->format('Y-m-d'), $to->format('Y-m-d'), $limit]);
    $rates = [];
    $list = [];
    $below = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $date = $r['trip_date'];
        if (!isset($rates[$date])) {
            $rates[$date] = (float) getHistoricalVariable($pdo, 'rate_per_km', $date);
        }
        $rate = $rates[$date];
        $perKm = (float) $r['price'] / (float) $r['distance_km'];
        if ($rate <= 0 || $perKm < $rate * COSTING_RETURN_RATIO) {
            $below++;
            continue;
        }
        $list[] = [
            'id' => (int) $r['id'], 'trip_date' => $date, 'client' => (string) $r['client'],
            'pickup' => (string) $r['original_pickup'], 'destination' => (string) $r['original_destination'],
            'km' => (float) $r['distance_km'], 'price' => (float) $r['price'], 'per_km' => $perKm, 'ratio' => $perKm / $rate,
        ];
    }
    usort($list, fn($a, $b) => $b['ratio'] <=> $a['ratio']);
    return ['list' => $list, 'below' => $below];
}

/**
 * Answer one row of "Possible return trips". 'return' ticks round trip and doubles the saved km (the price is not
 * touched); 'not_return' changes nothing on the booking. Either way the booking leaves the list.
 * Only your own one-way bookings can be marked. Returns false when the booking could not be marked.
 */
function costingAnswerReturn(PDO $pdo, int $bookingId, string $verdict): bool
{
    if (!in_array($verdict, ['return', 'not_return'], true) || $bookingId <= 0) {
        return false;
    }
    $pdo->beginTransaction();
    try {
        if ($verdict === 'return') {
            $stmt = $pdo->prepare(
                "UPDATE bookings SET is_round_trip = 1, distance_km = ROUND(distance_km * 2, 1)
                 WHERE id = ? AND driver_id IS NULL AND is_round_trip = 0 AND is_same_day_return = 0"
            );
            $stmt->execute([$bookingId]);
            if ($stmt->rowCount() !== 1) {
                $pdo->rollBack();
                return false;
            }
        }
        $now = (new DateTime('now', new DateTimeZone(TIME_ZONE)))->format('Y-m-d H:i:s');
        $pdo->prepare("REPLACE INTO costing_return_checks (booking_id, verdict, checked_at) VALUES (?, ?, ?)")
            ->execute([$bookingId, $verdict, $now]);
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** costingPossibleReturns(), or null while the costing_return_checks table does not exist yet */
function costingReturnsOrNull(PDO $pdo, DateTime $from, DateTime $to, float $limit): ?array
{
    try {
        return costingPossibleReturns($pdo, $from, $to, $limit);
    } catch (PDOException $e) {
        logWarning('COSTING', 'Possible return trips not shown (Database Update 20261215_1330 not run?)', ['error' => $e->getMessage()]);
        return null;
    }
}

/** Fuel reference step: a month's pump price is rounded up to the next multiple of this (Quentin: R5 on 2026-12-15, trying R2 from 2026-12-16) */
const COSTING_FUEL_STEP = 2;

/** A pump price rounded up to the next COSTING_FUEL_STEP rand (with R2: R21.50 -> R22, R22.00 -> R22, R22.10 -> R24) */
function costingFuelReference(float $price): float
{
    return ceil(round($price, 2) / COSTING_FUEL_STEP) * COSTING_FUEL_STEP;
}

/**
 * The fuel price month by month for the last $months months and this one: the price of the first fill-up on or after
 * the month's first Thursday (the new government price starts on the first Wednesday; Quentin counts from the Thursday),
 * and that price rounded up (costingFuelReference()). A month with no fill-up from its first Thursday has price null.
 * @return array<int, array{month: DateTime, start: DateTime, price: ?float, date: ?DateTime, reference: ?float}> oldest first
 */
function costingFuelMonths(PDO $pdo, int $months): array
{
    $tz = new DateTimeZone(TIME_ZONE);
    $stmt = $pdo->prepare(
        "SELECT fuel_price, log_timestamp FROM fuel_logs
         WHERE fuel_price > 0 AND log_timestamp >= ? AND log_timestamp < ?
         ORDER BY log_timestamp LIMIT 1"
    );
    $list = [];
    for ($i = $months; $i >= 0; $i--) {
        $month = new DateTime('first day of this month', $tz);
        $month->setTime(0, 0, 0)->modify('-' . $i . ' months');
        $start = (clone $month)->modify('first thursday of this month');
        $start->setTime(0, 0, 0);
        $next = (clone $month)->modify('first day of next month');
        $stmt->execute([$start->getTimestamp(), $next->getTimestamp()]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $date = null;
        if ($row) {
            $date = new DateTime('@' . (int) $row['log_timestamp']);
            $date->setTimezone($tz);
        }
        $price = $row ? (float) $row['fuel_price'] : null;
        $list[] = [
            'month' => $month, 'start' => $start, 'price' => $price, 'date' => $date,
            'reference' => $price !== null ? costingFuelReference($price) : null,
        ];
    }
    return $list;
}

/** Everything the Rate Check page shows, for the last $weeks complete weeks */
function costingRateCheck(PDO $pdo, int $weeks, int $months): array
{
    $period = costingPeriod($weeks);
    $fuel = costingFuel($pdo, $period['from'], $period['to']);
    $uberWeeks = costingUberWeeks($pdo, $period['mondays']);
    $limit = getDistanceWarningKm($pdo);
    $apexWeeks = costingApexWeeks($pdo, $period['mondays'], $limit);

    $consumption = $fuel['km'] > 0 ? $fuel['litres'] / $fuel['km'] : null;       // litres per km
    $fuelPerKm = ($consumption !== null && $fuel['price'] !== null) ? $consumption * $fuel['price'] : null;
    $carKmWeek = $fuel['km'] / $weeks;
    $fuelWeek = $fuelPerKm !== null ? $carKmWeek * $fuelPerKm : null;

    $logged = array_filter($uberWeeks, fn($w) => $w['logged']);
    $shortfallWeek = count($logged) > 0 ? array_sum(array_column($logged, 'shortfall')) / count($logged) : 0.0;

    $apexKm = array_sum(array_column($apexWeeks, 'km'));
    $apexKmWeek = $apexKm / $weeks;
    $coverWeek = $fuelWeek !== null ? $fuelWeek + $shortfallWeek : null;
    $basicRate = ($coverWeek !== null && $apexKmWeek > 0) ? $coverWeek / $apexKmWeek : null;

    return [
        'weeks'          => $weeks,
        'period'         => $period,
        'fuel'           => $fuel,
        'consumption'    => $consumption,
        'fuel_per_km'    => $fuelPerKm,
        'car_km_week'    => $carKmWeek,
        'fuel_week'      => $fuelWeek,
        'uber_weeks'     => $uberWeeks,
        'uber_logged'    => count($logged),
        'rental_total'   => array_sum(array_column($logged, 'rental')),
        'card_total'     => array_sum(array_column($logged, 'card')),
        'shortfall_week' => $shortfallWeek,
        'apex_weeks'     => $apexWeeks,
        'apex_km'        => $apexKm,
        'apex_bookings'  => array_sum(array_column($apexWeeks, 'bookings')),
        'airport'        => array_sum(array_column($apexWeeks, 'airport')),
        'airport_km'     => array_sum(array_column($apexWeeks, 'airport_km')),
        'apex_missing'   => array_sum(array_column($apexWeeks, 'missing')),
        'limit'          => $limit,
        'flagged'        => costingFlaggedBookings($pdo, $period['from'], $period['to'], $limit),
        'returns'        => costingReturnsOrNull($pdo, $period['from'], $period['to'], $limit),
        'apex_km_week'   => $apexKmWeek,
        'cover_week'     => $coverWeek,
        'basic_rate'     => $basicRate,
        'current_rate'   => (float) getSystemVariable($pdo, 'rate_per_km'),
        'fuel_months'    => costingFuelMonths($pdo, $months - 1),   // the months in effect, this month included
    ];
}
