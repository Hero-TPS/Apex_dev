<?php
// includes/gps_report.php
// Reports on the GPS log: a day (or a week of days) with time, km and fuel for going to pickups, for the pickup
// trips and for the time between jobs. Read only, except gpsReportSetIncome(), which saves the income typed in for a trip
// (table gps_job_income). Income is used only for profit per trip and the summaries; it comes from nowhere else.
// A session is cut into stretches by its button presses: going to a pickup and the trip with the passenger
// count for that job (Uber or Apex), everything else is "between jobs" (slack time and driving after a drop off).
// A paused Apex job stops at its pause and goes on at its resume under the same job id, so its time and km leave
// out the paused span (that span counts as between jobs or as the other jobs pressed meanwhile).
// Distance is worked out from the GPS points of gps_log inside each stretch.
// Used by: modules/GPS/report.php. Needs includes/gps_session.php for the event labels.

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
    $kind = 'between';
    $label = 'Between jobs';
    $jobId = null;
    $from = null;   // the event a stretch starts at, so the report can change it (time, delete, switch job)
    $paused = [];   // go event id => [cat, kind, label, paused at]
    $marks = [];    // pause and resume lines for the timeline: ['at', 'label'], resume also 'paused_seconds'
    $sessionEvents = gpsSessionEvents($pdo, $sessionId);
    $goTimes = array_column(array_map(fn($e) => [(int) $e['id'], substr($e['occurred_at'], 11, 5)], $sessionEvents), 1, 0);
    foreach ($sessionEvents as $event) {
        $at = max($start, min($end, strtotime($event['occurred_at'])));
        if ($at > $cursor) {
            $segments[] = ['cat' => $cat, 'kind' => $kind, 'label' => $label, 'job_id' => $jobId, 'from' => $cursor, 'to' => $at, 'event' => $from];
            $cursor = $at;
        }
        // Several events at the same moment: the pressed one is stored last, so it is the one kept
        $from = ['id' => (int) $event['id'], 'type' => $event['event_type'], 'press' => $event['source'] === 'press',
            'time' => $event['occurred_at']];
        $pause = gpsSessionParsePause($event['event_type']);
        if ($pause !== null) {
            $ref = (int) ($event['job_ref'] ?? 0);
            $job = GPS_SESSION_JOBS[$pause['job']];
            if (!$pause['resume'] && $jobId !== null && $jobId === $ref) {
                $paused[$ref] = [$cat, $kind, $kind === 'trip' ? "$job trip" : "Going to $job pickup", $at];
                $marks[] = ['at' => $at, 'label' => "⏸️ $job trip from {$goTimes[$ref]} paused"];
                $cat = 'between';
                $kind = 'between';
                $label = 'Between jobs';
                $jobId = null;
            } elseif ($pause['resume'] && isset($paused[$ref])) {
                [$cat, $kind, $label, $pausedAt] = $paused[$ref];
                $label .= ' (resumed)';
                $jobId = $ref;
                $marks[] = ['at' => $at, 'label' => "▶️ $job trip from {$goTimes[$ref]} resumed", 'paused_seconds' => $at - $pausedAt];
                unset($paused[$ref]);
            }
            continue;
        }
        $parsed = gpsSessionParseType($event['event_type']);
        if ($parsed === null || $parsed['step'] === 3) {
            $cat = 'between';
            $kind = 'between';
            $label = 'Between jobs';
            $jobId = null;
        } else {
            if ($parsed['step'] === 1) {
                $jobId = (int) $event['id'];
            }
            $cat = $parsed['job'];
            $kind = $parsed['step'] === 1 ? 'to_pickup' : 'trip';
            $job = GPS_SESSION_JOBS[$parsed['job']];
            $label = $parsed['step'] === 1 ? "Going to $job pickup" : "$job trip";
        }
    }
    if ($end > $cursor) {
        $segments[] = ['cat' => $cat, 'kind' => $kind, 'label' => $label, 'job_id' => $jobId, 'from' => $cursor, 'to' => $end, 'event' => $from];
    }
    foreach ($segments as &$segment) {
        $segment += ['km' => 0.0, 'moving_seconds' => 0, 'points' => 0, 'job_last' => false, 'claim' => null];
    }
    unset($segment);

    // A between-jobs stretch straight before a trip whose "go to pickup" was filled in at the pickup (it was not
    // pressed) can be turned into that trip's going to pickup: 'claim' names the filled-in event
    $byId = array_column($sessionEvents, null, 'id');
    $shown = array_values(array_filter(array_keys($segments), fn($i) => $segments[$i]['to'] - $segments[$i]['from'] >= 1));
    foreach ($shown as $n => $i) {
        $next = $shown[$n + 1] ?? null;
        if ($segments[$i]['kind'] !== 'between' || $next === null || $segments[$next]['kind'] !== 'trip') {
            continue;
        }
        $go = $byId[$segments[$next]['job_id']] ?? null;
        if ($go !== null && $go['source'] === 'auto' && strtotime($go['occurred_at']) === $segments[$next]['from']) {
            $segments[$i]['claim'] = ['event_id' => (int) $go['id'], 'type' => $go['event_type']];
        }
    }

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

    // Jobs: the stretch going to the pickup and the pickup trip together, with the income typed in for them
    $jobs = [];
    foreach ($segments as $i => $segment) {
        if ($segment['job_id'] === null) {
            continue;
        }
        $id = $segment['job_id'];
        $jobs[$id] ??= ['id' => $id, 'cat' => $segment['cat'], 'from' => $segment['from'], 'seconds' => 0, 'km' => 0.0, 'income' => null];
        $jobs[$id]['seconds'] += $segment['to'] - $segment['from'];
        $jobs[$id]['km'] += $segment['km'];
        $lastIndex[$id] = $i;
    }
    foreach ($lastIndex ?? [] as $i) {
        $segments[$i]['job_last'] = true;
    }
    if ($jobs) {
        foreach (gpsReportIncomes($pdo, array_keys($jobs)) as $id => $amount) {
            $jobs[$id]['income'] = $amount;
        }
    }

    $totals = gpsReportEmptyTotals();
    foreach ($segments as $segment) {
        $key = $segment['kind'] === 'between' ? 'between' : $segment['cat'] . '_' . $segment['kind'];
        $totals[$key]['seconds'] += $segment['to'] - $segment['from'];
        $totals[$key]['km'] += $segment['km'];
        $totals[$key]['moving_seconds'] += $segment['moving_seconds'];
    }

    return [
        'session'  => $session,
        'start'    => $start,
        'end'      => $end,
        'open'     => $session['ended_at'] === null,
        'points'   => $totalPoints,
        'km'       => array_sum(array_column($totals, 'km')),
        'seconds'  => $end - $start,
        'segments' => $segments,
        'marks'    => $marks,
        'jobs'     => $jobs,
        'totals'   => $totals,
    ];
}

