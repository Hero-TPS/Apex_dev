<?php
// modules/Financials/last_year_helper.php
// Compare to Last Year: a month's Mon-Sun weeks against the same weeks last year (364 days earlier, so a Monday
// meets a Monday and the holidays line up), and what is still needed to match last year's income after costs.
// Read only. The figures per week come from getWeeklyMetrics(), the same as the weeks on the Financial Summary.
// Used by: modules/Financials/last_year.php

if (!defined('ROOT_DIR')) {
    die('Direct access not allowed');
}

/** A finished week without an Uber entry waits this many days for one; after that it counts as a week without Uber. */
const LASTYEAR_UBER_WAIT_DAYS = 14;

/** The lines that make up the income after costs: metric key => [label, 1 for income or -1 for a cost] */
const LASTYEAR_LINES = [
    'booking_income'        => ['Apex', 1],
    'uber_income'           => ['Uber', 1],
    'fuel_cost'             => ['Fuel', -1],
    'car_rental'            => ['Car rental', -1],
    'uber_additional_costs' => ['Vehicle costs', -1],
];

/**
 * First day of the first month that can be compared: a year after both Uber and fuel were being logged. A month whose
 * first week has no last year yet is skipped, so logging from 1 December starts the comparison at December.
 */
function lastYearFirstMonth(PDO $pdo): ?DateTime
{
    $uber = $pdo->query("SELECT MIN(week_start) FROM uber_income")->fetchColumn();
    $fuel = $pdo->query("SELECT MIN(log_timestamp) FROM fuel_logs")->fetchColumn();
    if (!$uber || !$fuel) {
        return null;
    }
    $first = new DateTime('@' . max((int) $uber, (int) $fuel));
    $first->setTimezone(new DateTimeZone(TIME_ZONE));
    $month = (clone $first)->modify('+364 days')->modify('first day of this month')->setTime(0, 0, 0);
    $sunday = (clone $month)->modify('-1 day')->modify('next monday')->modify('-358 days')->setTime(23, 59, 59);
    return $sunday < $first ? $month->modify('+1 month') : $month;
}

/**
 * The weeks that start in the month, each with this year's and last year's figures.
 * status: done (counted in the totals), waiting (finished, Uber not entered yet), running or future.
 * expected: this year's figures with last year's filled in for what is not known yet (Uber, fuel, vehicle costs).
 * @return array<int, array{monday: DateTime, sunday: DateTime, last_monday: DateTime, last_sunday: DateTime, status: string, now: array, last: array, expected: array}>
 */
function lastYearWeeks(PDO $pdo, DateTime $month, DateTime $now): array
{
    $monday = (clone $month)->setTime(0, 0, 0);
    if ($monday->format('N') !== '1') {
        $monday->modify('next monday');
    }
    $entry = $pdo->prepare("SELECT COUNT(*) FROM uber_income WHERE week_start = ?");
    $weeks = [];
    while ($monday->format('Y-m') === $month->format('Y-m')) {
        $sunday = (clone $monday)->modify('+6 days')->setTime(23, 59, 59);
        $lastMonday = (clone $monday)->modify('-364 days');
        $lastSunday = (clone $sunday)->modify('-364 days');
        $entry->execute([$monday->getTimestamp()]);
        $hasUber = (int) $entry->fetchColumn() > 0;

        if ($monday > $now) {
            $status = 'future';
        } elseif ($sunday >= $now) {
            $status = 'running';
        } elseif ($hasUber || (clone $sunday)->modify('+' . LASTYEAR_UBER_WAIT_DAYS . ' days') < $now) {
            $status = 'done';
        } else {
            $status = 'waiting';
        }

        $thisYear = getWeeklyMetrics($pdo, $monday->getTimestamp(), $sunday->getTimestamp());
        $lastYear = getWeeklyMetrics($pdo, $lastMonday->getTimestamp(), $lastSunday->getTimestamp());
        $expected = $thisYear;
        if ($status !== 'done') {
            if (!$hasUber) {
                $expected['uber_income'] = $lastYear['uber_income'];
                $expected['uber_additional_costs'] = $lastYear['uber_additional_costs'];
            }
            if ($status !== 'waiting') {
                $expected['fuel_cost'] = max($thisYear['fuel_cost'], $lastYear['fuel_cost']);
            }
        }

        $weeks[] = [
            'monday' => clone $monday, 'sunday' => $sunday, 'last_monday' => $lastMonday, 'last_sunday' => $lastSunday,
            'status' => $status, 'now' => $thisYear, 'last' => $lastYear, 'expected' => $expected,
        ];
        $monday->modify('+7 days');
    }
    return $weeks;
}

