<?php
// modules/Financials/last_year.php
// Compare to Last Year: one month against the same month last year (?month=YYYY-MM, this month by default), also for
// months ahead. Last year's income after costs is the target. Read only; the sums are in last_year_helper.php.
$page_title      = 'Compare to Last Year';
$page_subtitle   = 'Compare to Last Year';
$show_breadcrumb = true;

require_once __DIR__ . '/../../config.php';
require_once ROOT_DIR . '/includes/auth.php';
require_once ROOT_DIR . '/includes/helpers.php';
require_once ROOT_DIR . '/modules/Financials/helper.php';
require_once ROOT_DIR . '/modules/Financials/last_year_helper.php';
$breadcrumb = buildBreadcrumb([
    ['label' => 'Financials', 'url' => BASE_URL . '/modules/Financials/'],
    ['label' => 'Last Year'],
]);

$tz        = new DateTimeZone(TIME_ZONE);
$now       = new DateTime('now', $tz);
$thisMonth = new DateTime($now->format('Y-m-01'), $tz);

// From the first month with a last year to compare, up to 11 months ahead (after that, last year has not happened yet)
$firstMonth = lastYearFirstMonth($pdo);
if ($firstMonth === null || $firstMonth > $thisMonth) {
    $firstMonth = clone $thisMonth;
}
$lastMonth = (clone $thisMonth)->modify('+11 months');

$month = clone $thisMonth;
if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) ($_GET['month'] ?? ''))) {
    $month = new DateTime($_GET['month'] . '-01', $tz);
}
$month = max($firstMonth, min($lastMonth, $month));
$prev  = (clone $month)->modify('-1 month');
$next  = (clone $month)->modify('+1 month');

$weeks    = lastYearWeeks($pdo, $month, $now);
$counted  = array_values(array_filter($weeks, fn($w) => $w['status'] === 'done'));
$waiting  = array_values(array_filter($weeks, fn($w) => $w['status'] === 'waiting'));
$future   = array_values(array_filter($weeks, fn($w) => $w['status'] === 'future'));
$closed   = count($counted) === count($weeks);
$plan     = lastYearPlan($weeks);
$clients  = lastYearClientsToContact($pdo, $weeks);
$pre      = lastYearPrebookings($pdo, $weeks, $now);
$average  = lastYearAverageTrip($pdo, $now);

$monthName = $month->format('F');
$yearNow   = $month->format('Y');
$yearLast  = (string) ((int) $yearNow - 1);

// The totals table: the counted weeks, or for a month with none yet, what to expect if it goes like last year
if ($counted) {
    $totals     = lastYearTotals($counted, 'now');
    $totalsLast = lastYearTotals($counted, 'last');
} else {
    $totals     = lastYearTotals($weeks, 'expected');
    $totalsLast = lastYearTotals($weeks, 'last');
    $apex = max($totals['booking_income'], $totalsLast['booking_income']);
    $totals['income'] += $apex - $totals['booking_income'];
    $totals['booking_income'] = $apex;
}
$difference = round($totals['income'] - $totalsLast['income']);
$lastAll    = lastYearTotals($weeks, 'last');
$noLastYear = $lastAll['booking_income'] + $lastAll['uber_income'] + $lastAll['fuel_cost'] <= 0;

// How much each line moved the income after costs, worst first
$moves = [];
foreach (LASTYEAR_LINES as $key => [$label, $sign]) {
    $moves[$key] = $sign * round($totals[$key] - $totalsLast[$key]);
}
asort($moves);
$moveText = function (string $key) use ($moves): string {
    [$label, $sign] = LASTYEAR_LINES[$key];
    $more = ($moves[$key] > 0) === ($sign > 0);
    return $label . ' ' . lastYearRand(abs($moves[$key])) . ($more ? ' more' : ' less');
};
$worst = array_key_first($moves);
$best  = array_key_last($moves);

$emptyWeeks = array_map(
    fn($w) => lastYearRange($w['monday'], $w['sunday']),
    array_filter($future, fn($w) => $w['now']['booking_income'] <= 0)
);
$notes = ['waiting' => 'no Uber yet', 'running' => 'running', 'done' => '', 'future' => ''];
$bars = function (string $key) use ($weeks, $notes): array {
    return array_map(fn($w) => [
        $w['monday']->format('j M'), $notes[$w['status']], $w['last'][$key], $w['now'][$key],
    ], $weeks);
};
$changeCell = function (float $change, int $sign): string {
    $change = round($change);
    $class = $change == 0 ? '' : ($change * $sign > 0 ? 'at-ly-good' : 'at-ly-bad');
    return '<td class="' . $class . '">' . ($change > 0 ? '+' : '') . lastYearRand($change) . '</td>';
};
$percent = $plan['needed'] > 0 ? max(0, min(100, $plan['have'] / $plan['needed'] * 100)) : 100;

include ROOT_DIR . '/includes/header.php';
?>

