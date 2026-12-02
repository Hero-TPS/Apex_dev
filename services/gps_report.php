<?php
// services/gps_report.php
// GPS Report: a day (or a week of days) from the GPS sessions. For each trip it shows the time, km and fuel
// spent going to the pickup, on the pickup trip, and between jobs. Read only, income is not used.
// The figures come from includes/gps_report.php.

$page_title = 'GPS Report';
$page_subtitle = 'GPS Report';
$show_breadcrumb = true;
$hide_gps_banner = true;

require_once __DIR__ . '/../config.php';
require_once ROOT_DIR . '/includes/auth.php';
require_once ROOT_DIR . '/includes/helpers.php';
require_once ROOT_DIR . '/includes/gps_import.php';
require_once ROOT_DIR . '/includes/gps_session.php';
require_once ROOT_DIR . '/includes/gps_report.php';
$breadcrumb = buildBreadcrumb([
    ['label' => 'Services'],
    ['label' => 'GPS Report'],
]);

// Whatever the phone has uploaded is imported before reporting
gpsImportOnDemand($pdo);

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

$self = BASE_URL . '/services/gps_report.php';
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
