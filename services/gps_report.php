<?php
// services/gps_report.php
// GPS Report: one logging session in detail, and a week compared with its income and fuel.
// Read only. The figures come from includes/gps_report.php.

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

// What was already uploaded by the phone is imported before reporting
gpsImportOnDemand($pdo);

$monday = gpsReportMonday($_GET['week'] ?? null);
$sessionId = (int) ($_GET['session'] ?? 0);
$week = null;
$detail = null;
$loadError = false;
try {
    $week = gpsReportWeek($pdo, $monday);
    if ($sessionId > 0) {
        $detail = gpsReportSession($pdo, $sessionId);
    }
} catch (PDOException $e) {
    $loadError = true;
    logError('GPS', 'GPS Report could not be built', ['error' => $e->getMessage()]);
}

$prevWeek = (clone $monday)->modify('-1 week')->format('Y-m-d');
$nextWeek = (clone $monday)->modify('+1 week')->format('Y-m-d');
$self = BASE_URL . '/services/gps_report.php';

$hours = function (int $seconds): string {
    $minutes = (int) round($seconds / 60);
    return $minutes < 60 ? $minutes . ' min' : intdiv($minutes, 60) . ' h ' . str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT) . ' min';
};
$km = fn(float $value): string => number_format($value, 1) . ' km';
$money = fn(float $value): string => 'R' . number_format($value, 2);
$h = fn($value): string => htmlspecialchars((string) $value);
$catName = ['uber' => 'Uber', 'apex' => 'Apex', 'between' => 'Between jobs'];

include ROOT_DIR . '/includes/header.php';
?>

