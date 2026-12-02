<?php
// includes/gps_report.php
// Reports on the GPS log: what one logging session covered, and a week compared with the income and fuel of
// that week. Read only, nothing here changes any table.
// A session is cut into stretches by its button presses: going to a pickup and the trip with the passenger
// count for that job (Uber or Apex), everything else is "between jobs" (slack time and driving after a drop off).
// Distance is worked out from the GPS points of gps_log inside each stretch.
// Used by: services/gps_report.php. Needs includes/gps_session.php for the event labels.

/** Points with a worse accuracy than this many metres are ignored for distance */
const GPS_REPORT_MAX_ACCURACY_M = 100;
/** A jump faster than this between two points is a GPS error, not driving */
const GPS_REPORT_MAX_SPEED_KMH = 200;
/** Gaps longer than this many seconds between two points are not counted as moving time */
const GPS_REPORT_MAX_GAP_SECONDS = 120;
/** Below this speed a stretch between two points is counted as standing still */
const GPS_REPORT_MIN_MOVING_KMH = 3;
/** Weeks of fuel logs used for the fuel cost per km */
const GPS_REPORT_FUEL_WEEKS = 8;

/** Distance in km between two coordinates */
function gpsReportDistanceKm(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $r = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
    return 2 * $r * asin(min(1.0, sqrt($a)));
}

/**
 * Everything the session report shows. Returns null when the session does not exist.
 * ['session', 'points', 'km', 'moving_minutes', 'segments' => [...], 'totals' => ['uber'|'apex'|'between' => [...]]]
 */
function gpsReportSession(PDO $pdo, int $sessionId, ?int $now = null): ?array
{
    $now = $now ?? time();
    $stmt = $pdo->prepare("SELECT * FROM gps_sessions WHERE id = ?");
    $stmt->execute([$sessionId]);
    $session = $stmt->fetch();
    if (!$session) {
        return null;
    }
    $start = strtotime($session['started_at']);
    $end = $session['ended_at'] !== null ? strtotime($session['ended_at']) : $now;

    // Cut the session into stretches at each event
    $segments = [];
    $cursor = $start;
    $cat = 'between';
    $label = 'Between jobs';
    foreach (gpsSessionEvents($pdo, $sessionId) as $event) {
        $at = max($start, min($end, strtotime($event['occurred_at'])));
        if ($at > $cursor) {
            $segments[] = ['cat' => $cat, 'label' => $label, 'from' => $cursor, 'to' => $at];
            $cursor = $at;
        }
        $parsed = gpsSessionParseType($event['event_type']);
        if ($parsed === null || $parsed['step'] === 3) {
            $cat = 'between';
            $label = 'Between jobs';
        } else {
            $cat = $parsed['job'];
            $job = GPS_SESSION_JOBS[$parsed['job']];
            $label = $parsed['step'] === 1 ? "Going to $job pickup" : "$job trip";
        }
    }
    if ($end > $cursor) {
        $segments[] = ['cat' => $cat, 'label' => $label, 'from' => $cursor, 'to' => $end];
    }
    foreach ($segments as &$segment) {
        $segment += ['km' => 0.0, 'moving_seconds' => 0, 'points' => 0];
    }
    unset($segment);

    // Walk the points once and give each step between two points to the stretch it ends in
    $pointStmt = $pdo->prepare(
        "SELECT recorded_at, latitude, longitude, accuracy_m FROM gps_log
         WHERE recorded_at BETWEEN ? AND ? ORDER BY recorded_at"
    );
    $pointStmt->execute([$start, $end]);
    $previous = null;
    $index = 0;
    $totalPoints = 0;
    foreach ($pointStmt as $point) {
        if ($point['accuracy_m'] !== null && (float) $point['accuracy_m'] > GPS_REPORT_MAX_ACCURACY_M) {
            continue;
        }
        $time = (int) $point['recorded_at'];
        while ($index < count($segments) - 1 && $time > $segments[$index]['to']) {
            $index++;
        }
        if (!$segments) {
            break;
        }
        $totalPoints++;
        $segments[$index]['points']++;
        if ($previous !== null) {
            $seconds = $time - $previous['time'];
            $km = gpsReportDistanceKm($previous['lat'], $previous['lon'], (float) $point['latitude'], (float) $point['longitude']);
            $speed = $seconds > 0 ? $km / ($seconds / 3600) : 0;
            if ($seconds > 0 && $speed <= GPS_REPORT_MAX_SPEED_KMH) {
                $segments[$index]['km'] += $km;
                if ($seconds <= GPS_REPORT_MAX_GAP_SECONDS && $speed >= GPS_REPORT_MIN_MOVING_KMH) {
                    $segments[$index]['moving_seconds'] += $seconds;
                }
            }
        }
        $previous = ['time' => $time, 'lat' => (float) $point['latitude'], 'lon' => (float) $point['longitude']];
    }

    $totals = [];
    foreach (['uber', 'apex', 'between'] as $code) {
        $totals[$code] = ['seconds' => 0, 'km' => 0.0, 'moving_seconds' => 0, 'jobs' => 0];
    }
    foreach ($segments as $segment) {
        $totals[$segment['cat']]['seconds'] += $segment['to'] - $segment['from'];
        $totals[$segment['cat']]['km'] += $segment['km'];
        $totals[$segment['cat']]['moving_seconds'] += $segment['moving_seconds'];
        if (preg_match('/^Going to/', $segment['label'])) {
            $totals[$segment['cat']]['jobs']++;
        }
    }

    return [
        'session'  => $session,
        'start'    => $start,
        'end'      => $end,
        'open'     => $session['ended_at'] === null,
        'points'   => $totalPoints,
        'km'       => array_sum(array_column($totals, 'km')),
        'segments' => $segments,
        'totals'   => $totals,
    ];
}

