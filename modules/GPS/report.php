<?php
// modules/GPS/report.php
// GPS Report: a day (or a week of days) from the GPS sessions. For each trip it shows the time, km and fuel
// spent going to the pickup, on the pickup trip, and between jobs. Read only, income is not used.
// The figures come from includes/gps_report.php.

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
    return $minutes < 60 ? $minutes . ' min' : intdiv($minutes, 60) . ' h ' . str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT) . ' min';
};
$km = fn(float $value): string => number_format($value, 1) . ' km';
$fuel = function (float $kmValue) use ($rates): string {
    if ($rates['rand'] === null) {
        return '—';
    }
    return 'R' . number_format($kmValue * $rates['rand'], 2) . ' · ' . number_format($kmValue * $rates['litres'], 1) . ' l';
};

/** The table of the five groups plus the total, used for a day and for a week */
$summaryTable = function (array $totals, int $seconds, float $kmTotal) use ($h, $time, $km, $fuel): void {
    ?>
    <table class="bookings-table">
        <thead><tr><th>What</th><th>Time</th><th>Moving</th><th>Distance</th><th>Fuel</th></tr></thead>
        <tbody>
        <?php foreach (GPS_REPORT_GROUPS as $key => $name): $t = $totals[$key]; ?>
            <tr>
                <td data-label="What"><strong><?= $h($name) ?></strong></td>
                <td data-label="Time"><?= $time($t['seconds']) ?></td>
                <td data-label="Moving"><?= $time($t['moving_seconds']) ?></td>
                <td data-label="Distance"><?= $km($t['km']) ?></td>
                <td data-label="Fuel"><?= $h($fuel($t['km'])) ?></td>
            </tr>
        <?php endforeach; ?>
            <tr>
                <td data-label="What"><strong>Whole day</strong></td>
                <td data-label="Time"><?= $time($seconds) ?></td>
                <td data-label="Moving"><?= $time(array_sum(array_column($totals, 'moving_seconds'))) ?></td>
                <td data-label="Distance"><?= $km($kmTotal) ?></td>
                <td data-label="Fuel"><?= $h($fuel($kmTotal)) ?></td>
            </tr>
        </tbody>
    </table>
    <?php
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
            <?php $summaryTable($data['totals'], $data['seconds'], $data['km']); ?>

            <h3>Days</h3>
            <table class="bookings-table">
                <thead><tr><th>Day</th><th>Time logged</th><th>Distance</th><th>Fuel</th><th>To pickup</th><th>Pickup trips</th><th>Between jobs</th></tr></thead>
                <tbody>
                <?php foreach ($data['days'] as $d): $t = $d['totals']; ?>
                    <tr>
                        <td data-label="Day"><a href="<?= $link($d['day']->format('Y-m-d'), false) ?>"><?= $h($d['day']->format('D j M')) ?></a></td>
                        <td data-label="Time logged"><?= $d['sessions'] ? $time($d['seconds']) : '—' ?></td>
                        <td data-label="Distance"><?= $d['sessions'] ? $km($d['km']) : '—' ?></td>
                        <td data-label="Fuel"><?= $d['sessions'] ? $h($fuel($d['km'])) : '—' ?></td>
                        <td data-label="To pickup"><?= $km($t['uber_to_pickup']['km'] + $t['apex_to_pickup']['km']) ?></td>
                        <td data-label="Pickup trips"><?= $km($t['uber_trip']['km'] + $t['apex_trip']['km']) ?></td>
                        <td data-label="Between jobs"><?= $km($t['between']['km']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

        <?php else: ?>
            <?php if (!$data['sessions']): ?>
                <p class="at-update-empty">No logging session started on this day.</p>
            <?php else: ?>
                <h3>Day summary</h3>
                <?php $summaryTable($data['totals'], $data['seconds'], $data['km']); ?>

                <?php foreach ($data['sessions'] as $s): ?>
                    <h3>Session <?= $h(substr($s['session']['started_at'], 11, 5)) ?> to
                        <?= $s['open'] ? 'now (still logging)' : $h(substr($s['session']['ended_at'], 11, 5)) ?></h3>
                    <p><?= $time($s['seconds']) ?> · <?= $km($s['km']) ?> · <?= (int) $s['points'] ?> GPS points</p>
                    <table class="bookings-table">
                        <thead><tr><th>From</th><th>What</th><th>Time</th><th>Moving</th><th>Distance</th><th>Fuel</th></tr></thead>
                        <tbody>
                        <?php foreach ($s['segments'] as $seg): if ($seg['to'] - $seg['from'] < 1) { continue; } ?>
                            <tr>
                                <td data-label="From"><?= date('H:i', $seg['from']) ?></td>
                                <td data-label="What"><?= $h($seg['label']) ?></td>
                                <td data-label="Time"><?= $time($seg['to'] - $seg['from']) ?></td>
                                <td data-label="Moving"><?= $time($seg['moving_seconds']) ?></td>
                                <td data-label="Distance"><?= $km($seg['km']) ?></td>
                                <td data-label="Fuel"><?= $h($fuel($seg['km'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endforeach; ?>
            <?php endif; ?>
        <?php endif; ?>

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
                <li>Moving is the time between points that are at most <?= GPS_REPORT_MAX_GAP_SECONDS ?> s apart at
                    <?= GPS_REPORT_MIN_MOVING_KMH ?> km/h or more. Time minus moving is time standing still.</li>
                <li>Fuel is the distance times your average use of the fuel logs of the last <?= GPS_REPORT_FUEL_WEEKS ?> weeks<?php
                    if ($rates['rand'] !== null): ?> (R<?= number_format($rates['rand'], 2) ?> and <?= number_format($rates['litres'] * 100, 1) ?> l per 100 km)<?php endif; ?>.
                    It is an estimate, not a reading.</li>
            </ul>
        </details>
    <?php endif; ?>
</div>

<?php include ROOT_DIR . '/includes/footer.php'; ?>