/** Add up the LASTYEAR_LINES of the given weeks for one side (now, last or expected), with 'income' = after costs. */
function lastYearTotals(array $weeks, string $side): array
{
    $totals = array_fill_keys(array_keys(LASTYEAR_LINES), 0.0) + ['income' => 0.0];
    foreach ($weeks as $week) {
        foreach (LASTYEAR_LINES as $key => [, $sign]) {
            $totals[$key] += $week[$side][$key];
            $totals['income'] += $sign * $week[$side][$key];
        }
    }
    return $totals;
}

/**
 * What the month needs to match last year's income after costs.
 * needed = the Apex income for the whole month that gets there, given the expected Uber and costs; have = Apex so far,
 * including what is booked; left = still to book (0 when already there); weeks = still to book per week that can still
 * take bookings (keyed as in $weeks), shared out by how far each is behind the same week last year.
 * @return array{target: float, needed: float, have: float, left: float, weeks: array<int, float>}
 */
function lastYearPlan(array $weeks): array
{
    $expected = lastYearTotals($weeks, 'expected');
    $target = lastYearTotals($weeks, 'last')['income'];
    $have = $expected['booking_income'];
    $needed = $target - ($expected['income'] - $have);
    $left = max(0.0, round($needed - $have));

    $gaps = [];
    foreach ($weeks as $i => $week) {
        if (in_array($week['status'], ['running', 'future'], true)) {
            $gaps[$i] = max(0.0, $week['last']['booking_income'] - $week['now']['booking_income']);
        }
    }
    $share = [];
    $sum = array_sum($gaps);
    $rest = $left;
    $lastKey = array_key_last($gaps);
    foreach ($gaps as $i => $gap) {
        $share[$i] = $i === $lastKey ? max(0.0, $rest) : round($sum > 0 ? $left * $gap / $sum : $left / count($gaps));
        $rest -= $share[$i];
    }
    return ['target' => $target, 'needed' => $needed, 'have' => $have, 'left' => $left, 'weeks' => $share];
}

/** Average income of your own bookings (no other driver) over the last 90 days; 0 when there are none. */
function lastYearAverageTrip(PDO $pdo, DateTime $now): float
{
    $stmt = $pdo->prepare("SELECT AVG(cost) FROM bookings WHERE driver_id IS NULL AND cost > 0 AND trip_date BETWEEN ? AND ?");
    $stmt->execute([(clone $now)->modify('-90 days')->format('Y-m-d'), $now->format('Y-m-d')]);
    return (float) $stmt->fetchColumn();
}

/** Prebookings from today in the given weeks that are not converted to a booking yet. @return array{trips: int, total: float} */
function lastYearPrebookings(PDO $pdo, array $weeks, DateTime $now): array
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) AS trips, COALESCE(SUM(cost), 0) AS total FROM prebookings
         WHERE converted_booking_id IS NULL AND trip_date BETWEEN ? AND ?"
    );
    $from = max($weeks[0]['monday']->format('Y-m-d'), $now->format('Y-m-d'));
    $stmt->execute([$from, end($weeks)['sunday']->format('Y-m-d')]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return ['trips' => (int) $row['trips'], 'total' => (float) $row['total']];
}

/**
 * Clients who travelled last year in the weeks that can still take bookings, and have no booking or open prebooking
 * in this month's weeks. Highest income last year first; archived clients are left out.
 * @return array<int, array{id: int, name: string, first_trip: string, trips: int, total: float}>
 */
