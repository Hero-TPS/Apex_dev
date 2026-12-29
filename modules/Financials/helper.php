<?php
// modules/Financials/helper.php

if (!defined('ROOT_DIR')) {
    die('Direct access not allowed');
}

/**
 * Count number of billing weeks (Mon–Sun) that start within a given month.
 */
function getWeeksInMonth(int $year, int $month): int
{
    $tz = new DateTimeZone(TIME_ZONE);
    $start = new DateTime("$year-$month-01", $tz);
    $end   = new DateTime("$year-$month-01", $tz);
    $end->modify('last day of this month');

    $mondays = 0;
    $current = clone $start;
    if ($current->format('N') !== '1') {
        $current->modify('next monday');
    }
    while ($current <= $end) {
        $mondays++;
        $current->modify('+1 week');
    }
    return $mondays;
}

/**
 * First day of the first month with any figures (Uber, fuel or a booking), or null when there are none.
 * Used by: modules/Financials/index.php
 */
function financialsFirstMonth(PDO $pdo): ?DateTime
{
    $tz = new DateTimeZone(TIME_ZONE);
    $first = null;
    foreach (["SELECT MIN(week_start) FROM uber_income", "SELECT MIN(log_timestamp) FROM fuel_logs"] as $sql) {
        $unix = (int) $pdo->query($sql)->fetchColumn();
        if ($unix > 0) {
            $date = (new DateTime('@' . $unix))->setTimezone($tz);
            $first = $first === null ? $date : min($first, $date);
        }
    }
    $trip = $pdo->query("SELECT MIN(trip_date) FROM bookings WHERE trip_date > '2000-01-01'")->fetchColumn();
    if ($trip) {
        $date = new DateTime($trip, $tz);
        $first = $first === null ? $date : min($first, $date);
    }
    return $first === null ? null : new DateTime($first->format('Y-m-01'), $tz);
}

/**
 * The month bar: previous month, the month (tap it to pick one), next month. assets/js/month-nav.js changes the month
 * without reloading the page: it replaces #monthBody, which the page must have around everything that belongs to the
 * month. Without JavaScript the buttons are plain ?month=YYYY-MM links.
 * Used by: modules/Financials/index.php, modules/Financials/last_year.php
 */