/**
 * Income typed in for jobs, as [go event id => amount]. Empty when gps_job_income does not exist yet
 * (migration 20261205_1230_gps_job_income.sql), so the report still loads before the update has run.
 */
function gpsReportIncomes(PDO $pdo, array $goEventIds): array
{
    $ids = array_values(array_map('intval', $goEventIds));
    if (!$ids) {
        return [];
    }
    try {
        $stmt = $pdo->prepare('SELECT go_event_id, amount FROM gps_job_income WHERE go_event_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute($ids);
    } catch (PDOException $e) {
        return [];
    }
    $incomes = [];
    foreach ($stmt as $row) {
        $incomes[(int) $row['go_event_id']] = (float) $row['amount'];
    }
    return $incomes;
}

/**
 * Save or clear the income of one job. $goEventId must be a "go to pickup" event. A null amount clears it.
 * Returns ['ok' => bool, 'message' => string].
 */
function gpsReportSetIncome(PDO $pdo, int $goEventId, ?float $amount, ?int $now = null): array
{
    $stmt = $pdo->prepare('SELECT event_type FROM gps_events WHERE id = ?');
    $stmt->execute([$goEventId]);
    $type = $stmt->fetchColumn();
    $parsed = $type === false ? null : gpsSessionParseType((string) $type);
    if ($parsed === null || $parsed['step'] !== 1) {
        return ['ok' => false, 'message' => 'That trip no longer exists. Reload the page.'];
    }
    if ($amount === null) {
        $pdo->prepare('DELETE FROM gps_job_income WHERE go_event_id = ?')->execute([$goEventId]);
        return ['ok' => true, 'message' => 'Income cleared.'];
    }
    if ($amount < 0 || $amount > 1000000) {
        return ['ok' => false, 'message' => 'That amount is not valid.'];
    }
    $pdo->prepare(
        'INSERT INTO gps_job_income (go_event_id, amount, updated_at) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE amount = VALUES(amount), updated_at = VALUES(updated_at)'
    )->execute([$goEventId, round($amount, 2), date('Y-m-d H:i:s', $now ?? time())]);
    return ['ok' => true, 'message' => 'Income saved.'];
}

/** The groups the reports add up: going to a pickup and the trip, for each job, and between jobs */
const GPS_REPORT_GROUPS = [
    'uber_to_pickup' => 'Uber: going to pickup',
    'uber_trip'      => 'Uber: pickup trip',
    'apex_to_pickup' => 'Apex: going to pickup',
    'apex_trip'      => 'Apex: pickup trip',
    'between'        => 'Between jobs',
];

function gpsReportEmptyTotals(): array
{
    $totals = [];
    foreach (array_keys(GPS_REPORT_GROUPS) as $key) {
        $totals[$key] = ['seconds' => 0, 'km' => 0.0, 'moving_seconds' => 0];
    }
    return $totals;
}

/** Income sums per job type: trips, trips with income typed in, that income, and the km of those trips */
function gpsReportEmptyIncome(): array
{
    return [
        'uber' => ['jobs' => 0, 'priced' => 0, 'income' => 0.0, 'km' => 0.0, 'seconds' => 0],
        'apex' => ['jobs' => 0, 'priced' => 0, 'income' => 0.0, 'km' => 0.0, 'seconds' => 0],
    ];
}

/** Add the totals of one session to a running total */
function gpsReportAddTotals(array &$sum, array $totals): void
{
    foreach ($totals as $key => $row) {
        foreach ($row as $field => $value) {
            $sum[$key][$field] += $value;
        }
    }
}

/** Midnight of a date (Y-m-d) in the site time zone; today when the date is missing or wrong */
function gpsReportDay(?string $date): DateTime
{
    $tz = new DateTimeZone(TIME_ZONE);
    return DateTime::createFromFormat('!Y-m-d', (string) $date, $tz) ?: new DateTime('today', $tz);
}

/**
 * Fuel used per km, from the fuel logs of the last weeks up to the end of the given day.
 * ['rand' => cost per km, 'litres' => litres per km], or nulls when there is nothing to go on.
 */
function gpsReportFuelRates(PDO $pdo, DateTime $day): array
{
    $to = (clone $day)->setTime(23, 59, 59);
    $from = (clone $day)->modify('-' . GPS_REPORT_FUEL_WEEKS . ' weeks');
    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(total_cost), 0) AS cost, COALESCE(SUM(trip_km), 0) AS km,
                COALESCE(SUM(total_cost / NULLIF(fuel_price, 0)), 0) AS litres
         FROM fuel_logs WHERE log_timestamp BETWEEN ? AND ?"
    );
    $stmt->execute([$from->getTimestamp(), $to->getTimestamp()]);
    $row = $stmt->fetch();
    if ((float) $row['km'] <= 0) {
        return ['rand' => null, 'litres' => null];
    }
    return [
        'rand'   => (float) $row['cost'] / (float) $row['km'],
        'litres' => (float) $row['litres'] / (float) $row['km'],
    ];
}