/** Monday 00:00 of the week that contains the given date (Y-m-d), as a DateTime in the site time zone */
function gpsReportMonday(?string $date): DateTime
{
    $tz = new DateTimeZone(TIME_ZONE);
    $day = DateTime::createFromFormat('!Y-m-d', (string) $date, $tz) ?: new DateTime('today', $tz);
    if ($day->format('N') !== '1') {
        $day->modify('last monday');
    }
    return $day;
}

/**
 * A week (Monday to Sunday) put next to its income and fuel.
 * Income is the Uber total of the week entered in the Uber module and the cost of the bookings of the week that
 * Apex drives itself (no allocated driver). Fuel is worked out per km from the fuel logs of the last weeks.
 * Only the logged sessions have kilometres, so the income is for the whole week and the kilometres only for the
 * hours that were logged.
 */
function gpsReportWeek(PDO $pdo, DateTime $monday): array
{
    $from = clone $monday;
    $to = clone $monday;
    $to->modify('+6 days')->setTime(23, 59, 59);

    $stmt = $pdo->prepare("SELECT id FROM gps_sessions WHERE started_at BETWEEN ? AND ? ORDER BY started_at");
    $stmt->execute([$from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s')]);
    $sessions = [];
    $totals = [];
    foreach (['uber', 'apex', 'between'] as $code) {
        $totals[$code] = ['seconds' => 0, 'km' => 0.0, 'moving_seconds' => 0, 'jobs' => 0];
    }
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $report = gpsReportSession($pdo, (int) $id);
        $sessions[] = $report;
        foreach ($report['totals'] as $code => $row) {
            foreach ($row as $key => $value) {
                $totals[$code][$key] += $value;
            }
        }
    }

    $uberIncome = null;
    $uberStmt = $pdo->prepare("SELECT total_income FROM uber_income WHERE week_start BETWEEN ? AND ? ORDER BY week_start DESC LIMIT 1");
    $uberStmt->execute([$from->getTimestamp(), $to->getTimestamp()]);
    $uberValue = $uberStmt->fetchColumn();
    if ($uberValue !== false) {
        $uberIncome = (float) $uberValue;
    }

    $apexStmt = $pdo->prepare(
        "SELECT COUNT(*) AS n, COALESCE(SUM(cost), 0) AS income FROM bookings
         WHERE trip_date BETWEEN ? AND ? AND (driver_id IS NULL OR driver_id = 0)"
    );
    $apexStmt->execute([$from->format('Y-m-d'), $to->format('Y-m-d')]);
    $apex = $apexStmt->fetch();

    // Fuel cost per km from the fuel logs of the last weeks up to the end of this one
    $fuelFrom = clone $monday;
    $fuelFrom->modify('-' . (GPS_REPORT_FUEL_WEEKS - 1) . ' weeks');
    $fuelStmt = $pdo->prepare(
        "SELECT COALESCE(SUM(total_cost), 0) AS cost, COALESCE(SUM(trip_km), 0) AS km FROM fuel_logs
         WHERE log_timestamp BETWEEN ? AND ?"
    );
    $fuelStmt->execute([$fuelFrom->getTimestamp(), $to->getTimestamp()]);
    $fuel = $fuelStmt->fetch();
    $perKm = (float) $fuel['km'] > 0 ? (float) $fuel['cost'] / (float) $fuel['km'] : null;

    $weekFuelStmt = $pdo->prepare("SELECT COALESCE(SUM(total_cost), 0) AS cost, COALESCE(SUM(trip_km), 0) AS km FROM fuel_logs WHERE log_timestamp BETWEEN ? AND ?");
    $weekFuelStmt->execute([$from->getTimestamp(), $to->getTimestamp()]);
    $weekFuel = $weekFuelStmt->fetch();

    return [
        'from'        => $from,
        'to'          => $to,
        'sessions'    => $sessions,
        'totals'      => $totals,
        'income'      => ['uber' => $uberIncome, 'apex' => (float) $apex['income'], 'apex_bookings' => (int) $apex['n']],
        'fuel_per_km' => $perKm,
        'week_fuel'   => ['cost' => (float) $weekFuel['cost'], 'km' => (float) $weekFuel['km']],
    ];
}