function renderMonthNav(DateTime $month, DateTime $first, DateTime $last, string $note = ''): string
{
    $button = function (string $id, DateTime $to, string $text) use ($first, $last): string {
        $hidden = ($to < $first || $to > $last) ? ' style="display:none"' : '';
        return '<span class="at-month-side"><a id="' . $id . '" class="page-action-btn back" href="?month=' . $to->format('Y-m') . '"'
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
 * Calculate km driven in a period using odometer delta.
 *
 * Returns the difference between the last odo_km on or before $endUnix
 * and the last odo_km strictly before $startUnix.
 * Returns 0.0 if insufficient data exists.
 *
 * This avoids the trip_km boundary problem where a fill-up's trip_km
 * spans across a week/month boundary and distorts efficiency metrics
 * (km/l, l/100km, cost/km, income/km).
 */
function getOdoKmForPeriod(PDO $pdo, int $startUnix, int $endUnix): float
{
    // Odometer at end of period (last fill-up on or before period end)
    $stmt = $pdo->prepare(
        "SELECT odo_km FROM fuel_logs WHERE log_timestamp <= ? ORDER BY log_timestamp DESC LIMIT 1"
    );
    $stmt->execute([$endUnix]);
    $endOdo = $stmt->fetchColumn();

    if ($endOdo === false) {
        return 0.0; // No fuel data at all
    }

    // Odometer just before start of period (last fill-up before period start)
    $stmt = $pdo->prepare(
        "SELECT odo_km FROM fuel_logs WHERE log_timestamp < ? ORDER BY log_timestamp DESC LIMIT 1"
    );
    $stmt->execute([$startUnix]);
    $startOdo = $stmt->fetchColumn();

    if ($startOdo === false) {
        $startOdo = 0.0; // No prior entry — assume starting from zero
    }

    $delta = (float) $endOdo - (float) $startOdo;
    return $delta > 0.0 ? $delta : 0.0;
}

/**
 * The Uber entry of the week that starts on this Monday, or null. Some entries are not saved at exactly Monday 00:00
 * SAST (saved from another time zone), so any entry from half a day before the Monday up to half a day before the
 * next Monday counts; the one closest to the Monday wins.
 * Used by: getWeeklyMetrics(), lastYearWeeks() in last_year_helper.php
 */
function findUberWeek(PDO $pdo, int $mondayUnix): ?array
{
    $stmt = $pdo->prepare(
        "SELECT id, total_income, cash_received, total_trips, rental_override
         FROM uber_income WHERE week_start >= ? AND week_start < ?
         ORDER BY ABS(CAST(week_start AS SIGNED) - ?) LIMIT 1"
    );
    $stmt->execute([$mondayUnix - 43200, $mondayUnix - 43200 + 7 * 86400, $mondayUnix]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * Get financial metrics for a single week (Mon–Sun, SAST).
 *
 * @param  PDO $pdo
 * @param  int $startUnix  Unix timestamp of Monday 00:00 SAST
 * @param  int $endUnix    Unix timestamp of Sunday 23:59:59 SAST
 * @return array
 */
function getWeeklyMetrics(PDO $pdo, int $startUnix, int $endUnix): array
{
    $tz = new DateTimeZone(TIME_ZONE);

    // Build SAST date strings for bookings (DATE column)
    $startDateObj = new DateTime('@' . $startUnix);
    $startDateObj->setTimezone($tz);
    $endDateObj = clone $startDateObj;
    $endDateObj->modify('+6 days');

    $startDateStr = $startDateObj->format('Y-m-d');
    $endDateStr   = $endDateObj->format('Y-m-d');

    // === BOOKINGS ===
    // When a driver is assigned, only the commission (booking_fee) counts as
    // income here — even when it's explicitly R0 (no_booking_fee) — not the
    // full trip cost, which goes to the driver. COALESCE(booking_fee, cost)
    // alone can't tell "no driver" from "driver, zero fee" apart since both
    // store NULL/0 differently, so branch on driver_id explicitly.
    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(
            CASE WHEN driver_id IS NOT NULL THEN COALESCE(booking_fee, 0) ELSE cost END
         ), 0) AS income, COUNT(*) AS trips
         FROM bookings WHERE trip_date BETWEEN ? AND ?"
    );
    $stmt->execute([$startDateStr, $endDateStr]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $bookingIncome = (float) $row['income'];
    $bookingTrips  = (int)   $row['trips'];

    // === UBER income ===
    $uber = findUberWeek($pdo, $startUnix);

    $uberIncome   = (float) ($uber['total_income']  ?? 0);
    $uberCash     = (float) ($uber['cash_received'] ?? 0);
    $uberTrips    = (int)   ($uber['total_trips']   ?? 0);
    $uberIncomeId = $uber['id'] ?? null;

    // === UBER additional costs (car wash, tolls, etc.) ===
    $uberAdditionalCosts = 0.0;
    if ($uberIncomeId !== null) {
        $stmt = $pdo->prepare(
            "SELECT COALESCE(SUM(amount), 0) AS total
             FROM uber_additional_costs WHERE uber_income_id = ?"
        );
        $stmt->execute([$uberIncomeId]);
        $uberAdditionalCosts = (float) $stmt->fetchColumn();
    }

    // === FUEL: cost and litres by fill-up timestamp (actual spend this week) ===
    $fuelEndObj = clone $endDateObj;
    $fuelEndObj->setTime(23, 59, 59);
    $fuelStart = $startDateObj->getTimestamp();
    $fuelEnd   = $fuelEndObj->getTimestamp();

    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(total_cost), 0) AS cost,
                COALESCE(SUM(total_cost / NULLIF(fuel_price, 0)), 0) AS liters
         FROM fuel_logs WHERE log_timestamp BETWEEN ? AND ?"
    );
    $stmt->execute([$fuelStart, $fuelEnd]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $fuelCost   = (float) $row['cost'];
    $fuelLiters = (float) $row['liters'];

    // === KM driven: odometer delta (avoids trip_km boundary distortion) ===
    $totalTripKm = getOdoKmForPeriod($pdo, $fuelStart, $fuelEnd);

    // === CAR RENTAL (override, if set in Uber for this week — else the
    //     rate as it stood this week via historical lookup) ===
    $carRental = resolveCarRentalForWeek($pdo, $uber['rental_override'] ?? null, $endDateStr);

    // === CALCULATIONS ===
    $totalIncome    = $bookingIncome + $uberIncome;
    $totalTrips     = $bookingTrips + $uberTrips;
    $totalExpenses  = $fuelCost + $carRental + $uberAdditionalCosts;
    $netProfit      = $totalIncome - $totalExpenses;
    $uberPayout     = $uberIncome - $uberCash - $carRental;
    $incomePerTrip  = ($totalTrips  > 0) ? ($totalIncome   / $totalTrips)  : 0.0;
    $costPerKm      = ($totalTripKm > 0) ? ($totalExpenses / $totalTripKm) : 0.0;
    $incomePerKm    = ($totalTripKm > 0) ? ($totalIncome   / $totalTripKm) : 0.0;
    $fuelCostPerKm  = ($totalTripKm > 0) ? ($fuelCost      / $totalTripKm) : 0.0;
    $fuelKmPerL     = ($fuelLiters  > 0) ? ($totalTripKm   / $fuelLiters)  : 0.0;
    $fuelL100Km     = ($totalTripKm > 0) ? ($fuelLiters    / $totalTripKm * 100) : 0.0;

    return [
        'uber_income'           => $uberIncome,
        'booking_income'        => $bookingIncome,
        'total_income'          => $totalIncome,
        'uber_cash'             => $uberCash,
        'uber_payout'           => $uberPayout,
        'uber_trips'            => $uberTrips,
        'uber_additional_costs' => $uberAdditionalCosts,
        'fuel_cost'             => $fuelCost,
        'fuel_liters'           => $fuelLiters,
        'car_rental'            => $carRental,
        'total_expenses'        => $totalExpenses,
        'booking_trips'         => $bookingTrips,
        'total_trips'           => $totalTrips,
        'total_trip_km'         => $totalTripKm,
        'income_per_trip'       => $incomePerTrip,
        'cost_per_km'           => $costPerKm,
        'net_profit'            => $netProfit,
        'income_per_km'         => $incomePerKm,
        'fuel_cost_per_km'      => $fuelCostPerKm,
        'fuel_km_per_l'         => $fuelKmPerL,
        'fuel_l_per_100km'      => $fuelL100Km,
    ];
}

/**
 * Get financial metrics for an entire calendar month (SAST).
 *
 * Fuel cost and litres are summed across billing weeks (Mon–Sun) whose Monday
 * falls within this month, using the full week range (no month-end cap), so
 * fill-ups in the next calendar month that belong to a billing week starting
 * this month are correctly attributed here.
 *
 * km driven (total_trip_km) is derived from the odometer delta between the
 * start and end of the calendar month, completely avoiding the trip_km
 * boundary distortion where a fill-up's trip_km spans a month boundary.
 */
function getMonthlyMetrics(PDO $pdo, int $year, int $month): array
{
    $tz = new DateTimeZone(TIME_ZONE);

    $startDate = new DateTime("$year-$month-01", $tz);
    $endDate   = clone $startDate;
    $endDate->modify('last day of this month');

    $startDateStr = $startDate->format('Y-m-d');
    $endDateStr   = $endDate->format('Y-m-d');

    // === BOOKINGS ===
    // Same driver-commission-vs-cost logic as getWeeklyMetrics() — see comment there.
    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(
            CASE WHEN driver_id IS NOT NULL THEN COALESCE(booking_fee, 0) ELSE cost END
         ), 0) AS income, COUNT(*) AS trips
         FROM bookings WHERE trip_date BETWEEN ? AND ?"
    );
    $stmt->execute([$startDateStr, $endDateStr]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $bookingIncome = (float) $row['income'];
    $bookingTrips  = (int)   $row['trips'];

    // === UBER income (all weeks whose Monday falls within this month) ===
    $startUnix = $startDate->getTimestamp();
    $endUnix   = (clone $endDate)->setTime(23, 59, 59)->getTimestamp();

    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(total_income), 0) AS income,
                COALESCE(SUM(cash_received), 0)  AS cash,
                COALESCE(SUM(total_trips),   0)  AS trips
         FROM uber_income WHERE week_start BETWEEN ? AND ?"
    );
    $stmt->execute([$startUnix, $endUnix]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $uberIncome = (float) $row['income'];
    $uberCash   = (float) $row['cash'];
    $uberTrips  = (int)   $row['trips'];

    // === UBER additional costs (car wash, tolls, etc.) ===
    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(uac.amount), 0) AS total
         FROM uber_additional_costs uac
         JOIN uber_income ui ON uac.uber_income_id = ui.id
         WHERE ui.week_start BETWEEN ? AND ?"
    );
    $stmt->execute([$startUnix, $endUnix]);
    $uberAdditionalCosts = (float) $stmt->fetchColumn();

    // === FUEL and CAR RENTAL: summed across billing weeks whose Monday falls
    //     in this month. Fuel uses the full Mon–Sun range per week (no
    //     month-end cap) so fill-ups in the next calendar month that belong
    //     to a billing week starting this month are correctly attributed
    //     here. Car rental is resolved per-week (not rate × week-count) so
    //     that a rate change partway through the month prices each week at
    //     whatever was actually in effect for it.
    $fuelCost   = 0.0;
    $fuelLiters = 0.0;
    $carRental  = 0.0;

    $fuelWeekCurrent = new DateTime("$year-$month-01", $tz);
    if ($fuelWeekCurrent->format('N') !== '1') {
        $fuelWeekCurrent->modify('next monday');
    }
    $fuelLastDay = clone $endDate;

    while ($fuelWeekCurrent <= $fuelLastDay) {
        $wMonday = clone $fuelWeekCurrent;
        $wMonday->setTime(0, 0, 0);

        $wSunday = clone $wMonday;
        $wSunday->modify('+6 days');
        $wSunday->setTime(23, 59, 59);

        $stmt = $pdo->prepare(
            "SELECT COALESCE(SUM(total_cost), 0) AS cost,
                    COALESCE(SUM(total_cost / NULLIF(fuel_price, 0)), 0) AS liters
             FROM fuel_logs WHERE log_timestamp BETWEEN ? AND ?"
        );
        $stmt->execute([$wMonday->getTimestamp(), $wSunday->getTimestamp()]);
        $fRow = $stmt->fetch(PDO::FETCH_ASSOC);
        $fuelCost   += (float) $fRow['cost'];
        $fuelLiters += (float) $fRow['liters'];

        $overrideStmt = $pdo->prepare("SELECT rental_override FROM uber_income WHERE week_start = ?");
        $overrideStmt->execute([$wMonday->getTimestamp()]);
        $rentalOverride = $overrideStmt->fetchColumn();
        $carRental += resolveCarRentalForWeek(
            $pdo,
            $rentalOverride === false ? null : $rentalOverride,
            $wSunday->format('Y-m-d')
        );

        $fuelWeekCurrent->modify('+1 week');
    }

    // === KM driven: odometer delta for the full calendar month.
    //     Uses the last odo reading on/before month end minus the last odo
    //     reading before month start — unaffected by fill-up timing.
    $totalTripKm = getOdoKmForPeriod($pdo, $startUnix, $endUnix);

    // === CALCULATIONS ===
    $totalIncome    = $bookingIncome + $uberIncome;
    $totalTrips     = $bookingTrips + $uberTrips;
    $totalExpenses  = $fuelCost + $carRental + $uberAdditionalCosts;
    $netProfit      = $totalIncome - $totalExpenses;
    $uberPayout     = $uberIncome - $uberCash - $carRental;
    $incomePerTrip  = ($totalTrips  > 0) ? ($totalIncome   / $totalTrips)  : 0.0;
    $costPerKm      = ($totalTripKm > 0) ? ($totalExpenses / $totalTripKm) : 0.0;
    $incomePerKm    = ($totalTripKm > 0) ? ($totalIncome   / $totalTripKm) : 0.0;
    $fuelCostPerKm  = ($totalTripKm > 0) ? ($fuelCost      / $totalTripKm) : 0.0;
    $fuelKmPerL     = ($fuelLiters  > 0) ? ($totalTripKm   / $fuelLiters)  : 0.0;
    $fuelL100Km     = ($totalTripKm > 0) ? ($fuelLiters    / $totalTripKm * 100) : 0.0;

    return [
        'uber_income'           => $uberIncome,
        'booking_income'        => $bookingIncome,
        'total_income'          => $totalIncome,
        'uber_cash'             => $uberCash,
        'uber_payout'           => $uberPayout,
        'uber_trips'            => $uberTrips,
        'uber_additional_costs' => $uberAdditionalCosts,
        'fuel_cost'             => $fuelCost,
        'fuel_liters'           => $fuelLiters,
        'car_rental'            => $carRental,
        'total_expenses'        => $totalExpenses,
        'booking_trips'         => $bookingTrips,
        'total_trips'           => $totalTrips,
        'total_trip_km'         => $totalTripKm,
        'income_per_trip'       => $incomePerTrip,
        'cost_per_km'           => $costPerKm,
        'net_profit'            => $netProfit,
        'income_per_km'         => $incomePerKm,
        'fuel_cost_per_km'      => $fuelCostPerKm,
        'fuel_km_per_l'         => $fuelKmPerL,
        'fuel_l_per_100km'      => $fuelL100Km,
    ];
}