/** The sessions that started on a day, each worked out, with the day's totals */
function gpsReportDayData(PDO $pdo, DateTime $day): array
{
    $from = (clone $day)->setTime(0, 0, 0);
    $to = (clone $day)->setTime(23, 59, 59);
    $stmt = $pdo->prepare("SELECT id FROM gps_sessions WHERE started_at BETWEEN ? AND ? ORDER BY started_at");
    $stmt->execute([$from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s')]);
    $totals = gpsReportEmptyTotals();
    $sessions = [];
    $seconds = 0;
    $income = gpsReportEmptyIncome();
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $report = gpsReportSession($pdo, (int) $id);
        $sessions[] = $report;
        $seconds += $report['seconds'];
        gpsReportAddTotals($totals, $report['totals']);
        foreach ($report['jobs'] as $job) {
            $income[$job['cat']]['jobs']++;
            if ($job['income'] !== null) {
                $income[$job['cat']]['priced']++;
                $income[$job['cat']]['income'] += $job['income'];
                $income[$job['cat']]['km'] += $job['km'];
                $income[$job['cat']]['seconds'] += $job['seconds'];
            }
        }
    }
    return [
        'day'      => $day,
        'sessions' => $sessions,
        'totals'   => $totals,
        'income'   => $income,
        'seconds'  => $seconds,
        'km'       => array_sum(array_column($totals, 'km')),
    ];
}

/** Seven days from a Monday, each with its totals, for the week view */
function gpsReportWeekData(PDO $pdo, DateTime $monday): array
{
    $days = [];
    $sum = gpsReportEmptyTotals();
    $income = gpsReportEmptyIncome();
    $seconds = 0;
    for ($i = 0; $i < 7; $i++) {
        $data = gpsReportDayData($pdo, (clone $monday)->modify("+$i days"));
        $days[] = $data;
        $seconds += $data['seconds'];
        gpsReportAddTotals($sum, $data['totals']);
        foreach ($data['income'] as $cat => $row) {
            foreach ($row as $field => $value) {
                $income[$cat][$field] += $value;
            }
        }
    }
    return ['days' => $days, 'totals' => $sum, 'income' => $income, 'seconds' => $seconds, 'km' => array_sum(array_column($sum, 'km'))];
}

/** Monday 00:00 of the week that contains the given day */
function gpsReportMonday(DateTime $day): DateTime
{
    $monday = clone $day;
    if ($monday->format('N') !== '1') {
        $monday->modify('last monday');
    }
    return $monday;
}

/** A stop on the GPS map: standing within this many metres... */
const GPS_MAP_STOP_RADIUS_M = 50;
/** ...for at least this many seconds */
const GPS_MAP_STOP_SECONDS = 180;
/** Points closer than this to the last kept point are left off the map line (keeps the answer small) */
const GPS_MAP_MIN_STEP_M = 15;

/**
 * What the GPS Report map of one session shows (drawn by AtTripMap.track() in assets/js/trip-map.js):
 *  - lines: the driven track cut into the same stretches as the report, each with its kind (uber_to_pickup,
 *    uber_trip, apex_to_pickup, apex_trip, between), label and [[lat, lng], ...]; same point filters as the km
 *  - presses: the buttons pressed by hand that have a phone position, with label and time
 *  - stops: places where the car stood still (within GPS_MAP_STOP_RADIUS_M) for GPS_MAP_STOP_SECONDS or more
 * No Google call is made: the map only draws points already in gps_log.
 * Used by: modules/GPS/api/index.php (map). Returns null when the session does not exist.
 */
function gpsReportSessionMap(PDO $pdo, int $sessionId, ?int $now = null): ?array
{
    $report = gpsReportSession($pdo, $sessionId, $now);
    if ($report === null) {
        return null;
    }
    $segments = $report['segments'];
    $lines = [];
    foreach ($segments as $i => $segment) {
        $kind = $segment['kind'] === 'between' ? 'between' : $segment['cat'] . '_' . $segment['kind'];
        $lines[$i] = ['kind' => $kind, 'label' => $segment['label'], 'from' => date('H:i', $segment['from']), 'points' => []];
    }

    $stmt = $pdo->prepare(
        "SELECT recorded_at, latitude, longitude, accuracy_m FROM gps_log
         WHERE recorded_at BETWEEN ? AND ? ORDER BY recorded_at"
    );
    $stmt->execute([$report['start'], $report['end']]);
    $index = 0;
    $previous = null;   // last accepted point, for the speed filter
    $kept = null;       // last point put on the line
    $stops = [];
    $run = null;        // standing still: ['lat', 'lon', 'from', 'to']
    $closeRun = function () use (&$run, &$stops): void {
        if ($run !== null && $run['to'] - $run['from'] >= GPS_MAP_STOP_SECONDS) {
            $stops[] = [
                'lat'     => round($run['lat'], 6),
                'lng'     => round($run['lon'], 6),
                'from'    => date('H:i', $run['from']),
                'to'      => date('H:i', $run['to']),
                'minutes' => (int) round(($run['to'] - $run['from']) / 60),
            ];
        }
        $run = null;
    };

    foreach ($stmt as $point) {
        if ($point['accuracy_m'] !== null && (float) $point['accuracy_m'] > GPS_REPORT_MAX_ACCURACY_M) {
            continue;
        }
        $time = (int) $point['recorded_at'];
        $lat = (float) $point['latitude'];
        $lon = (float) $point['longitude'];
        if ($previous !== null) {
            $seconds = $time - $previous['time'];
            $km = gpsReportDistanceKm($previous['lat'], $previous['lon'], $lat, $lon);
            if ($seconds <= 0 || $km / ($seconds / 3600) > GPS_REPORT_MAX_SPEED_KMH) {
                continue;
            }
        }
        $previous = ['time' => $time, 'lat' => $lat, 'lon' => $lon];

        while ($index < count($segments) - 1 && $time > $segments[$index]['to']) {
            $index++;
            // Each stretch starts where the last one ended, so the line has no gaps
            if ($kept !== null) {
                $lines[$index]['points'][] = [$kept['lat'], $kept['lon']];
            }
        }
        if (!$segments) {
            break;
        }

        if ($kept === null || gpsReportDistanceKm($kept['lat'], $kept['lon'], $lat, $lon) * 1000 >= GPS_MAP_MIN_STEP_M) {
            $lines[$index]['points'][] = [round($lat, 5), round($lon, 5)];
            $kept = ['lat' => round($lat, 5), 'lon' => round($lon, 5)];
        }

        if ($run !== null && gpsReportDistanceKm($run['lat'], $run['lon'], $lat, $lon) * 1000 <= GPS_MAP_STOP_RADIUS_M) {
            $run['to'] = $time;
        } else {
            $closeRun();
            $run = ['lat' => $lat, 'lon' => $lon, 'from' => $time, 'to' => $time];
        }
    }
    $closeRun();

    $presses = [];
    foreach (gpsSessionEvents($pdo, $sessionId) as $event) {
        if ($event['source'] !== 'press' || $event['latitude'] === null || $event['longitude'] === null) {
            continue;
        }
        $presses[] = [
            'lat'   => (float) $event['latitude'],
            'lng'   => (float) $event['longitude'],
            'label' => gpsSessionLabel($event['event_type']),
            'time'  => substr($event['occurred_at'], 11, 5),
            'type'  => $event['event_type'],
        ];
    }

    return [
        'lines'   => array_values(array_filter($lines, fn($l) => count($l['points']) > 1)),
        'presses' => $presses,
        'stops'   => $stops,
    ];
}