<div>
    <h2>📊 GPS Report</h2>

    <?php if ($loadError): ?>
        <div class="error-message">The report could not load. Run the pending updates in Services → Database Updates.
            If that does not help, the reason is in Services → System Logs (category GPS).</div>
    <?php else: ?>

        <?php if ($detail !== null): ?>
            <p><a href="<?= $h($self . '?week=' . $monday->format('Y-m-d')) ?>">← Back to the week</a></p>
            <h3>Session of <?= $h(substr($detail['session']['started_at'], 0, 16)) ?></h3>
            <p>
                <?= $h(substr($detail['session']['started_at'], 11, 5)) ?> to
                <?= $detail['open'] ? 'now (still logging)' : $h(substr($detail['session']['ended_at'], 11, 5)) ?>
                · <?= $hours($detail['end'] - $detail['start']) ?>
                · <?= $km($detail['km']) ?>
                · <?= (int) $detail['points'] ?> GPS points
            </p>

            <table class="bookings-table">
                <thead><tr><th>What</th><th>Time</th><th>Distance</th><th>Moving</th><th>Share of km</th></tr></thead>
                <tbody>
                <?php foreach ($detail['totals'] as $code => $row): ?>
                    <tr>
                        <td data-label="What"><strong><?= $h($catName[$code]) ?></strong><?= $code !== 'between' ? ' (' . (int) $row['jobs'] . ' jobs)' : '' ?></td>
                        <td data-label="Time"><?= $hours($row['seconds']) ?></td>
                        <td data-label="Distance"><?= $km($row['km']) ?></td>
                        <td data-label="Moving"><?= $hours($row['moving_seconds']) ?></td>
                        <td data-label="Share of km"><?= $detail['km'] > 0 ? round($row['km'] / $detail['km'] * 100) . '%' : '—' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <h3>Stretch by stretch</h3>
            <table class="bookings-table">
                <thead><tr><th>From</th><th>What</th><th>Length</th><th>Moving</th><th>Distance</th><th>Points</th></tr></thead>
                <tbody>
                <?php foreach ($detail['segments'] as $segment): ?>
                    <tr>
                        <td data-label="From"><?= date('H:i:s', $segment['from']) ?></td>
                        <td data-label="What"><?= $h($segment['label']) ?></td>
                        <td data-label="Length"><?= $hours($segment['to'] - $segment['from']) ?></td>
                        <td data-label="Moving"><?= $hours($segment['moving_seconds']) ?></td>
                        <td data-label="Distance"><?= $km($segment['km']) ?></td>
                        <td data-label="Points"><?= (int) $segment['points'] ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>

            <p class="at-gps-weeknav">
                <a href="<?= $h($self . '?week=' . $prevWeek) ?>">← Previous</a>
                <strong><?= $h($week['from']->format('j M')) ?> – <?= $h($week['to']->format('j M Y')) ?></strong>
                <a href="<?= $h($self . '?week=' . $nextWeek) ?>">Next →</a>
            </p>

            <?php
            $perKm = $week['fuel_per_km'];
            $totalSeconds = array_sum(array_column($week['totals'], 'seconds'));
            $totalKm = array_sum(array_column($week['totals'], 'km'));
            $rows = [
                'uber'    => ['income' => $week['income']['uber']],
                'apex'    => ['income' => $week['income']['apex']],
                'between' => ['income' => null],
            ];
            ?>
            <h3>Income and fuel</h3>
            <table class="bookings-table">
                <thead><tr><th>What</th><th>Time logged</th><th>Distance</th><th>Fuel (est.)</th><th>Income</th><th>Income less fuel</th><th>Per hour</th><th>Per km</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $code => $row):
                    $t = $week['totals'][$code];
                    $fuel = $perKm !== null ? $t['km'] * $perKm : null;
                    $income = $row['income'];
                    $less = ($income !== null && $fuel !== null) ? $income - $fuel : null;
                    ?>
                    <tr>
                        <td data-label="What"><strong><?= $h($catName[$code]) ?></strong></td>
                        <td data-label="Time logged"><?= $hours($t['seconds']) ?></td>
                        <td data-label="Distance"><?= $km($t['km']) ?></td>
                        <td data-label="Fuel (est.)"><?= $fuel !== null ? $money($fuel) : '—' ?></td>
                        <td data-label="Income"><?= $income !== null ? $money($income) : ($code === 'uber' ? 'not entered' : '—') ?></td>
                        <td data-label="Income less fuel"><?= $less !== null ? $money($less) : '—' ?></td>
                        <td data-label="Per hour"><?= ($less !== null && $t['seconds'] > 0) ? $money($less / ($t['seconds'] / 3600)) : '—' ?></td>
                        <td data-label="Per km"><?= ($less !== null && $t['km'] > 0) ? $money($less / $t['km']) : '—' ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php
                $allIncome = ($week['income']['uber'] ?? 0) + $week['income']['apex'];
                $allFuel = $perKm !== null ? $totalKm * $perKm : null;
                $allLess = $allFuel !== null ? $allIncome - $allFuel : null;
                ?>
                    <tr>
                        <td data-label="What"><strong>All</strong></td>
                        <td data-label="Time logged"><?= $hours($totalSeconds) ?></td>
                        <td data-label="Distance"><?= $km($totalKm) ?></td>
                        <td data-label="Fuel (est.)"><?= $allFuel !== null ? $money($allFuel) : '—' ?></td>
                        <td data-label="Income"><?= $money($allIncome) ?></td>
                        <td data-label="Income less fuel"><?= $allLess !== null ? $money($allLess) : '—' ?></td>
                        <td data-label="Per hour"><?= ($allLess !== null && $totalSeconds > 0) ? $money($allLess / ($totalSeconds / 3600)) : '—' ?></td>
                        <td data-label="Per km"><?= ($allLess !== null && $totalKm > 0) ? $money($allLess / $totalKm) : '—' ?></td>
                    </tr>
                </tbody>
            </table>

            <details class="at-update-section">
                <summary>How these figures are worked out</summary>
                <ul>
                    <li>Time and distance come from the logged sessions of the week, cut by your button presses. Going to a pickup and the
                        trip count for that job, everything else is between jobs.</li>
                    <li>Uber income is the total of the week entered in the Uber module. Apex income is the cost of the week's bookings
                        (<?= (int) $week['income']['apex_bookings'] ?>) that have no allocated driver.
                        Both are for the whole week, the distance only for the hours that were logged.</li>
                    <li>Fuel is the distance times the average fuel cost per km of the fuel logs of the last <?= GPS_REPORT_FUEL_WEEKS ?> weeks<?= $perKm !== null ? ' (' . $money($perKm) . ' per km)' : ' (no fuel logs, so no estimate)' ?>.
                        Fuel logged in this week: <?= $money($week['week_fuel']['cost']) ?> for <?= $km($week['week_fuel']['km']) ?> on the fuel log.</li>
                    <li>Between jobs has no income of its own. Its fuel is part of "All".</li>
                    <li>GPS points with an accuracy worse than <?= GPS_REPORT_MAX_ACCURACY_M ?> m and jumps above <?= GPS_REPORT_MAX_SPEED_KMH ?> km/h are ignored.
                        Moving is time between points that are at most <?= GPS_REPORT_MAX_GAP_SECONDS ?> s apart at <?= GPS_REPORT_MIN_MOVING_KMH ?> km/h or more.</li>
                </ul>
            </details>

            <h3>Sessions of the week</h3>
            <?php if (!$week['sessions']): ?>
                <p class="at-update-empty">No sessions this week.</p>
            <?php else: ?>
                <table class="bookings-table">
                    <thead><tr><th>Started</th><th>Length</th><th>Distance</th><th>Uber</th><th>Apex</th><th>Between</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($week['sessions'] as $s): ?>
                        <tr>
                            <td data-label="Started"><?= $h(substr($s['session']['started_at'], 5, 11)) ?></td>
                            <td data-label="Length"><?= $hours($s['end'] - $s['start']) ?><?= $s['open'] ? ' (running)' : '' ?></td>
                            <td data-label="Distance"><?= $km($s['km']) ?></td>
                            <td data-label="Uber"><?= $km($s['totals']['uber']['km']) ?></td>
                            <td data-label="Apex"><?= $km($s['totals']['apex']['km']) ?></td>
                            <td data-label="Between"><?= $km($s['totals']['between']['km']) ?></td>
                            <td data-label=""><a href="<?= $h($self . '?week=' . $monday->format('Y-m-d') . '&session=' . (int) $s['session']['id']) ?>">Details</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?php include ROOT_DIR . '/includes/footer.php'; ?>