<div class="at-ly">
    <div class="at-day-nav">
        <span class="at-ly-nav-side">
            <?php if ($prev >= $firstMonth): ?>
                <a class="page-action-btn back" href="?month=<?= $prev->format('Y-m') ?>">← <?= $prev->format('M') ?></a>
            <?php endif; ?>
        </span>
        <span class="at-ly-month">
            <strong><?= $month->format('F Y') ?></strong>
            <small>vs <?= $month->format('M') . ' ' . $yearLast ?> ·
                <?= $closed ? 'finished' : ($counted ? count($counted) . ' of ' . count($weeks) . ' weeks' : 'looking ahead') ?></small>
        </span>
        <span class="at-ly-nav-side">
            <?php if ($next <= $lastMonth): ?>
                <a class="page-action-btn back" href="?month=<?= $next->format('Y-m') ?>"><?= $next->format('M') ?> →</a>
            <?php endif; ?>
        </span>
    </div>

    <?php if ($noLastYear): ?>
        <div class="at-ly-note">There are no figures for these weeks last year, so there is nothing to compare with yet.</div>
    <?php endif; ?>
    <?php if ($waiting): ?>
        <div class="at-ly-note">⏳ Uber is not entered yet for <?= implode(' and ', array_map(fn($w) => lastYearRange($w['monday'], $w['sunday']), $waiting)) ?>.
            <a href="<?= BASE_URL ?>/modules/Uber/add.php">Add it</a> to count that week.</div>
    <?php endif; ?>

    <?php if (!$noLastYear): ?>
    <div class="at-ly-target">
        <div>Last <?= $monthName ?>'s income after costs: <?= lastYearRand($plan['target']) ?></div>
        <?php if ($closed): ?>
            <strong><?= lastYearRand($totals['income']) ?> this year,
                <?= $difference == 0 ? 'the same' : lastYearRand(abs($difference)) . ($difference > 0 ? ' higher' : ' lower') ?></strong>
        <?php else: ?>
            <strong><?php if ($plan['left'] > 0): ?><?= lastYearRand($plan['left']) ?> Apex still to book to match it
                <?php else: ?>On course to beat it by <?= lastYearRand($plan['have'] - $plan['needed']) ?><?php endif; ?></strong>
            <div class="at-ly-bar"><i style="width:<?= round($percent) ?>%"></i></div>
            <div class="at-ly-bar-text"><span>Apex so far and booked <?= lastYearRand($plan['have']) ?> of <?= lastYearRand(max(0, $plan['needed'])) ?></span><span><?= round($percent) ?>%</span></div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php ob_start(); ?>
        <?php if (!$noLastYear && !$closed && $plan['left'] > 0): ?>
            <li><b>Book <?= lastYearRand($plan['left']) ?> more Apex</b><?php if ($average > 0): ?>, about <?= (int) ceil($plan['left'] / $average) ?> trips at your average of <?= lastYearRand($average) ?><?php endif; ?>.</li>
        <?php endif; ?>
        <?php if ($emptyWeeks): ?>
            <li><b>Fill the empty weeks:</b> nothing booked yet for <?= implode(', ', $emptyWeeks) ?>.</li>
        <?php endif; ?>
        <?php if ($pre['trips'] > 0): ?>
            <li><b>Confirm <?= $pre['trips'] ?> prebooking<?= $pre['trips'] === 1 ? '' : 's' ?></b><?= $pre['total'] > 0 ? ' worth ' . lastYearRand($pre['total']) : '' ?>, not counted above.
                <a href="<?= BASE_URL ?>/modules/Prebookings/">Open prebookings</a></li>
        <?php endif; ?>
        <?php if ($clients): ?>
            <li><b>Contact clients who travelled then last year</b> and have not booked this month:
                <?php foreach ([array_slice($clients, 0, 5), array_slice($clients, 5)] as $part => $list): ?>
                    <?php if (!$list) continue; ?>
                    <?php if ($part === 1): ?><details><summary><?= count($list) ?> more</summary><?php endif; ?>
                    <ul>
                        <?php foreach ($list as $client): ?>
                            <li><a href="<?= BASE_URL ?>/modules/Clients/bookings.php?id=<?= (int) $client['id'] ?>"><?= htmlspecialchars((string) $client['name']) ?></a>
                                <small><?= date('j M', strtotime($client['first_trip'])) ?><?= $client['trips'] > 1 ? ' · ' . (int) $client['trips'] . ' trips' : '' ?></small>
                                <b><?= lastYearRand((float) $client['total']) ?></b></li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if ($part === 1): ?></details><?php endif; ?>
                <?php endforeach; ?>
            </li>
        <?php endif; ?>
        <?php if (!$noLastYear && $moves[$worst] < 0): ?>
            <li><b><?= $counted ? 'Pulling you down most:' : 'Costing you more:' ?></b> <?= $moveText($worst) ?> than last year.</li>
        <?php endif; ?>
        <?php if (!$noLastYear && $counted && $moves[$best] > 0): ?>
            <li><b>Helping most:</b> <?= $moveText($best) ?> than last year.</li>
        <?php endif; ?>
    <?php $todo = trim(ob_get_clean()); ?>
    <?php if ($todo !== ''): ?>
        <div class="at-ly-todo">
            <h3><?= $closed ? 'What made the difference' : 'What to do' ?></h3>
            <ol><?= $todo ?></ol>
        </div>
    <?php endif; ?>

    <table class="at-ly-table at-ly-totals">
        <tr><th><?= $counted ? count($counted) . ' week' . (count($counted) === 1 ? '' : 's') : 'If it goes like last year' ?></th>
            <th><?= $counted ? $yearNow : 'Expected' ?></th><th><?= $yearLast ?></th><th>Difference</th></tr>
        <?php foreach (LASTYEAR_LINES as $key => [$label, $sign]): ?>
            <tr><td><?= $label ?></td>
                <td><?= lastYearRand($sign * $totals[$key]) ?></td>
                <td><?= lastYearRand($sign * $totalsLast[$key]) ?></td>
                <?= $changeCell($totals[$key] - $totalsLast[$key], $sign) ?></tr>
        <?php endforeach; ?>
        <tr class="at-ly-sum"><td>Income</td><td><?= lastYearRand($totals['income']) ?></td><td><?= lastYearRand($totalsLast['income']) ?></td>
            <?= $changeCell($difference, 1) ?></tr>
    </table>

    <div class="at-ly-panels">
        <?php
        $panels = ['booking_income' => ['Apex income', '#1a56b0']];
        if ($counted) {
            $panels += ['uber_income' => ['Uber income', '#c0392b'], 'fuel_cost' => ['Fuel', '#7d5ba6']];
        }
        foreach ($panels as $key => [$title, $color]): ?>
            <div class="at-ly-panel">
                <div class="at-ly-panel-head"><b><?= $title ?></b>
                    <span><i style="background:#9aa3ab"></i><?= $yearLast ?> <i style="background:<?= $color ?>"></i><?= $counted ? $yearNow : 'Booked' ?></span></div>
                <?= lastYearChart($bars($key), $color, $title . ' per week, ' . $yearNow . ' against ' . $yearLast) ?>
            </div>
        <?php endforeach; ?>

        <?php if ($plan['weeks']): ?>
            <table class="at-ly-table at-ly-plan">
                <tr><th>Still to come</th><th>Last year</th><th>Booked</th><th>To book</th></tr>
                <?php foreach ($plan['weeks'] as $i => $toBook): $w = $weeks[$i]; ?>
                    <tr><td><?= lastYearRange($w['monday'], $w['sunday']) ?><?= $w['status'] === 'running' ? ' ⏳' : '' ?></td>
                        <td><?= lastYearRand($w['last']['booking_income']) ?></td>
                        <td><?= lastYearRand($w['now']['booking_income']) ?></td>
                        <td><b><?= lastYearRand($toBook) ?></b></td></tr>
                <?php endforeach; ?>
            </table>
        <?php endif; ?>
    </div>

    <?php if ($counted || $waiting): ?>
        <h3>Week by week</h3>
        <table class="at-ly-table at-ly-weeks">
            <tr><th>Week</th><th>Apex</th><th>Uber</th><th>Fuel</th><th>Income</th></tr>
            <?php foreach ($weeks as $w):
                $done = $w['status'] === 'done';
                $cells = [
                    [lastYearRand($w['now']['booking_income']), $w['last']['booking_income']],
                    [$w['now']['uber_income'] > 0 || $done ? lastYearRand($w['now']['uber_income']) : '–', $w['last']['uber_income']],
                    [$w['status'] === 'future' ? '–' : lastYearRand($w['now']['fuel_cost']), $w['last']['fuel_cost']],
                    [$done ? lastYearRand($w['now']['net_profit']) : '–', $w['last']['net_profit']],
                ]; ?>
                <tr class="<?= $done ? '' : 'at-ly-open' ?>">
                    <td><?= lastYearRange($w['monday'], $w['sunday']) ?><?= in_array($w['status'], ['running', 'waiting'], true) ? ' ⏳' : '' ?>
                        <small><?= lastYearRange($w['last_monday'], $w['last_sunday']) . ' ' . $w['last_sunday']->format('Y') ?></small></td>
                    <?php foreach ($cells as [$value, $last]): ?>
                        <td><?= $value ?><small><?= lastYearRand($last) ?></small></td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>

    <p class="at-ly-foot">Income = Apex + Uber, less fuel, car rental and vehicle costs. Weeks run Monday to Sunday and are matched with the
        same week last year, so the totals differ from the calendar months on the Financial Summary.<?php if (!$closed): ?>
        For weeks still to come, Uber, fuel and vehicle costs are taken as last year's, and car rental at today's rate.<?php endif; ?></p>
</div>

<?php include ROOT_DIR . '/includes/footer.php'; ?>