/**
 * Return an array of weekly metric snapshots for drill-down within a month.
 * Calls getWeeklyMetrics() which already uses odometer delta for km.
 */
function getWeeklyBreakdownForMonth(PDO $pdo, int $year, int $month): array
{
    $tz   = new DateTimeZone(TIME_ZONE);
    $weeks = [];

    $firstDay = new DateTime("$year-$month-01", $tz);
    if ($firstDay->format('N') !== '1') {
        $firstDay->modify('next monday');
    }
    $lastDay = new DateTime("$year-$month-01", $tz);
    $lastDay->modify('last day of this month');

    $today   = new DateTime('now', $tz);
    $current = clone $firstDay;
    while ($current <= $lastDay) {
        $monday = clone $current;
        $monday->setTime(0, 0, 0);

        // Use the full billing week (Mon–Sun) — no month-end cap — so that
        // metrics cover all days that belong to this week, including any tail
        // days that fall in the next calendar month.
        $sunday = clone $monday;
        $sunday->modify('+6 days');
        $sunday->setTime(23, 59, 59);

        $startUnix = $monday->getTimestamp();
        $endUnix   = $sunday->getTimestamp();

        $weekData                   = getWeeklyMetrics($pdo, $startUnix, $endUnix);
        $weekData['monday']         = $startUnix;
        $weekData['sunday']         = $endUnix;
        $weekData['display_sunday'] = $endUnix;
        $weekData['in_progress']    = ($sunday > $today);
        $weeks[]                    = $weekData;

        $current->modify('+1 week');
    }

    return $weeks;
}