function lastYearClientsToContact(PDO $pdo, array $weeks): array
{
    $open = array_values(array_filter($weeks, fn($w) => in_array($w['status'], ['running', 'future'], true)));
    if (!$open) {
        return [];
    }
    $from = $weeks[0]['monday']->format('Y-m-d');
    $to = end($weeks)['sunday']->format('Y-m-d');
    $stmt = $pdo->prepare(
        "SELECT c.id, c.name, MIN(b.trip_date) AS first_trip, COUNT(*) AS trips,
                SUM(CASE WHEN b.driver_id IS NOT NULL THEN COALESCE(b.booking_fee, 0) ELSE b.cost END) AS total
         FROM bookings b JOIN contacts c ON c.id = b.contact_id
         WHERE b.trip_date BETWEEN ? AND ? AND c.is_archived = 0
           AND NOT EXISTS (SELECT 1 FROM bookings n WHERE n.contact_id = c.id AND n.trip_date BETWEEN ? AND ?)
           AND NOT EXISTS (SELECT 1 FROM prebookings p WHERE p.contact_id = c.id AND p.converted_booking_id IS NULL
                           AND p.trip_date BETWEEN ? AND ?)
         GROUP BY c.id, c.name
         ORDER BY total DESC, first_trip"
    );
    $stmt->execute([
        $open[0]['last_monday']->format('Y-m-d'), end($open)['last_sunday']->format('Y-m-d'), $from, $to, $from, $to,
    ]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Whole rands: R1,234 or -R1,234 */
function lastYearRand(float $value): string
{
    $value = round($value);
    return ($value < 0 ? '-' : '') . 'R' . number_format(abs($value));
}

/** "7–13 Dec" or "28 Dec–3 Jan" */
function lastYearRange(DateTime $from, DateTime $to): string
{
    return $from->format($from->format('n') === $to->format('n') ? 'j' : 'j M') . '–' . $to->format('j M');
}

/** Grouped columns per week as SVG: last year in grey, this year in $color. $bars rows: [label, note, last, now]. */
function lastYearChart(array $bars, string $color, string $title): string
{
    $peak = max(1.0, ...array_merge(array_column($bars, 2), array_column($bars, 3)));
    $step = 10 ** floor(log10($peak));
    foreach ([1, 2, 4, 6, 8, 10] as $factor) {
        $top = $step * $factor;
        if ($top >= $peak) {
            break;
        }
    }
    $height = 84;
    $base = 8 + $height;
    $slot = 252 / max(1, count($bars));
    $svg = '';
    foreach ([0, $top / 2, $top] as $tick) {
        $y = round($base - $tick / $top * $height, 1);
        $svg .= '<line x1="38" x2="290" y1="' . $y . '" y2="' . $y . '"/>'
            . '<text x="33" y="' . ($y + 4) . '" text-anchor="end">' . number_format($tick) . '</text>';
    }
    foreach ($bars as $i => [$label, $note, $last, $now]) {
        $middle = round(38 + $slot * ($i + 0.5), 1);
        foreach ([[$last, '#9aa3ab', $middle - 21, 'last year'], [$now, $color, $middle + 1, 'this year']] as [$value, $fill, $x, $year]) {
            $bar = round(max(0, $value) / $top * $height, 1);
            if ($bar <= 0) {
                continue;
            }
            $round = min(4, $bar);
            $svg .= '<path fill="' . $fill . '" d="M' . $x . ' ' . $base . 'v-' . ($bar - $round) . 'q0-' . $round . ' 4-' . $round
                . 'h12q4 0 4 ' . $round . 'V' . $base . 'z"><title>' . htmlspecialchars($label . ', ' . $year . ': ' . lastYearRand($value)) . '</title></path>';
        }
        $svg .= '<text x="' . $middle . '" y="' . ($base + 15) . '" text-anchor="middle">' . htmlspecialchars($label) . '</text>';
        if ($note !== '') {
            $svg .= '<text x="' . $middle . '" y="' . ($base + 28) . '" text-anchor="middle">' . htmlspecialchars($note) . '</text>';
        }
    }
    return '<svg class="at-ly-chart" viewBox="0 0 296 ' . ($base + 32) . '" role="img" aria-label="' . htmlspecialchars($title) . '">' . $svg . '</svg>';
}
