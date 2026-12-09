<?php
// modules/Costing/helper.php
// Rate Check: the basic Apex rate per km (before profit), worked out from data the site already keeps.
//   Fuel per week  = car km per week x consumption (fuel logs) x the latest fill-up's fuel price
//   Shortfall      = car rental less Uber card income, averaged over the weeks that have an Uber entry
//   Apex km        = booking distances (base to base) of your own bookings, no other driver
//   Basic rate     = (fuel per week + shortfall per week) / Apex km per week
// Apex pays all the fuel (Uber's too) and the shortfall, so the fuel is not split between Uber and Apex here.
// Read only: nothing is saved, and no other module reads from here.
// Used by: modules/Costing/index.php

if (!defined('ROOT_DIR')) {
    die('Direct access not allowed');
}

/** Week counts offered on the page; the first is the default */
const COSTING_WEEK_CHOICES = [8, 4, 12];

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

/**
 * Apex km per week from your own bookings (no other driver), base to base as saved on the booking.
 * @return array<string, array{bookings: int, km: float, missing: int}> keyed by the Monday (Y-m-d)
 */
function costingApexWeeks(PDO $pdo, array $mondays): array
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) AS bookings, COALESCE(SUM(distance_km), 0) AS km,
                COALESCE(SUM(CASE WHEN distance_km IS NULL OR distance_km <= 0 THEN 1 ELSE 0 END), 0) AS missing
         FROM bookings WHERE driver_id IS NULL AND trip_date BETWEEN ? AND ?"
    );
    $weeks = [];
    foreach ($mondays as $monday) {
        $stmt->execute([$monday->format('Y-m-d'), (clone $monday)->modify('+6 days')->format('Y-m-d')]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $weeks[$monday->format('Y-m-d')] = ['bookings' => (int) $row['bookings'], 'km' => (float) $row['km'], 'missing' => (int) $row['missing']];
    }
    return $weeks;
}

/** Everything the Rate Check page shows, for the last $weeks complete weeks */
function costingRateCheck(PDO $pdo, int $weeks): array
{
    $period = costingPeriod($weeks);
    $fuel = costingFuel($pdo, $period['from'], $period['to']);
    $uberWeeks = costingUberWeeks($pdo, $period['mondays']);
    $apexWeeks = costingApexWeeks($pdo, $period['mondays']);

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
        'apex_missing'   => array_sum(array_column($apexWeeks, 'missing')),
        'apex_km_week'   => $apexKmWeek,
        'cover_week'     => $coverWeek,
        'basic_rate'     => $basicRate,
        'current_rate'   => (float) getSystemVariable($pdo, 'rate_per_km'),
    ];
}
