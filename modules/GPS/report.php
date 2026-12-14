<?php
// modules/GPS/report.php
// GPS Report: a day (or a week of days) from the GPS sessions. For each trip it shows the time, km and fuel
// spent going to the pickup, on the pickup trip, and between jobs. Read only, income is not used.
// The figures come from includes/gps_report.php. Each session has a Show map button: the driven track by
// stretch, the button presses and the stops, drawn from gps_log (no Google route calls, one map load per tap).

$page_title = 'GPS Report';
$page_subtitle = 'GPS Report';
$show_breadcrumb = true;
$hide_gps_banner = true;

require_once __DIR__ . '/../../config.php';
require_once ROOT_DIR . '/includes/auth.php';
require_once ROOT_DIR . '/includes/helpers.php';
require_once ROOT_DIR . '/includes/gps_import.php';
require_once ROOT_DIR . '/includes/gps_session.php';
require_once ROOT_DIR . '/includes/gps_report.php';
$breadcrumb = buildBreadcrumb([
    ['label' => 'GPS', 'url' => BASE_URL . '/modules/GPS/'],
    ['label' => 'GPS Report'],
]);

if (empty($_SESSION['gps_session_csrf'])) {
    $_SESSION['gps_session_csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['gps_session_csrf'];

// Whatever the phone has uploaded is imported before reporting
$import = gpsImportOnDemand($pdo);
$importFailed = ($import === null);

/** "5 min ago", "2 h 10 min ago", "3 days ago" */
function gpsImportAge(int $timestamp): string
{
    $seconds = max(0, time() - $timestamp);
    if ($seconds < 60) {
        return 'just now';
    }
    if ($seconds < 3600) {
        return floor($seconds / 60) . ' min ago';
    }
    if ($seconds < 86400) {
        return floor($seconds / 3600) . ' h ' . floor(($seconds % 3600) / 60) . ' min ago';
    }
    $days = (int) floor($seconds / 86400);
    return $days . ($days === 1 ? ' day ago' : ' days ago');
}

$weekView = ($_GET['view'] ?? '') === 'week';
$day = gpsReportDay($_GET['day'] ?? null);
$data = null;
$rates = ['rand' => null, 'litres' => null];
$loadError = false;
try {
    $rates = gpsReportFuelRates($pdo, $day);
    $data = $weekView
        ? gpsReportWeekData($pdo, gpsReportMonday($day))
        : gpsReportDayData($pdo, $day);
} catch (PDOException $e) {
    $loadError = true;
    logError('GPS', 'GPS Report could not be built', ['error' => $e->getMessage()]);
}

// Upload status: what GPSLogger has put in the inbox and what is in the log
$scan = gpsImportScan();
$inboxExists = is_dir(gpsImportInboxDir());
$importState = [];
$logStats = null;
try {
    $importState = gpsImportState($pdo);
    $logStats = $pdo->query("SELECT COUNT(*) AS points, MIN(recorded_at) AS first_at, MAX(recorded_at) AS last_at FROM gps_log")->fetch();
} catch (PDOException $e) {
    logError('GPS', 'GPS Report could not read the upload status', ['error' => $e->getMessage()]);
}
$keepDays = max(0, (int) getSystemVariable($pdo, 'gps_inbox_keep_days'));

$self = BASE_URL . '/modules/GPS/report.php';
$link = function (string $date, bool $week) use ($self): string {
    return htmlspecialchars($self . '?day=' . $date . ($week ? '&view=week' : ''));
};
$step = $weekView ? '1 week' : '1 day';
$prev = (clone $day)->modify("-$step")->format('Y-m-d');
$next = (clone $day)->modify("+$step")->format('Y-m-d');

$h = fn($value): string => htmlspecialchars((string) $value);
$time = function (int $seconds): string {
    $minutes = (int) round($seconds / 60);
    return $minutes < 60 ? $minutes . ' min' : intdiv($minutes, 60) . ' h ' . str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT);
};
$km = fn(float $value): string => number_format($value, 1) . ' km';
$money = fn(float $value): string => 'R' . number_format($value, 2);
$fuel = function (float $kmValue) use ($rates): string {
    if ($rates['rand'] === null) {
        return '—';
    }
    return 'R' . number_format($kmValue * $rates['rand'], 2) . ' · ' . number_format($kmValue * $rates['litres'], 1) . ' l';
};

/** One compact row: coloured edge, name with a small line under it, and the figures on the right */
$row = function (string $class, string $name, string $small, string $main, string $second) use ($h): void {
    ?>
    <div class="at-gps-row <?= $h($class) ?>">
        <div class="at-gps-row-name"><?= $h($name) ?><?= $small !== '' ? '<small>' . $h($small) . '</small>' : '' ?></div>
        <div class="at-gps-row-nums"><b><?= $h($main) ?></b><?= $second !== '' ? '<br>' . $h($second) : '' ?></div>
    </div>
    <?php
};

/** "profit R744.00 · 88%": income less the fuel of the km, with the profit as a share of income; a loss reads "loss R12.00 · -15%" */
$profitText = function (float $incomeValue, float $kmValue) use ($rates, $money): string {
    if ($rates['rand'] === null) {
        return '—';
    }
    $profit = $incomeValue - $kmValue * $rates['rand'];
    $text = ($profit < 0 ? 'loss ' . $money(-$profit) : 'profit ' . $money($profit));
    if ($incomeValue > 0) {
        $text .= ' · ' . round($profit / $incomeValue * 100) . '%';
    }
    return $text;
};

/** The five groups with an Uber and an Apex total, plus the overall total, used for a day and for a week */
$summaryCard = function (array $totals, int $seconds, float $kmTotal, string $totalName, array $income) use ($row, $time, $km, $fuel, $rates, $money, $profitText, $h): void {
    $classes = ['uber_to_pickup' => 'at-gps-uber-go-row', 'uber_trip' => 'at-gps-uber-row', 'apex_to_pickup' => 'at-gps-apex-go-row',
        'apex_trip' => 'at-gps-apex-row', 'between' => 'at-gps-between-row'];
    echo '<div class="at-gps-card">';
    foreach (GPS_REPORT_GROUPS as $key => $name) {
        $t = $totals[$key];
        $row($classes[$key], str_replace(': ', ' ', $name), '',
            $time($t['seconds']) . ' · ' . $km($t['km']), $fuel($t['km']));
        // Uber total under the two Uber rows, Apex total under the two Apex rows
        if ($key === 'uber_trip' || $key === 'apex_trip') {
            $cat = substr($key, 0, 4);
            $go = $totals[$cat . '_to_pickup'];
            $kmJob = $go['km'] + $t['km'];
            $row('at-gps-' . $cat . '-row at-gps-subtotal-row', ($cat === 'uber' ? 'Uber' : 'Apex') . ' total',
                '',
                $time($go['seconds'] + $t['seconds']) . ' · ' . $km($kmJob), $fuel($kmJob));
        }
    }
    $row('at-gps-total-row', $totalName, '',
        $time($seconds) . ' · ' . $km($kmTotal), '');
    echo '</div>';

    // Fuel of the whole period under its own heading: Uber, Apex and between jobs, then the total
    echo '<h3>Fuel</h3><div class="at-gps-card">';
    $fuelRow = function (string $class, string $name, float $kmValue) use ($row, $km, $money, $rates): void {
        $row($class, $name, $km($kmValue) . ' driven', $rates['rand'] !== null ? $money($kmValue * $rates['rand']) : '—',
            $rates['litres'] !== null ? number_format($kmValue * $rates['litres'], 1) . ' l' : '');
    };
    $fuelRow('at-gps-uber-row', 'Uber fuel', $totals['uber_to_pickup']['km'] + $totals['uber_trip']['km']);
    $fuelRow('at-gps-apex-row', 'Apex fuel', $totals['apex_to_pickup']['km'] + $totals['apex_trip']['km']);
    $fuelRow('at-gps-between-row', 'Between jobs fuel', $totals['between']['km']);
    $fuelRow('at-gps-total-row', 'Total fuel', $kmTotal);
    echo '</div>';

    // Income typed in per trip: income and profit (income less the fuel of those trips) per job type,
    // then total income and total profit (income less all fuel of the period, between jobs included).
    // Each profit shows its margin: profit as a percentage of income, negative for a loss.
    echo '<h3>Income and profit</h3><div class="at-gps-card">';
    $incomeTotal = 0.0;
    $pricedTrips = 0;
    $allTrips = 0;
    foreach (['uber' => 'Uber', 'apex' => 'Apex'] as $cat => $name) {
        $i = $income[$cat];
        $incomeTotal += $i['income'];
        $pricedTrips += $i['priced'];
        $allTrips += $i['jobs'];
        $row($cat === 'uber' ? 'at-gps-uber-row' : 'at-gps-apex-row', $name, $i['priced'] . ' of ' . $i['jobs'] . ' trips have income',
            $money($i['income']), $profitText($i['income'], $i['km']));
    }
    $row('at-gps-total-row', 'Total', $pricedTrips . ' of ' . $allTrips . ' trips have income',
        $money($incomeTotal), $rates['rand'] !== null ? $profitText($incomeTotal, $kmTotal) : '');
    echo '</div>';

    // Time and income: time per job type (going to pickup and trip together), its share of the period, and income and
    // profit per hour of the trips that have income. Then Uber + Apex as one average, and the downtime between jobs.
    $timeOf = [
        'uber' => $totals['uber_to_pickup']['seconds'] + $totals['uber_trip']['seconds'],
        'apex' => $totals['apex_to_pickup']['seconds'] + $totals['apex_trip']['seconds'],
        'between' => $totals['between']['seconds'],
    ];
    $allTime = max(1, array_sum($timeOf));
    $share = fn(int $value): int => (int) round($value / $allTime * 100);
    $bar = function (array $parts) use ($share): string {
        $html = '<span class="at-gps-bar">';
        foreach ($parts as $cat => $value) {
            $html .= '<span class="at-gps-bar-' . $cat . '" style="width:' . $share($value) . '%"></span>';
        }
        return $html . '</span>';
    };
    $timeRow = function (string $class, string $name, string $small, string $barHtml, array $lines) use ($h): void {
        ?>
        <div class="at-gps-row <?= $h($class) ?>">
            <div class="at-gps-row-name"><?= $h($name) ?><small><?= $h($small) ?></small><?= $barHtml ?></div>
            <div class="at-gps-row-nums"><b><?= $h($lines[0]) ?></b><?php foreach (array_slice($lines, 1) as $line): ?><br><?= $h($line) ?><?php endforeach; ?></div>
        </div>
        <?php
    };
    $perHour = fn(float $value, int $seconds): string => $money($value / ($seconds / 3600)) . ' / hour';
    $label = $totalName === 'Whole week' ? 'week' : 'day';
    echo '<h3>Time and income</h3><div class="at-gps-card">';
    foreach (['uber' => 'Uber', 'apex' => 'Apex'] as $cat => $name) {
        $i = $income[$cat];
        $lines = ['no income yet'];
        if ($i['seconds'] > 0) {
            $lines = [$perHour($i['income'], $i['seconds']), $money($i['income']) . ' income'];
            if ($rates['rand'] !== null) {
                $lines[] = 'profit ' . $perHour($i['income'] - $i['km'] * $rates['rand'], $i['seconds']);
            }
            if ($i['priced'] < $i['jobs']) {
                $lines[] = 'per hour of ' . $i['priced'] . ' of ' . $i['jobs'] . ' trips';
            }
        }
        $timeRow('at-gps-' . $cat . '-row', $name, $time($timeOf[$cat]) . ' · ' . $share($timeOf[$cat]) . '% of the ' . $label,
            $bar([$cat => $timeOf[$cat]]), $lines);
    }
    // Uber and Apex together: the average per hour of the trips that have income, over their working time
    $working = $timeOf['uber'] + $timeOf['apex'];
    $pricedSeconds = $income['uber']['seconds'] + $income['apex']['seconds'];
    $pricedKm = $income['uber']['km'] + $income['apex']['km'];
    $totalLines = ['no income yet'];
    if ($pricedSeconds > 0) {
        $totalLines = [$perHour($incomeTotal, $pricedSeconds) . ' average', $money($incomeTotal) . ' income'];
        if ($rates['rand'] !== null) {
            $totalLines[] = 'profit ' . $perHour($incomeTotal - $pricedKm * $rates['rand'], $pricedSeconds);
        }
    }
    $timeRow('at-gps-total-row', 'Uber + Apex', $time($working) . ' working · ' . $share($working) . '% of the ' . $label,
        $bar(['uber' => $timeOf['uber'], 'apex' => $timeOf['apex']]), $totalLines);

    // Downtime: the time between jobs, and the fuel used in it, earn nothing
    $downKm = $totals['between']['km'];
    $timeRow('at-gps-between-row', 'Downtime', 'between jobs · ' . $share($timeOf['between']) . '% of the ' . $label,
        $bar(['between' => $timeOf['between']]),
        [$time($timeOf['between']) . ' wasted',
            $rates['rand'] !== null ? 'fuel ' . $money($downKm * $rates['rand']) . ' · ' . number_format($downKm * $rates['litres'], 1) . ' l wasted'
                : $km($downKm) . ' driven']);
    echo '</div>';
};

include ROOT_DIR . '/includes/header.php';
?>

<div>
    <h2>📊 GPS Report</h2>

    <?php if ($loadError): ?>
        <div class="error-message">The report could not load. Run the pending updates in Services → Database Updates.
            If that does not help, the reason is in Services → System Logs (category GPS).</div>
    <?php else: ?>

        <p class="at-gps-weeknav">
            <a class="page-action-btn back at-gps-nav-btn" href="<?= $link($prev, $weekView) ?>">← Previous</a>
            <strong>
                <?php if ($weekView): $monday = gpsReportMonday($day); ?>
                    Week of <?= $h($monday->format('j M Y')) ?>
                <?php else: ?>
                    <?= $h($day->format('D j M Y')) ?>
                <?php endif; ?>
            </strong>
            <a class="page-action-btn back at-gps-nav-btn" href="<?= $link($next, $weekView) ?>">Next →</a>
        </p>
        <p class="at-gps-viewnav">
            <?php if ($weekView): ?>
                <a class="page-action-btn edit at-gps-nav-btn" href="<?= $link($day->format('Y-m-d'), false) ?>">Day view</a>
            <?php else: ?>
                <a class="page-action-btn edit at-gps-nav-btn" href="<?= $link($day->format('Y-m-d'), true) ?>">Week view</a>
            <?php endif; ?>
        </p>
        <?php if ($rates['rand'] === null): ?>
            <p>No fuel logs found for the last <?= GPS_REPORT_FUEL_WEEKS ?> weeks, so no fuel is shown.</p>
        <?php endif; ?>

        <?php if ($weekView): ?>
            <h3>Week summary</h3>
            <?php $summaryCard($data['totals'], $data['seconds'], $data['km'], 'Whole week', $data['income']); ?>

            <h3>Days</h3>
            <div class="at-gps-card">
                <?php foreach ($data['days'] as $d):
                    $t = $d['totals'];
                    ?>
                    <a class="at-gps-row at-gps-day-row" href="<?= $link($d['day']->format('Y-m-d'), false) ?>">
                        <div class="at-gps-row-name"><?= $h($d['day']->format('D j M')) ?><?php if ($d['sessions']): ?>
                            <small>Uber <?= $km($t['uber_to_pickup']['km'] + $t['uber_trip']['km']) ?> · Apex <?= $km($t['apex_to_pickup']['km'] + $t['apex_trip']['km']) ?> · between <?= $km($t['between']['km']) ?></small><?php endif; ?></div>
                        <div class="at-gps-row-nums"><?php if ($d['sessions']): ?><b><?= $h($time($d['seconds'])) ?> · <?= $h($km($d['km'])) ?></b><br>Fuel <?= $h($fuel($d['km'])) ?><?php
                            $dayIncome = $d['income']['uber']['income'] + $d['income']['apex']['income'];
                            if ($dayIncome > 0): ?><br>Income <?= $h($money($dayIncome)) ?><?= $rates['rand'] !== null ? ' · ' . $h($profitText($dayIncome, $d['km'])) : '' ?><?php $daySeconds = $d['income']['uber']['seconds'] + $d['income']['apex']['seconds'];
                                if ($daySeconds > 0): ?><br><?= $h($money($dayIncome / ($daySeconds / 3600))) ?> / hour average<?php endif; ?><?php endif; ?><?php else: ?><b>—</b><?php endif; ?></div>
                    </a>
                <?php endforeach; ?>
            </div>

        <?php else: ?>
            <?php if (!$data['sessions']): ?>
                <p class="at-update-empty">No logging session started on this day.</p>
            <?php else: ?>
                <h3>Day summary</h3>
                <?php $summaryCard($data['totals'], $data['seconds'], $data['km'], 'Whole day', $data['income']); ?>

                <?php
                // Sessions without an Uber or Apex trip are not listed. Their driving still counts as between jobs above.
                $withTrips = array_filter($data['sessions'], fn($s) => !empty($s['jobs']));
                $hiddenSessions = count($data['sessions']) - count($withTrips);
                ?>
                <?php if ($hiddenSessions > 0): ?>
                    <p class="at-update-empty"><?= $hiddenSessions === 1 ? '1 session' : $hiddenSessions . ' sessions' ?> without trips not shown (counted under between jobs).</p>
                <?php endif; ?>
                <?php foreach ($withTrips as $s): ?>
                    <h3>Session <?= $h(substr($s['session']['started_at'], 11, 5)) ?> to
                        <?= $s['open'] ? 'now (still logging)' : $h(substr($s['session']['ended_at'], 11, 5)) ?></h3>
                    <p><?= $time($s['seconds']) ?> · <?= $km($s['km']) ?> · <?= (int) $s['points'] ?> GPS points</p>
                    <?php $backupEnded = gpsSessionBackupEnded($pdo, (int) $s['session']['id']); ?>
                    <?php if (!$s['open']): ?>
                        <div class="at-gps-session-tools">
                            <?php if ($backupEnded !== null): ?>
                                <button type="button" class="page-action-btn back at-gps-small at-gps-session-reset" data-session="<?= (int) $s['session']['id'] ?>">↺ Reset to backup (End <?= $h(substr($backupEnded, 11, 5)) ?>)</button>
                            <?php endif; ?>
                            <button type="button" class="page-action-btn delete at-gps-small at-gps-session-delete" data-session="<?= (int) $s['session']['id'] ?>"
                                data-label="<?= $h(substr($s['session']['started_at'], 11, 5) . ' to ' . substr((string) $s['session']['ended_at'], 11, 5)) ?>">🗑️ Delete session</button>
                        </div>
                    <?php endif; ?>
                    <?php if ($s['points'] > 1): ?>
                        <button type="button" class="page-action-btn toggle at-gps-map-btn" data-session="<?= (int) $s['session']['id'] ?>">🗺️ Show map</button>
                        <div class="at-trip-map at-gps-map" hidden></div>
                        <div class="at-addr-note at-gps-map-info"></div>
                    <?php endif; ?>
                    <div class="at-gps-card at-gps-timeline">
                        <?php
                        // One row per button (filled-in steps too), in time order, to fix the day's logging mistakes.
                        // Going to pickup and the trip carry the time, km and fuel up to the next button. Between jobs
                        // is only a filler where there is a gap after a drop off, Start or Pause.
                        $stretchOf = [];
                        foreach ($s['segments'] as $seg) {
                            if ($seg['to'] - $seg['from'] >= 1 && $seg['event'] !== null) {
                                $stretchOf[$seg['event']['id']] = $seg;
                            }
                        }
                        $startTimes = array_column(array_map(fn($e) => [(int) $e['id'], substr($e['occurred_at'], 11, 5)], $s['events']), 1, 0);
                        $events = array_values($s['events']);
                        $open = null;     // job running in the list: ['job', 'step']
                        $jobId = null;    // its go to pickup (the key of its income)
                        $iso = fn(string $value): string => str_replace(' ', 'T', $value);
                        $figures = function (array $seg) use ($h, $time, $km, $fuel): string {
                            return $h($time($seg['to'] - $seg['from'])) . ' · ' . $h($km($seg['km'])) . '<br>' . $h($fuel($seg['km']));
                        };
                        foreach ($events as $n => $e):
                            $id = (int) $e['id'];
                            $type = $e['event_type'];
                            $parsed = gpsSessionParseType($type);
                            $pause = gpsSessionParsePause($type);
                            $label = gpsSessionLabel($type);
                            $ref = (int) ($e['job_ref'] ?? 0);
                            if ($pause !== null && isset($startTimes[$ref])) {
                                $label .= ' (trip from ' . $startTimes[$ref] . ')';
                            }
                            $next = isset($events[$n + 1]) ? $events[$n + 1]['occurred_at'] : date('Y-m-d H:i:s', $s['end']);
                            $stretch = $stretchOf[$id] ?? null;
                            $lineAbove = false;
                            $class = 'at-gps-plain-row';
                            if ($parsed !== null) {
                                $class = 'at-gps-' . $parsed['job'] . ($parsed['step'] === 1 ? '-go' : '') . '-row';
                                if ($parsed['step'] === 1) {
                                    $lineAbove = true;
                                    $jobId = $id;
                                } elseif ($open === null || $open['job'] !== $parsed['job']) {
                                    $lineAbove = true;   // a trip without a go to pickup
                                    $jobId = null;
                                }
                                $open = $parsed['step'] === 3 ? null : $parsed;
                            } elseif ($pause !== null) {
                                $class = 'at-gps-' . $pause['job'] . '-row';
                                $open = $pause['resume'] ? ['job' => $pause['job'], 'step' => 2] : null;
                                $jobId = $pause['resume'] ? $ref : null;
                            } else {
                                $open = null;
                                $jobId = null;
                            }
                            $job = ($parsed !== null && $parsed['step'] === 2 && $jobId !== null) ? ($s['jobs'][$jobId] ?? null) : null;
                            $hasFigures = $stretch !== null && $stretch['kind'] !== 'between';
                            ?>
                            <?php if ($lineAbove): ?><hr class="at-gps-trip-line"><?php endif; ?>
                            <div class="at-gps-row <?= $class ?>" data-session="<?= (int) $s['session']['id'] ?>"
                                data-from="<?= $h($iso($e['occurred_at'])) ?>" data-to="<?= $h($iso($next)) ?>"
                                data-event="<?= $id ?>" data-type="<?= $h($type) ?>" data-time="<?= $h($iso($e['occurred_at'])) ?>"
                                data-fixed="<?= $parsed === null ? 1 : 0 ?>"
                                <?php if ($job !== null): ?>data-job="<?= (int) $job['id'] ?>"
                                data-income="<?= $job['income'] !== null ? $h(number_format($job['income'], 2, '.', '')) : '' ?>"<?php endif; ?>>
                                <span class="at-gps-row-time"><?= $h(substr($e['occurred_at'], 11, 5)) ?></span>
                                <div class="at-gps-row-name"><span class="at-gps-row-label"><?= $h($label) ?></span><?php if ($e['source'] === 'auto'): ?>
                                    <span class="at-gps-tag-auto">filled in</span><?php endif; ?></div>
                                <div class="at-gps-row-nums"><?php if ($hasFigures): ?><?= $figures($stretch) ?><?php elseif ($parsed !== null && $parsed['step'] < 3): ?>0 min<?php endif; ?></div>
                                <button type="button" class="at-gps-icon at-gps-row-pen" title="Edit">✏️</button>
                            </div>
                            <?php if ($parsed !== null && $parsed['step'] === 3 && $jobId !== null && isset($s['jobs'][$jobId])):
                                $done = $s['jobs'][$jobId];
                                $jobFuel = $rates['rand'] !== null ? $done['km'] * $rates['rand'] : null; ?>
                                <div class="at-gps-income-row <?= $class ?>">
                                    <?php if ($done['income'] !== null): ?>
                                        <div class="at-gps-income-result"><b>Income <?= $h($money($done['income'])) ?></b>
                                            <?php if ($jobFuel !== null): ?> · <?= $h($profitText($done['income'], $done['km'])) ?> · fuel <?= $h($money($jobFuel)) ?><?php endif; ?></div>
                                    <?php else: ?>
                                        <div class="at-gps-income-result">No income yet: ✏️ on the pickup to add it · <?= $h($time($done['seconds'])) ?> · <?= $h($km($done['km'])) ?></div>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                            <?php if ($parsed !== null && $parsed['step'] === 3) {
                                $jobId = null;
                            } ?>
                            <?php if ($stretch !== null && $stretch['kind'] === 'between'): ?>
                                <div class="at-gps-row at-gps-between-row at-gps-filler" data-session="<?= (int) $s['session']['id'] ?>"
                                    data-from="<?= date('Y-m-d\TH:i:s', $stretch['from']) ?>" data-to="<?= date('Y-m-d\TH:i:s', $stretch['to']) ?>">
                                    <span class="at-gps-row-time"><?= date('H:i', $stretch['from']) ?></span>
                                    <div class="at-gps-row-name">Between jobs</div>
                                    <div class="at-gps-row-nums"><?= $figures($stretch) ?></div>
                                    <button type="button" class="at-gps-row-insert" title="Insert a button here">＋</button>
                                </div>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        <?php endif; ?>

        <div id="gpsIncomeMessage"></div>
        <script src="<?= BASE_URL ?>/assets/js/address-check.js"></script>
        <script src="<?= BASE_URL ?>/assets/js/trip-map.js"></script>
        <script>
            $(function () {
                // Show map per session: loaded on the first tap only, then just shown and hidden
                $('.at-gps-map-btn').on('click', function () {
                    var $btn = $(this), $map = $btn.next('.at-gps-map'), $info = $map.next('.at-gps-map-info');
                    if ($btn.data('open')) {
                        $btn.data('open', false).text('🗺️ Show map');
                        $map.prop('hidden', true);
                        $info.prop('hidden', true);
                        return;
                    }
                    $btn.data('open', true).text('🗺️ Hide map');
                    $info.prop('hidden', false);
                    if ($btn.data('loaded')) {
                        $map.prop('hidden', false);
                        return;
                    }
                    AtAddress.init(<?= json_encode(GOOGLE_MAPS_BROWSER_KEY) ?>);
                    AtAddress.showNote($info, 'info', 'Loading the map…');
                    $.ajax({
                        type: 'POST',
                        url: '<?= BASE_URL ?>/modules/GPS/api/index.php?action=map',
                        data: { csrf: <?= json_encode($csrf) ?>, session_id: $btn.data('session') },
                        dataType: 'json',
                        global: false,
                        timeout: 30000,
                        success: function (res) {
                            if (!res || !res.success) {
                                AtAddress.showNote($info, 'warn', (res && res.message) || 'The map could not be loaded.');
                                return;
                            }
                            $btn.data('loaded', true);
                            AtTripMap.track($map[0], res);
                            AtAddress.showNote($info, 'info', res.lines.length
                                ? 'Red: Uber · blue: Apex · orange: between jobs · lighter shade: going to the pickup. Dots: button presses (black: start and end) · ⏸ stood still ' + <?= (int) round(GPS_MAP_STOP_SECONDS / 60) ?> + ' min or more. Tap one to see what it is.'
                                : 'No usable GPS points for this session.');
                        },
                        error: function (xhr, textStatus) {
                            AtAddress.showNote($info, 'warn', 'The map could not be loaded (' + (textStatus === 'timeout' ? 'no answer from the server in 30 s' : textStatus + ' ' + xhr.status) + '). Please try again.');
                            if (window.logJsError) {
                                window.logJsError('WARNING', 'GPS Report map failed', { status: xhr.status, text_status: textStatus, response: (xhr.responseText || '').slice(0, 300) });
                            }
                        }
                    });
                });

                // Change, delete or switch the button press a stretch starts at (same actions as the GPS Log events list)
                function eventAction(action, data, $buttons) {
                    $buttons.prop('disabled', true);
                    $.ajax({
                        type: 'POST',
                        url: '<?= BASE_URL ?>/modules/GPS/api/index.php?action=' + action,
                        data: $.extend({ csrf: <?= json_encode($csrf) ?> }, data),
                        dataType: 'json',
                        success: function (response) {
                            if (response.success) {
                                location.reload();
                                return;
                            }
                            var $panel = $buttons.first().closest('.at-gps-panel');
                            if ($panel.length) {
                                alertBox($panel, response.message);
                            } else {
                                $('#gpsIncomeMessage').empty().append($('<div>').addClass('error-message').text(response.message));
                                $('#gpsIncomeMessage')[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
                            }
                            $buttons.prop('disabled', false);
                        },
                        error: function () {
                            $('#gpsIncomeMessage').empty().append($('<div>').addClass('error-message').text('Request failed. Reload the page and try again.'));
                            $buttons.prop('disabled', false);
                        }
                    });
                }

                // ✏️ panel: change the button, its time, the trip's income (pickup), or delete it; insert a button
                var BUTTONS = [['go_apex', 'Go to Apex pickup'], ['pickup_apex', 'Apex pickup'], ['drop_apex', 'Apex drop off'],
                    ['go_uber', 'Go to Uber pickup'], ['pickup_uber', 'Uber pickup'], ['drop_uber', 'Uber drop off']];

                function buttonPicker(selected) {
                    var box = $('<div class="at-gps-pick">');
                    $.each(BUTTONS, function (i, b) {
                        $('<button type="button">').addClass('at-gps-pick-btn ' + (/_uber$/.test(b[0]) ? 'at-gps-pick-uber' : 'at-gps-pick-apex'))
                            .toggleClass('at-gps-pick-on', b[0] === selected).attr('data-type', b[0]).text(b[1])
                            .on('click', function () {
                                box.find('.at-gps-pick-btn').removeClass('at-gps-pick-on');
                                $(this).addClass('at-gps-pick-on');
                                box.trigger('picked', b[0]);
                            }).appendTo(box);
                    });
                    return box;
                }

                function closePanels() {
                    $('.at-gps-panel, .at-gps-insert-line').remove();
                }

                function insertLine($row) {
                    var from = $row.attr('data-from').substring(11, 16), to = $row.attr('data-to').substring(11, 16);
                    var line = $('<div class="at-gps-insert-line">');
                    $('<button type="button">').text('＋ Insert a button between ' + from + ' and ' + to).on('click', function () {
                        line.remove();
                        openInsert($row);
                    }).appendTo(line);
                    return line;
                }

                function openInsert($row) {
                    closePanels();
                    var type = null;
                    var from = new Date($row.attr('data-from')), to = new Date($row.attr('data-to'));
                    var middle = new Date((from.getTime() + to.getTime()) / 2);
                    var pad = function (n) { return (n < 10 ? '0' : '') + n; };
                    var value = middle.getFullYear() + '-' + pad(middle.getMonth() + 1) + '-' + pad(middle.getDate()) + 'T'
                        + pad(middle.getHours()) + ':' + pad(middle.getMinutes());
                    var panel = $('<div class="at-gps-panel">');
                    var picker = buttonPicker(null).on('picked', function (e, picked) { type = picked; });
                    var input = $('<input type="datetime-local" step="60" class="at-gps-time-input">').val(value);
                    panel.append($('<label>').text('New button'), picker,
                        $('<label>').text('Time (between ' + $row.attr('data-from').substring(11, 16) + ' and ' + $row.attr('data-to').substring(11, 16) + ')'), input);
                    var add = $('<button type="button" class="page-action-btn save">').text('＋ Insert');
                    var cancel = $('<button type="button" class="page-action-btn back">').text('Cancel').on('click', closePanels);
                    add.on('click', function () {
                        if (!type) { alertBox(panel, 'Pick the button to insert.'); return; }
                        eventAction('insert_event', { session_id: $row.data('session'), type: type, time: input.val() }, panel.find('button'));
                    });
                    panel.append($('<div class="at-gps-panel-btns">').append(add, cancel));
                    $row.after(panel);
                }

                function alertBox(panel, text) {
                    panel.find('.at-gps-panel-error').remove();
                    panel.prepend($('<div class="error-message at-gps-panel-error">').text(text));
                }

                $('.at-gps-session-reset').on('click', function () {
                    if (confirm('Throw away every change made to this session in the report and put the buttons back as they were logged?')) {
                        eventAction('restore_session', { session_id: $(this).data('session') }, $(this));
                    }
                });

                $('.at-gps-session-delete').on('click', function () {
                    if (confirm('Delete the session ' + $(this).data('label') + ' for good, with its buttons and income?')) {
                        eventAction('delete_session', { session_id: $(this).data('session') }, $(this));
                    }
                });

                // ＋ on a between-jobs filler: insert a button in that gap
                $('.at-gps-row-insert').on('click', function () {
                    var $row = $(this).closest('.at-gps-row');
                    var open = $row.next('.at-gps-panel').length;
                    closePanels();
                    if (!open) openInsert($row);
                });

                $('.at-gps-row-pen').on('click', function () {
                    var $row = $(this).closest('.at-gps-row');
                    var open = $row.next('.at-gps-panel').length;
                    closePanels();
                    if (open) return;
                    var panel = $('<div class="at-gps-panel">');
                    var eventId = $row.data('event');
                    var startType = $row.attr('data-type') || '';
                    var fixed = $row.attr('data-fixed') === '1';
                    var type = startType;
                    var income = null, incomeBox = null;

                    if (eventId && !fixed) {
                        panel.append($('<label>').text('Button'), buttonPicker(startType).on('picked', function (e, picked) {
                            type = picked;
                            if (incomeBox) incomeBox.prop('hidden', !/^pickup_/.test(type));
                        }));
                    }
                    var input = null;
                    if (eventId) {
                        // Minutes only: the seconds are kept unless the time is changed
                        input = $('<input type="datetime-local" step="60" class="at-gps-time-input">').val($row.attr('data-time').substring(0, 16));
                        panel.append($('<label>').text(fixed ? 'Time of ' + $row.find('.at-gps-row-label').text() : 'Time'), input);
                    }
                    if ($row.attr('data-job') !== undefined) {
                        income = $('<input type="number" inputmode="decimal" step="0.01" min="0" class="at-gps-income-input">').val($row.attr('data-income'));
                        incomeBox = $('<div>').append($('<label>').text('Income R (for the whole trip)'), income)
                            .prop('hidden', eventId && !/^pickup_/.test(type));
                        panel.append(incomeBox);
                    }

                    var save = $('<button type="button" class="page-action-btn save">').text('Save').on('click', function () {
                        var data = { event_id: eventId || 0 };
                        if (eventId && type !== startType) data.type = type;
                        if (input && input.val() !== $row.attr('data-time').substring(0, 16)) data.time = input.val();
                        if (income && income.val() !== ($row.attr('data-income') || '')) {
                            data.amount = income.val();
                            data.job_id = $row.attr('data-job');
                        }
                        eventAction('edit_event', data, panel.find('button'));
                    });
                    var cancel = $('<button type="button" class="page-action-btn back">').text('Cancel').on('click', closePanels);
                    var btns = $('<div class="at-gps-panel-btns">').append(save, cancel);
                    if (eventId && !fixed) {
                        btns.append($('<button type="button" class="page-action-btn delete">').text('🗑️ Delete').on('click', function () {
                            if (confirm('Delete "' + $row.find('.at-gps-row-label').text() + '"?')) {
                                eventAction('delete', { event_id: eventId, from: 'report' }, panel.find('button'));
                            }
                        }));
                    }
                    panel.append(btns);
                    $row.after(panel);
                    panel.after(insertLine($row));
                });
            });
        </script>

        <details class="at-update-section">
            <summary>Upload status<?= $importFailed ? ' ⚠️' : '' ?></summary>
            <?php if ($importFailed): ?>
                <div class="error-message">The GPS import could not run. Run the pending updates in Services → Database Updates.
                    If that does not help, the reason is in Services → System Logs (category GPS).</div>
            <?php endif; ?>
            <p>GPSLogger uploads its CSV files to the <code>gps_inbox</code> folder by FTP. New points are imported
                whenever a GPS page is opened.</p>
            <?php if ($logStats !== null && (int) $logStats['points'] > 0): ?>
                <p>Points in the log: <strong><?= number_format((int) $logStats['points']) ?></strong>
                    · from <strong><?= $h(date('Y-m-d H:i', (int) $logStats['first_at'])) ?></strong>
                    · latest <strong><?= $h(date('Y-m-d H:i', (int) $logStats['last_at'])) ?></strong>
                    (<?= $h(gpsImportAge((int) $logStats['last_at'])) ?>)</p>
            <?php else: ?>
                <p>No points in the log yet.</p>
            <?php endif; ?>
            <?php if (!$inboxExists): ?>
                <div class="error-message">The <code>gps_inbox</code> folder is missing on this server. Deploy the folder from the repo
                    (it holds the <code>.htaccess</code> that keeps the files private).</div>
            <?php elseif (empty($scan['csv'])): ?>
                <p>No CSV files in the inbox. Imported files are deleted after
                    <?= $keepDays > 0 ? $keepDays . ' day(s)' : 'never (kept forever)' ?>.</p>
            <?php else: ?>
                <table class="bookings-table">
                    <thead><tr><th>File</th><th>Size</th><th>Uploaded</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($scan['csv'] as $file):
                        $known = $importState[$file['name']] ?? null;
                        if ($known === null) {
                            $status = '⏳ Not read yet';
                        } elseif ($known['last_error'] !== null) {
                            $status = '⚠️ ' . $known['last_error'];
                        } else {
                            $status = '✅ Read ' . gpsImportAge((int) $known['imported_at']) . ', ' . (int) $known['row_count'] . ' rows';
                        }
                        ?>
                        <tr>
                            <td data-label="File"><?= $h($file['name']) ?></td>
                            <td data-label="Size"><?= $h(number_format($file['size'] / 1024, 1)) ?> KB</td>
                            <td data-label="Uploaded"><?= $h(date('Y-m-d H:i', $file['modified'])) ?></td>
                            <td data-label="Status"><?= $h($status) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <p><small>Imported files are deleted <?= $keepDays > 0 ? $keepDays . ' day(s) after their last change' : 'never' ?>
                    (System Variables → GPS Inbox). Files with a problem are never deleted.</small></p>
            <?php endif; ?>
            <?php if (!empty($scan['other'])): ?>
                <p>Other files in the inbox (not CSV, never imported or deleted; remove them by FTP):
                    <?= $h(implode(', ', $scan['other'])) ?></p>
            <?php endif; ?>
            <p><strong>Setting up GPSLogger:</strong> log to CSV, interval 60 seconds, location "Allow all the time". Auto send by
                FTP to the <code>gps_inbox</code> folder (usually <code>/htdocs/gps_inbox</code>), every 10 minutes. The folder is
                private: opening a CSV file's address in a browser should give "403 Forbidden".</p>
        </details>

        <details class="at-update-section">
            <summary>How these figures are worked out</summary>
            <ul>
                <li>A session is cut into stretches by your button presses. Going to pickup runs from "Go to pickup" until "Pickup",
                    the pickup trip from "Pickup" until "Drop off", and everything else is between jobs.</li>
                <li>Distance is added up from the GPS points of each stretch. Points with an accuracy worse than
                    <?= GPS_REPORT_MAX_ACCURACY_M ?> m and jumps above <?= GPS_REPORT_MAX_SPEED_KMH ?> km/h are ignored.</li>
                <li>Income is typed in per trip (going to the pickup and the pickup trip together). A trip's profit is its income less the fuel of those two
                    stretches. Between-jobs fuel is not part of a trip's profit. The total profit of a day or week is all income less all fuel.
                    The percentage next to a profit is that profit as a share of the income (negative when fuel cost more than the income).</li>
                <li>Fuel is the distance times your average use of the fuel logs of the last <?= GPS_REPORT_FUEL_WEEKS ?> weeks<?php
                    if ($rates['rand'] !== null): ?> (R<?= number_format($rates['rand'], 2) ?> and <?= number_format($rates['litres'] * 100, 1) ?> l per 100 km)<?php endif; ?>.
                    It is an estimate, not a reading.</li>
            </ul>
        </details>
    <?php endif; ?>
</div>

<?php include ROOT_DIR . '/includes/footer.php'; ?>
